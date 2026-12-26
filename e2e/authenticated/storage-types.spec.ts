import { execFileSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_AZURE_ENV, FAKE_AZURE_URL, FAKE_S3_URL, FAKE_WEBDAV_ENV, FAKE_WEBDAV_URL, PHP_BINARY, TEST_USER } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { sshdPath, startSshd } from "../setup/sshd";
import { dbQuery, expect, newSession, type Params, seedTenants, type Session, succeeded, test } from "../tenants";

/**
 * Storage locations on other servers whose files go through this one: WebDAV (e2e/setup/fakeWebdav.php), Azure Blob
 * Storage (e2e/setup/fakeAzure.php, which checks each request's signature) and SFTP (the machine's own sshd, where it has
 * one: e2e/setup/sshd.ts). And read-only locations, of any type. See also storage-locations.spec.ts.
 */

const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==", "base64");
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE", "FILES_STORAGE_KINDS", "FILES_STORAGE_LARGE_MB", "FILES_STORAGE_LARGE_DRIVER",
  "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];
const RUN = `e2e-${Date.now()}`;
const { FAKE_WEBDAV_USER: DAV_USER, FAKE_WEBDAV_PASSWORD: DAV_PASSWORD } = FAKE_WEBDAV_ENV;
const WEBDAV = { type: "WebDAV", name: "E2E WebDAV", url: `${FAKE_WEBDAV_URL}/${RUN}%20files/`, username: DAV_USER, password: DAV_PASSWORD };
const AZURE = { type: "Azure", name: "E2E Azure", storage_account: FAKE_AZURE_ENV.FAKE_AZURE_ACCOUNT, container: "e2e-files", account_key: FAKE_AZURE_ENV.FAKE_AZURE_KEY, endpoint: `${FAKE_AZURE_URL}/${FAKE_AZURE_ENV.FAKE_AZURE_ACCOUNT}` };
const SFTP = { type: "SFTP", name: "E2E SFTP", host: "127.0.0.1", port: "9", username: "e2e", auth: "password", password: "e2eNeverShown sftp password" };

let admin: Session;
let folder: string;
/** Every body the admin has been sent, none of which may hold a secret */
const seen: string[] = [];

const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
const davFetch = (address: string, init: RequestInit = {}) => fetch(address, { ...init, headers: { Authorization: `Basic ${Buffer.from(`${DAV_USER}:${DAV_PASSWORD}`).toString("base64")}` } });

test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-types-"));
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
  for (const made of [`${RUN}%20files`, "no-ranges"]) await davFetch(`${FAKE_WEBDAV_URL}/${made}/`, { method: "MKCOL" });
});
test.beforeEach(() => {
  setConfig({
    FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, AWS_S3_BUCKET: "e2e-types-main", AWS_S3_KEY: "e2e", AWS_S3_SECRET: "e2e",
    AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_BROWSER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled", AWS_S3_REGION: "us-east-1",
  });
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-TYPES%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
  dbQuery("UPDATE storageLocations SET storageLocations_readOnly = 0");
  dbQuery("UPDATE instances SET instances_storageDriver = NULL, instances_storageLocation = NULL");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  seedTenants();
});

async function call(action: "Save" | "Delete" | "Test", params: Params) {
  const response = await admin.api(`/api/server/storageLocation${action}.php`, params);
  seen.push(response.body);
  return response;
}
async function save(params: Params) {
  const response = await call("Save", params);
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.storageLocations_id as number;
}
async function refusal(params: Params) {
  const response = await call("Save", params);
  expect(response.json?.result, `${JSON.stringify(params)}\n${response.body.slice(0, 500)}`).toBe(false);
  return response.json.error.message as string;
}
const tryOut = async (id: number) => (await call("Test", { storageLocations_id: id })).json.response as { working: boolean; steps: { step: string; ok: boolean; message: string | null }[] };
const settingsOf = (id: number) => JSON.parse(dbQuery<{ s: string }>("SELECT storageLocations_settings s FROM storageLocations WHERE storageLocations_id = ?", [id])[0].s);

