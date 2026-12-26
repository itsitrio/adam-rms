import { execFileSync, spawn, type ChildProcess } from "child_process";
import fs from "fs";
import net from "net";
import path from "path";
import { PHP_BINARY } from "../env";

/**
 * A real SFTP server for the tests of SFTP storage: the machine's own sshd (OpenSSH), run on a spare port as whoever runs the
 * tests, for them alone. It lets in one key, made for the run, and has no passwords, as sshd can only check those as root.
 */
export type SftpServer = { port: number; username: string; folder: string; privateKey: string; passphrase: string; fingerprint: string; stop: () => void };

/** Where sshd is, or null. E2E_SSHD can say */
export const sshdPath = () => [process.env.E2E_SSHD, "/usr/sbin/sshd", "/usr/local/sbin/sshd", "/opt/homebrew/sbin/sshd"].find((file) => file && fs.existsSync(file)) ?? null;

export async function startSshd(directory: string): Promise<SftpServer> {
  // sshd run by root needs a user of its own that may not be there, so root runs it as "nobody"
  const nobody = process.getuid?.() === 0 ? { uid: 65534, gid: 65534 } : {};
  const username = execFileSync("id", ["-un"], { ...nobody, encoding: "utf8" }).trim();
  const passphrase = "e2eNeverShown passphrase";
  const keys = JSON.parse(execFileSync(PHP_BINARY, ["-r", `require "vendor/autoload.php"; use phpseclib3\\Crypt\\EC;
    $host = EC::createKey("Ed25519"); $user = EC::createKey("Ed25519"); $public = explode(" ", $host->getPublicKey()->toString("OpenSSH"))[1];
    echo json_encode(["host" => $host->toString("OpenSSH"), "user" => $user->withPassword($argv[1])->toString("PKCS8"), "authorized" => $user->getPublicKey()->toString("OpenSSH"), "fingerprint" => "SHA256:" . rtrim(base64_encode(hash("sha256", base64_decode($public), true)), "=")]);`, passphrase],
    { cwd: path.resolve(__dirname, "../.."), encoding: "utf8" }));
  const port = await new Promise<number>((resolve) => {
    const server = net.createServer().listen(0, "127.0.0.1", () => {
      const { port } = server.address() as net.AddressInfo;
      server.close(() => resolve(port));
    });
  });

  const folder = path.join(directory, "sftp");
  fs.mkdirSync(folder);
  fs.writeFileSync(path.join(directory, "host_key"), keys.host, { mode: 0o600 });
  fs.writeFileSync(path.join(directory, "authorized_keys"), keys.authorized + "\n");
  fs.writeFileSync(path.join(directory, "sshd_config"), [
    `Port ${port}`, "ListenAddress 127.0.0.1", `HostKey ${directory}/host_key`, `AuthorizedKeysFile ${directory}/authorized_keys`, "PidFile none", "StrictModes no",
    "PasswordAuthentication no", "KbdInteractiveAuthentication no", "Subsystem sftp internal-sftp", "ForceCommand internal-sftp",
  ].join("\n") + "\n");
  if (nobody.uid) for (const file of ["", "sftp", "host_key", "authorized_keys", "sshd_config"]) fs.chownSync(path.join(directory, file), nobody.uid, nobody.gid!);

  let output = "";
  const sshd: ChildProcess = spawn(sshdPath()!, ["-D", "-e", "-f", path.join(directory, "sshd_config")], { ...nobody, stdio: ["ignore", "ignore", "pipe"] });
  sshd.on("error", (error) => (output += error.message));
  sshd.stderr?.on("data", (data) => (output += data));
  for (let tries = 0; !output.includes("Server listening"); tries++) {
    if (sshd.exitCode !== null || tries > 100) {
      sshd.kill();
      throw new Error(`sshd didn't start: ${output}`);
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
  return { port, username, folder, privateKey: keys.user, passphrase, fingerprint: keys.fingerprint, stop: () => void sshd.kill() };
}