type FileRow = { s3files_id: number; storageLocations_id: number; s3files_storage: string; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_meta_physicallyStored: number };
const fileRow = (id: number) => dbQuery<FileRow>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
const keyOf = (file: FileRow) => `${file.s3files_path}/${file.s3files_filename}.${file.s3files_extension}`;
async function upload(session: Session, typeid: number, subtype: number, buffer = PNG, name = "Rider.png") {
  const response = await session.upload("/api/s3files/appUploader.php", { typeid: String(typeid), subtype: String(subtype), filename: name, typename: "E2E-TYPES", file: { name, mimeType: "image/png", buffer } });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return fileRow(response.json.response.id);
}
async function linkFor(session: Session, id: number, extra: Params = {}) {
  const response = await session.api("/api/file/index.php", { f: id, ...extra });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.url as string;
}
/** Saves rules as the page's form does, and returns why they were refused, if they were */
async function saveRules(form: Record<string, string>) {
  const response = await admin.request.post("/server/fileStorage.php", { form: { savingStorageRules: "true", FILES_STORAGE_LARGE_MB: "0", FILES_STORAGE_LARGE_DRIVER: "Local", ...form }, maxRedirects: 0 });
  const body = await response.text();
  seen.push(body);
  return response.status() === 302 ? null : body.match(/id="rulesError">([^<]*)</)?.[1] ?? `status ${response.status()}`;
}
/** Moves files as the page does, and returns what every batch said */
async function move(params: Params) {
  const total = { moved: 0, failed: [] as { id: number; reason: string }[], notDeleted: [] as { id: number; reason: string }[] };
  for (let after = 0, remaining = 1; remaining > 0; ) {
    const response = await admin.api("/api/server/fileStorageMove.php", { ...params, after });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    ({ after, remaining } = response.json.response);
    total.moved += response.json.response.moved;
    total.failed.push(...response.json.response.failed);
    total.notDeleted.push(...response.json.response.notDeleted);
  }
  return total;
}
const root = path.resolve(__dirname, "../..");
/** Runs PHP with the app's storage classes loaded, as bin/file-storage.php does, and returns what it says as JSON */
const php = (code: string, ...args: string[]) =>
  JSON.parse(execFileSync(PHP_BINARY, ["-r", `require "vendor/autoload.php"; require "src/common/libs/Config/Config.php"; require "src/common/libs/FileStorage/FileStorage.php"; $DBLIB = new MysqliDb(["host" => getenv("DB_HOSTNAME"), "username" => getenv("DB_USERNAME"), "password" => getenv("DB_PASSWORD"), "db" => getenv("DB_DATABASE"), "port" => getenv("DB_PORT") ?: 3306]); $CONFIGCLASS = new Config; $CONFIG = $CONFIGCLASS->getConfigArray(); echo json_encode((function () use ($argv, $DBLIB) { ${code} })());`, ...args],
    { cwd: root, env: { ...process.env, ...APP_ENV }, encoding: "utf8" }));
const cli = (...args: string[]) => {
  try {
    return { status: 0, output: execFileSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: root, env: { ...process.env, ...APP_ENV }, encoding: "utf8", stdio: "pipe" }) };
  } catch (error: any) {
    return { status: error.status as number, output: `${error.stdout}${error.stderr}` };
  }
};
const log = async (server: string): Promise<{ method: string; path: string; range: string | null }[]> => (await fetch(`${server}/_log`)).json();
const clearLog = (server: string) => fetch(`${server}/_log`, { method: "DELETE" });

/** What every type must do: take files by a rule, give them back whole and in part, and let them be moved in, out and deleted */
async function roundTrip(id: number, type: string, asA: Session, a: { instanceId: number; assetTypeId: number }) {
  expect(await tryOut(id)).toEqual({ working: true, steps: ["write", "read", "delete"].map((step) => ({ step, ok: true, message: null })) });
  expect(await saveRules({ "kind[3]": String(id) })).toBeNull();
  const file = await upload(asA, 3, a.assetTypeId);
  expect(file).toMatchObject({ storageLocations_id: id, s3files_storage: type });

  // By a link of this server's, which is signed and works without a session
  const link = await linkFor(asA, file.s3files_id);
  expect(link).toContain(`${BASE_URL}/api/file/local.php?`);
  const whole = await fetch(link);
  expect([whole.status, whole.headers.get("content-type"), whole.headers.get("content-length"), whole.headers.get("x-content-type-options")]).toEqual([200, "image/png", String(PNG.length), "nosniff"]);
  expect(whole.headers.get("content-security-policy")).toContain("sandbox");
  expect(Buffer.from(await whole.arrayBuffer()).equals(PNG)).toBe(true);
  for (const [range, part, says] of [["bytes=8-19", PNG.subarray(8, 20), "8-19"], ["bytes=60-", PNG.subarray(60), `60-${PNG.length - 1}`], ["bytes=-4", PNG.subarray(-4), `${PNG.length - 4}-${PNG.length - 1}`]] as [string, Buffer, string][]) {
    const response = await fetch(link, { headers: { Range: range } });
    expect([response.status, response.headers.get("content-range")], range).toEqual([206, `bytes ${says}/${PNG.length}`]);
    expect(Buffer.from(await response.arrayBuffer()).equals(part), range).toBe(true);
  }
  expect((await fetch(link, { headers: { Range: "bytes=500-" } })).status).toBe(416);
  const head = await fetch(link, { method: "HEAD" });
  expect([head.status, head.headers.get("content-length")]).toEqual([200, String(PNG.length)]);
  expect((await fetch(link.replace("d=0", "d=1"))).status, "the link is for showing it, not for a download").toBe(403);
  expect((await fetch(link.replace(`f=${file.s3files_id}`, `f=${file.s3files_id + 1}`))).status, "nor for another file").toBe(403);
  expect((await fetch(await linkFor(asA, file.s3files_id, { d: 1 }))).headers.get("content-disposition")).toBe('attachment; filename="Rider.png"');
  // The engine reads it for pictures' sizes and in place of a download too, and an empty file is a file
  expect((await asA.request.post("/api/file/dimensions.php", { form: { "s3files_ids[]": String(file.s3files_id) } }).then((response) => response.json())).response.dimensions).toEqual({ [file.s3files_id]: { width: 1, height: 1 } });
  expect((await (await asA.request.post("/api/file/original.php", { form: { s3files_id: String(file.s3files_id) } })).body()).equals(PNG)).toBe(true);
  expect(php(`$to = FileStorage::byId((int) $argv[1]); $empty = tempnam(sys_get_temp_dir(), "e2e"); $key = "uploads/E2E-TYPES/" . $argv[2] . " empty#?.txt";
    $steps = [$to->put($key, $empty, "text/plain"), $to->exists($key), $to->size($key), $to->get($key), $to->get($key, 5), $to->delete($key), $to->exists($key), $to->delete($key), $to->failure(), $to->put("uploads/../../x.txt", $empty), $to->get("uploads//x.txt")]; unlink($empty); return $steps;`, String(id), RUN),
  ).toEqual([true, true, 0, "", "", true, false, true, null, false, false]);
  // What is there can be listed, with folders in folders and more than one page of files
  const listed = php(`$to = FileStorage::byId((int) $argv[1]); $file = tempnam(sys_get_temp_dir(), "e2e"); file_put_contents($file, "12345"); $keys = array_map(fn($n) => "uploads/E2E-TYPES/" . $argv[2] . "/in here/" . $n . " #&.txt", range(10, 21));
    foreach ($keys as $key) $to->put($key, $file); unlink($file); $found = []; $cursor = null; $calls = 0;
    do { $page = $to->list("uploads", $cursor); foreach ($page["objects"] as $object) $found[$object["key"]] = $object; $cursor = $page["cursor"]; $calls++; } while ($cursor !== null and $calls < 200);
    foreach ($keys as $key) $to->delete($key); $one = $found[$keys[0]] ?? null; return ["all" => array_diff($keys, array_keys($found)), "size" => $one["size"] ?? null, "recent" => abs(time() - ($one["modified"] ?? 0)) < 60, "calls" => $calls > 1, "uploaded" => isset($found[$argv[3]]), "none" => $to->list("uploads/not-there"), "bad" => in_array($argv[4], ["SFTP", "WebDAV"]) ? $to->list("uploads", json_encode(["uploads/../.."])) : null];`, String(id), RUN, keyOf(file), type);
  expect(listed).toEqual({ all: [], size: 5, recent: true, calls: true, uploaded: true, none: { objects: [], cursor: null }, bad: null });

  // Out to the folder, deleting it there, and back in
  const mine = { business: a.instanceId, kind: 3, deleteSource: 1 };
  expect((await move({ to: "Local", ...mine })).notDeleted).toEqual([]);
  expect(fileRow(file.s3files_id)).toMatchObject({ storageLocations_id: 2, s3files_storage: "Local" });
  const onDisk = path.join(folder, keyOf(file));
  expect(fs.readFileSync(onDisk).equals(PNG)).toBe(true);
  const there = () => php(`return FileStorage::byId((int) $argv[1])->exists($argv[2]);`, String(id), keyOf(file));
  expect(there(), "the original was deleted").toBe(false);
  expect((await fetch(link)).status, "a link made before the move still works").toBe(200);
  await move({ to: id, ...mine });
  expect(fileRow(file.s3files_id)).toMatchObject({ storageLocations_id: id, s3files_storage: type });
  expect([there(), fs.existsSync(onDisk)]).toEqual([true, false]);

  // Deleted for good once it has been deleted long enough
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = NOW() - INTERVAL 40 DAY WHERE s3files_id = ?", [file.s3files_id]);
  expect((await fetch(link)).status).toBe(404);
  expect(cli("purge").output).toContain(`Removed file ${file.s3files_id}:`);
  expect([there(), fileRow(file.s3files_id).s3files_meta_physicallyStored]).toEqual([false, 0]);
  expect(await saveRules({ "kind[3]": "" })).toBeNull();
}

test("files are kept on a WebDAV server", async ({ asA, tenants: { a } }) => {
  const id = await save(WEBDAV);
  expect(settingsOf(id)).toEqual({ url: `${FAKE_WEBDAV_URL}/${RUN}%20files`, username: DAV_USER, password: DAV_PASSWORD });
  await clearLog(FAKE_WEBDAV_URL);
  await roundTrip(id, "WebDAV", asA, a);
  const made = (await log(FAKE_WEBDAV_URL)).filter((entry) => entry.method === "MKCOL").map((entry) => entry.path);
  expect(made.slice(0, 2), "the folders a file goes in, once each is needed").toEqual([`/${RUN}%20files/uploads/`, `/${RUN}%20files/uploads/CONNECTION-TEST/`]);

  // Edited without the password it keeps the one it has, but not when that would be sent to another server
  await save({ ...WEBDAV, storageLocations_id: id, password: "", name: "E2E WebDAV again" });
  expect(settingsOf(id).password).toBe(DAV_PASSWORD);
  expect(await refusal({ ...WEBDAV, storageLocations_id: id, password: "", url: "https://elsewhere.example/dav" })).toBe("Enter the password again, as the server has changed");

  // What goes wrong is told apart
  const failsWith = async (params: Params) => (await tryOut(await save({ ...WEBDAV, storageLocations_id: id, ...params }))).steps;
  expect(await failsWith({ password: "wrong" })).toEqual([{ step: "write", ok: false, message: "The server refused the username and password" }]);
  expect(await failsWith({ url: `${FAKE_WEBDAV_URL}/not-there` })).toEqual([{ step: "write", ok: false, message: "The server answered with status 409" }]);

  // One that doesn't do ranges: the part asked for is taken out of the whole
  await save({ ...WEBDAV, storageLocations_id: id, url: `${FAKE_WEBDAV_URL}/no-ranges` });
  expect(await saveRules({ "kind[3]": String(id) })).toBeNull();
  const file = await upload(asA, 3, a.assetTypeId);
  const link = await linkFor(asA, file.s3files_id);
  const part = await fetch(link, { headers: { Range: "bytes=8-19" } });
  expect([part.status, part.headers.get("content-range")]).toEqual([206, `bytes 8-19/${PNG.length}`]);
  expect(Buffer.from(await part.arrayBuffer()).equals(PNG.subarray(8, 20))).toBe(true);
  expect(php(`return base64_encode(FileStorage::byId((int) $argv[1])->get($argv[2], 5));`, String(id), keyOf(file))).toBe(PNG.subarray(0, 5).toString("base64"));

  // Nothing listens on port 9: a file that can't be fetched isn't one that isn't there
  await save({ ...WEBDAV, storageLocations_id: id, url: "http://127.0.0.1:9/dav" });
  expect((await tryOut(id)).steps).toEqual([{ step: "write", ok: false, message: "The server couldn't be reached" }]);
  const unreachable = await fetch(link);
  expect([unreachable.status, await unreachable.text()]).toEqual([502, "Couldn't fetch the file from storage"]);
  expect((await fetch(link, { headers: { Range: "bytes=8-19" } })).status).toBe(502);
});

test("files are kept in Azure Blob Storage, with requests signed by its rules", async ({ asA, tenants: { a } }) => {
  const id = await save(AZURE);
  await roundTrip(id, "Azure", asA, a);
  await save({ ...AZURE, storageLocations_id: id, account_key: "" });
  expect(settingsOf(id).account_key).toBe(AZURE.account_key);
  const failsWith = async (params: Params) => (await tryOut(await save({ ...AZURE, storageLocations_id: id, ...params }))).steps;
  expect(await failsWith({ account_key: Buffer.from("another key altogether").toString("base64") })).toEqual([{ step: "write", ok: false, message: "Azure answered AuthenticationFailed" }]);
  expect(await failsWith({ container: "not-there" })).toEqual([{ step: "write", ok: false, message: "Azure answered ContainerNotFound" }]);
  expect(await failsWith({ endpoint: "http://127.0.0.1:9/e2eaccount" })).toEqual([{ step: "write", ok: false, message: "The server couldn't be reached" }]);

  // The signature strings Microsoft publishes for example requests, at
  // https://learn.microsoft.com/rest/api/storageservices/authorize-with-shared-key
  const examples = [
    { method: "GET", address: "https://myaccount.blob.core.windows.net/mycontainer?restype=container&timeout=20&comp=metadata", headers: { "x-ms-version": "2015-02-21", "x-ms-date": "Fri, 26 Jun 2015 23:39:12 GMT" },
      string: "GET\n\n\n\n\n\n\n\n\n\n\n\nx-ms-date:Fri, 26 Jun 2015 23:39:12 GMT\nx-ms-version:2015-02-21\n/myaccount/mycontainer\ncomp:metadata\nrestype:container\ntimeout:20" },
    { method: "PUT", address: "http://myaccount.blob.core.windows.net/mycontainer?restype=container&timeout=30", headers: { "x-ms-version": "2015-02-21", "x-ms-date": "Fri, 26 Jun 2015 23:39:12 GMT", "Content-Length": "0" },
      string: "PUT\n\n\n\n\n\n\n\n\n\n\n\nx-ms-date:Fri, 26 Jun 2015 23:39:12 GMT\nx-ms-version:2015-02-21\n/myaccount/mycontainer\nrestype:container\ntimeout:30" },
  ];
  expect(php(`return array_map(fn($example) => AzureFileStorage::signature($example["method"], $example["address"], $example["headers"], "myaccount", $argv[2]) === base64_encode(hash_hmac("sha256", $example["string"], base64_decode($argv[2]), true)), json_decode($argv[1], true));`, JSON.stringify(examples), AZURE.account_key)).toEqual([true, true]);
  expect(php(`return FileStorage::make(["storageLocations_type" => "Azure", "storageLocations_settings" => json_encode(["storage_account" => "myaccount", "container" => "files"])])->where();`)).toBe("myaccount/files");
});

test("files are kept on an SFTP server", async ({ asA, tenants: { a } }) => {
  test.skip(sshdPath() === null, "No sshd (OpenSSH's server) on this machine, so files going to an SFTP server aren't tested. Set E2E_SSHD to where it is");
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-sshd-"));
  const server = await startSshd(directory);
  try {
    const details = { ...SFTP, port: String(server.port), username: server.username, auth: "key", password: "", private_key: server.privateKey, key_passphrase: server.passphrase, base_path: `${server.folder}/`, fingerprint: server.fingerprint };
    expect(await refusal({ ...details, key_passphrase: "wrong" })).toContain("private key couldn't be read");
    const id = await save(details);
    await roundTrip(id, "SFTP", asA, a);
    // More than is read at a time, and starting in the middle of it
    expect(await saveRules({ "kind[3]": String(id) })).toBeNull();
    const large = Buffer.alloc(2_500_000, "0123456789abcdefg");
    const link = await linkFor(asA, (await upload(asA, 3, a.assetTypeId, large, "large.txt")).s3files_id);
    expect(Buffer.from(await (await fetch(link)).arrayBuffer()).equals(large)).toBe(true);
    expect(Buffer.from(await (await fetch(link, { headers: { Range: "bytes=1000001-2300000" } })).arrayBuffer()).equals(large.subarray(1_000_001, 2_300_001))).toBe(true);
    expect(fs.readdirSync(path.join(server.folder, "uploads/E2E-TYPES")).filter((name) => name.startsWith(".")), "nothing half-sent is left").toEqual([]);

    // Edited without the key it keeps the one it has. A server that isn't the one expected is told nothing
    const failsWith = async (params: Params) => (await tryOut(await save({ ...details, storageLocations_id: id, private_key: "", key_passphrase: "", ...params }))).steps;
    expect((await failsWith({})).map((step) => step.ok)).toEqual([true, true, true]);
    const other = `SHA256:${"A".repeat(43)}`;
    expect(await failsWith({ fingerprint: other })).toEqual([{ step: "write", ok: false, message: `The server isn't the one expected: its host key's fingerprint is ${server.fingerprint}, not the one given here` }]);
    expect((await fetch(link)).status).toBe(502);
    expect(await failsWith({ username: "e2e-nobody-at-all" })).toEqual([{ step: "write", ok: false, message: "The server refused the username and private key" }]);
    expect((await failsWith({ base_path: "/e2e-not-there" }))[0]).toMatchObject({ step: "write", ok: false });
    // With no fingerprint it works, and the page says what that means
    expect((await failsWith({ fingerprint: "" })).map((step) => step.ok)).toEqual([true, true, true]);
    expect((await admin.page("/server/fileStorage.php")).body).toContain("The server&#039;s identity isn&#039;t being checked");
  } finally {
    server.stop();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test("what each type is given is checked, and its secrets are never sent back or logged", async () => {
  for (const [params, message] of [
    [{ ...WEBDAV, url: "ftp://cloud.example" }, "http:// or https://"], [{ ...WEBDAV, url: "https://user:pw@cloud.example/dav" }, "http:// or https://"], [{ ...WEBDAV, url: "https://cloud.example/dav?x=1" }, "http:// or https://"],
    [{ ...WEBDAV, url: "https://cloud.example/dav/../admin" }, "can't have . or .."], [{ ...WEBDAV, url: "https://cloud.example/dav/%2e%2e/admin" }, "can't have . or .."],
    [{ ...WEBDAV, username: "" }, "Enter the username"], [{ ...WEBDAV, username: "a:b" }, "username isn't valid"], [{ ...WEBDAV, password: "" }, "Enter the password"], [{ ...WEBDAV, password: "a\nb" }, "password isn't valid"],
    [{ ...WEBDAV, delivery: "signed" }, "downloaded"], [{ ...WEBDAV, delivery: "public", publicUrl: "https://files.example.com" }, "downloaded"], [{ ...WEBDAV, upload: "direct" }, "uploaded"],
    [{ ...AZURE, storage_account: "Not.Valid" }, "storage account's name"], [{ ...AZURE, container: "a--b" }, "container's name"], [{ ...AZURE, container: "../x" }, "container's name"], [{ ...AZURE, endpoint: "https://x.example/../y" }, "endpoint must be"],
    [{ ...AZURE, account_key: "" }, "Enter the account key"], [{ ...AZURE, account_key: "not base64!" }, "account key isn't valid"],
    [{ ...SFTP, host: "" }, "host name"], [{ ...SFTP, host: "sftp://files.example" }, "host name"], [{ ...SFTP, host: "files.example/x" }, "host name"], [{ ...SFTP, port: "0" }, "port"], [{ ...SFTP, port: "70000" }, "port"], [{ ...SFTP, port: "2x" }, "port"],
    [{ ...SFTP, username: "" }, "Enter the username"], [{ ...SFTP, password: "" }, "Enter the password"], [{ ...SFTP, auth: "luck" }, "password or a private key"], [{ ...SFTP, auth: "key" }, "Enter the private key"], [{ ...SFTP, auth: "key", private_key: "e2eNeverShown nonsense" }, "private key couldn't be read"],
    [{ ...SFTP, base_path: "/srv/../etc" }, "can't have . or .."], [{ ...SFTP, base_path: ".." }, "can't have . or .."], [{ ...SFTP, fingerprint: "aa:bb:cc" }, "SHA-256"],
    [{ ...WEBDAV, readOnly: "maybe" }, "No data"],
  ] as [Params, string][]) expect(await refusal(params), JSON.stringify(params)).toContain(message);
  expect(dbQuery("SELECT storageLocations_id FROM storageLocations")).toHaveLength(2);

  const dav = await save(WEBDAV);
  await save(AZURE);
  // Nothing listens on port 9, whether or not the server's identity would be checked
  const sftp = await save({ ...SFTP, host: "[::1]", base_path: "/", fingerprint: `${"b".repeat(43)}=` });
  expect(settingsOf(sftp)).toMatchObject({ host: "::1", base_path: "/", fingerprint: `SHA256:${"b".repeat(43)}` });
  for (const host of ["::1", "127.0.0.1"]) {
    await save({ ...SFTP, storageLocations_id: sftp, host });
    expect(await tryOut(sftp), host).toEqual({ working: false, steps: [{ step: "write", ok: false, message: "The server couldn't be reached" }] });
  }
  await save({ ...SFTP, storageLocations_id: sftp, password: "" });
  expect(settingsOf(sftp).password).toBe(SFTP.password);
  expect(await refusal({ ...SFTP, storageLocations_id: sftp, password: "", port: "10" })).toContain("Enter the password again");
  // Two locations can't be told apart by what is in them, but changing one's type is refused
  expect(await refusal({ ...WEBDAV, type: "Azure", storageLocations_id: dav })).toContain("type can't be changed");

  for (const page of ["/server/fileStorage.php", "/server/config.php", "/server/auditLog.php?q=STORAGE-LOCATION"]) seen.push((await admin.page(page)).body);
  expect(seen.some((body) => body.includes(DAV_USER)), "the page does show the username").toBe(true);
  const secrets = ["e2eNeverShown", AZURE.account_key, AZURE.account_key.slice(0, 20)];
  for (const secret of secrets) {
    expect(seen.filter((body) => body.includes(secret)), secret).toEqual([]);
    expect(dbQuery("SELECT auditLog_id FROM auditLog WHERE auditLog_actionData LIKE ?", [`%${secret}%`]), secret).toEqual([]);
    expect(dbQuery("SELECT analyticsEvents_id FROM analyticsEvents WHERE analyticsEvents_payload LIKE ?", [`%${secret}%`]), secret).toEqual([]);
  }
  expect(dbQuery("SELECT analyticsEvents_id FROM analyticsEvents WHERE analyticsEvents_payload LIKE '%PRIVATE KEY%'")).toEqual([]);
});

test("nothing is ever sent to a read-only location or deleted from it", async ({ asA, tenants: { a } }) => {
  const archive = path.join(folder, "archive");
  const details = { type: "Local", name: "E2E archive", path: archive };
  const id = await save(details);
  const file = await upload(asA, 3, a.assetTypeId); // In the built-in folder
  await move({ to: id, business: a.instanceId, kind: 3 });
  expect(fileRow(file.s3files_id).storageLocations_id).toBe(id);
  const onDisk = path.join(archive, keyOf(file));
  const readOnly = { ...details, storageLocations_id: id, readOnly: 1 };

  // It can't become read-only while anything sends files to it
  for (const [rule, reason] of [
    [{ "kind[3]": String(id) }, "used for Asset type files"], [{ [`business[${a.instanceId}]`]: String(id) }, "one business's files"],
    [{ FILES_STORAGE_LARGE_MB: "1", FILES_STORAGE_LARGE_DRIVER: String(id) }, "large files"], [{ FILES_STORAGE_DRIVER: String(id) }, "files no rule covers"],
  ] as [Record<string, string>, string][]) {
    expect(await saveRules({ "kind[3]": "", FILES_STORAGE_DRIVER: "Local", [`business[${a.instanceId}]`]: "", ...rule })).toBeNull();
    expect(await refusal(readOnly)).toContain(reason);
  }
  expect(await saveRules({ FILES_STORAGE_DRIVER: "Local" })).toBeNull();
  expect(await refusal({ storageLocations_id: 2, readOnly: 1 })).toContain("Local folder can't be read-only. It is used for files no rule covers");
  await save(readOnly);
  // Saved again without saying, it stays read-only. Another location for the same folder could delete its files, so there can't be one
  await save({ ...details, storageLocations_id: id });
  const isReadOnly = () => dbQuery<{ r: number }>("SELECT storageLocations_readOnly r FROM storageLocations WHERE storageLocations_id = ?", [id])[0].r;
  expect(isReadOnly()).toBe(1);
  expect(await refusal({ ...details, name: "E2E same folder" })).toContain("the same place as E2E archive");

  // No rule can be given it, from the page or the configuration
  for (const rule of [{ "kind[3]": String(id) }, { [`business[${a.instanceId}]`]: String(id) }, { FILES_STORAGE_LARGE_MB: "1", FILES_STORAGE_LARGE_DRIVER: String(id) }, { FILES_STORAGE_DRIVER: String(id) }]) {
    expect(await saveRules(rule as Record<string, string>), JSON.stringify(rule)).toContain("E2E archive is read-only, so no files can be sent there");
  }
  const refused = php(`return [(new Config)->formArrayProcess(["FILES_STORAGE_DRIVER" => $argv[1]], "File Storage"), (new Config)->formArrayProcess(["FILES_STORAGE_KINDS" => json_encode(["3" => $argv[1]]), "FILES_STORAGE_LARGE_MB" => "1", "FILES_STORAGE_LARGE_DRIVER" => $argv[1]], "File Storage Rules")];`, String(id));
  expect(Object.keys(refused[1]).sort()).toEqual(["FILES_STORAGE_KINDS", "FILES_STORAGE_LARGE_DRIVER"]);
  expect(JSON.stringify(refused).match(/read-only storage location takes no new files/g)).toHaveLength(3);
  // Ones that name it all the same are passed over
  setConfig({ FILES_STORAGE_KINDS: `{"3":"${id}"}`, FILES_STORAGE_LARGE_MB: "0.00001", FILES_STORAGE_LARGE_DRIVER: String(id), FILES_STORAGE_DRIVER: String(id) });
  dbQuery("UPDATE instances SET instances_storageLocation = ? WHERE instances_id = ?", [id, a.instanceId]);
  expect(php(`return [FileStorage::configured()->id(), FileStorage::rules(), FileStorage::businessLocation($argv[1]), FileStorage::forUpload(3, $argv[1], 5000)->id()];`, String(a.instanceId))).toEqual([1, { kinds: [], largeBytes: 0, largeLocation: null }, null, 1]);
  // With the built-in two read-only as well there is still any other, and with none a file is refused rather than put in one
  const other = await save({ type: "Local", name: "E2E other", path: path.join(folder, "other") });
  dbQuery("UPDATE storageLocations SET storageLocations_readOnly = 1 WHERE storageLocations_id <= 2");
  expect(php(`return FileStorage::forUpload(3, $argv[1])->id();`, String(a.instanceId))).toBe(other);
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id = ?", [other]);
  expect(succeeded(await asA.upload("/api/s3files/appUploader.php", { typeid: "3", subtype: String(a.assetTypeId), filename: "x.png", typename: "E2E-TYPES", file: { name: "x.png", mimeType: "image/png", buffer: PNG } }))).toBe(false);
  expect(php(`FileStorage::whereToMove("rules"); return $DBLIB->getValue("s3files", "COUNT(*)");`), "nothing to move, and the query holds").toBe(0);
  dbQuery("UPDATE storageLocations SET storageLocations_readOnly = 0 WHERE storageLocations_id <= 2");
  dbQuery("UPDATE instances SET instances_storageLocation = NULL");
  expect(await saveRules({ FILES_STORAGE_DRIVER: "Local" })).toBeNull();

  // Nothing is moved to it, from the page, the command line or by the engine. What it holds isn't out of place by the rules
  const newer = await upload(asA, 3, a.assetTypeId);
  expect((await admin.api("/api/server/fileStorageMove.php", { to: id })).json.error).toEqual({ code: "STATUS-ERROR", message: "E2E archive is read-only, so no files can be moved to it" });
  expect(cli("migrate", `--to=${id}`)).toMatchObject({ status: 2, output: expect.stringContaining("E2E archive is read-only") });
  expect(php(`$DBLIB->where("s3files_id", (int) $argv[1]); $file = $DBLIB->getOne("s3files"); return FileStorage::move($file, FileStorage::byId((int) $argv[2]), true);`, String(newer.s3files_id), String(id))).toEqual({ error: "readonly", moved: false, sourceDeleted: false });
  expect(php(`FileStorage::whereToMove("rules"); $DBLIB->where("s3files_id", (int) $argv[1]); return $DBLIB->getValue("s3files", "COUNT(*)");`, String(file.s3files_id))).toBe(0);

  // Its files are still read, and can be moved out, but the originals stay whatever is asked
  expect((await fetch(await linkFor(asA, file.s3files_id))).status).toBe(200);
  const out = await move({ to: "Local", business: a.instanceId, kind: 3, deleteSource: 1 });
  expect(out.notDeleted).toEqual([expect.objectContaining({ id: file.s3files_id, reason: "E2E archive is read-only" })]);
  expect(fileRow(file.s3files_id).storageLocations_id).toBe(2);
  expect(fs.existsSync(onDisk)).toBe(true);
  dbQuery("UPDATE s3files SET storageLocations_id = ? WHERE s3files_id = ?", [id, file.s3files_id]);
  // Its test only reads, a file if it holds one
  const before = fs.readdirSync(archive, { recursive: true });
  expect(await tryOut(id)).toEqual({ working: true, steps: [{ step: "read", ok: true, message: null }] });
  // A deleted file stays too, and is still recorded as there
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = NOW() - INTERVAL 40 DAY WHERE s3files_id = ?", [file.s3files_id]);
  const purge = cli("purge");
  expect(purge.output).toContain("1 deleted files are in read-only locations, so were left there");
  expect([purge.status, fs.existsSync(onDisk), fileRow(file.s3files_id).s3files_meta_physicallyStored]).toEqual([0, true, 1]);
  expect(await tryOut(id)).toEqual({ working: true, steps: [{ step: "list", ok: true, message: null }] });
  expect(fs.readdirSync(archive, { recursive: true })).toEqual(before);
  // It works for a folder this server can't write to, or that isn't there: nothing is made
  await save({ ...readOnly, storageLocations_id: "", name: "E2E mounted", path: "/proc" });
  expect(await refusal({ ...readOnly, storageLocations_id: "", name: "E2E gone", path: path.join(folder, "gone") })).toContain("doesn't exist");

  // Every type refuses before doing anything, which is what holds whoever calls it
  expect(php(`return array_map(function ($type) { $place = FileStorage::make(["storageLocations_type" => $type, "storageLocations_name" => "x", "storageLocations_readOnly" => 1]); return [$place->put("a/b.txt", __FILE__), $place->failure(), $place->delete("a/b.txt"), $place->failure()]; }, array_keys(FileStorage::TYPES));`)).toEqual(Array(5).fill([false, "It is read-only", false, "It is read-only"]));
});

test("a read-only bucket or server is only read from, even when an upload to it goes wrong", async ({ asA, tenants: { a } }) => {
  const bucket = { type: "S3", preset: "other", bucket: `${RUN}-archive`, key: "e2e", secret: "e2e", serverEndpoint: FAKE_S3_URL, name: "E2E bucket", delivery: "public", publicUrl: `${FAKE_S3_URL}/${RUN}-archive`, upload: "direct" };
  const id = await save(bucket);
  expect(await saveRules({ "kind[2]": String(id) })).toBeNull();
  const signature = await (await asA.request.post("/api/s3files/generateSignatureUppy.php", { data: { filename: "uploads/E2E-TYPES/x.png", contentType: "image/png", typeid: 2, size: PNG.length } })).json();
  await fetch(signature.url, { method: "PUT", body: PNG, headers: signature.headers });
  expect(await saveRules({ "kind[2]": "" })).toBeNull();
  await save({ ...bucket, storageLocations_id: id, readOnly: 1 });
  await clearLog(FAKE_S3_URL);
  // An upload begun before that is refused, and would be tidied up from any other
  expect(succeeded(await asA.api("/api/s3files/uploadSuccess.php", { name: signature.key, typeid: 2, subtype: a.assetTypeId, public: 0, originalName: "x.png" }))).toBe(false);
  expect(await tryOut(id)).toEqual({ working: true, steps: [{ step: "list", ok: true, message: null }] });
  // What a public one holds keeps its public link
  const file = await upload(asA, 2, a.assetTypeId);
  expect(file.storageLocations_id).toBe(2);
  dbQuery("UPDATE s3files SET storageLocations_id = ?, s3files_storage = 'S3' WHERE s3files_id = ?", [id, file.s3files_id]);
  expect(await linkFor(asA, file.s3files_id)).toBe(`${FAKE_S3_URL}/${RUN}-archive/${keyOf(file)}`);
  expect((await tryOut(id)).steps, "it isn't there").toEqual([{ step: "read", ok: false, message: "The bucket answered NoSuchKey" }]);
  expect((await log(FAKE_S3_URL)).filter((entry) => !["GET", "HEAD"].includes(entry.method))).toEqual([]);
  expect((await fetch(`${FAKE_S3_URL}/${RUN}-archive/${signature.key}`)).status).toBe(200);

  await Promise.all([clearLog(FAKE_WEBDAV_URL), clearLog(FAKE_AZURE_URL)]);
  for (const [details, wrong, message] of [[WEBDAV, { url: `${FAKE_WEBDAV_URL}/not-there` }, "The folder isn't there"], [AZURE, { container: "not-there" }, "Azure answered ContainerNotFound"]] as [Params, Params, string][]) {
    const remote = await save({ ...details, readOnly: 1 });
    expect(await tryOut(remote)).toEqual({ working: true, steps: [{ step: "list", ok: true, message: null }] });
    await save({ ...details, storageLocations_id: remote, ...wrong });
    expect((await tryOut(remote)).steps).toEqual([{ step: "list", ok: false, message }]);
  }
  expect((await log(FAKE_WEBDAV_URL)).map((entry) => entry.method)).toEqual(["PROPFIND", "PROPFIND"]);
  expect((await log(FAKE_AZURE_URL)).map((entry) => entry.method)).toEqual(["GET", "GET"]);
});

test("the page's form asks for what each type needs, and makes a location read-only", async ({ page }) => {
  await cacheCdn(page.context());
  await login(page, TEST_USER.email, TEST_USER.password);
  await page.goto("/server/fileStorage.php", { waitUntil: "domcontentloaded" });
  await page.locator("#addLocation").click();
  const shown = async (...names: string[]) => {
    for (const name of ["path", "bucket", "url", "host", "username", "password", "private_key", "fingerprint", "container", "account_key", "delivery"]) await expect(page.locator(`#location-${name}`), name).toBeVisible({ visible: names.includes(name) });
  };
  await page.locator("#location-type").selectOption("Local");
  await shown("path");
  await page.locator("#location-type").selectOption("Azure");
  await shown("container", "account_key");
  await page.locator("#location-type").selectOption("SFTP");
  await shown("host", "username", "password", "fingerprint");
  await page.locator("#location-auth").selectOption("key");
  await shown("host", "username", "private_key", "fingerprint");
  await page.locator("#location-type").selectOption("WebDAV");
  await shown("url", "username", "password");
  await page.locator("#location-name").fill("E2E <b>cloud</b>");
  await page.locator("#location-url").fill(WEBDAV.url);
  await page.locator("#location-username").fill(DAV_USER);
  await page.locator("#location-password").fill(DAV_PASSWORD);
  await page.locator("#locationForm [type=submit]").click();
  const card = page.locator(".storageDriver", { hasText: "E2E <b>cloud</b>" });
  await expect(card).toContainText("WebDAV folder");
  await expect(card.locator(".storageWarning")).toContainText("without encryption");
  await card.locator(".testLocation").click();
  await expect(card.locator(".locationResult")).toHaveText("Working: a test file was stored, read back and deleted.");

  await card.locator(".editLocation").click();
  await expect(page.locator("#location-username")).toHaveValue(DAV_USER);
  await expect(page.locator("#location-password")).toHaveValue("");
  await expect(page.locator("#location-readOnly")).not.toBeChecked();
  await page.locator("label[for=location-readOnly]").click();
  await page.locator("#locationForm [type=submit]").click();
  await expect(card.locator(".badge")).toHaveText("Read-only");
  const id = await card.getAttribute("data-driver");
  expect(settingsOf(Number(id)).password).toBe(DAV_PASSWORD);
  await expect(page.locator(`#storageRules option[value="${id}"], .moveFiles[data-to="${id}"]`), "nowhere it can be chosen").toHaveCount(0);
  await card.locator(".testLocation").click();
  await expect(card.locator(".locationResult")).toHaveText("Working: it can be read. Nothing was stored, as it is read-only.");
});
