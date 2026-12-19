import { execFileSync } from "child_process";
import fs from "fs";
import path from "path";
import { PHP_BINARY } from "../env";
import { DATABASE, SCREENSHOTS_ENV, SEED_FILE } from "./env";

/**
 * Starts the screenshots' database from nothing each run: drops and recreates it (reset.php), applies every
 * migration and the Phinx seeders, fills it with the demo business (seed.php), then adds the clients' payments and
 * the finance cache with the app's own sums (finance.php). Never touches the e2e suite's database.
 */
export default function globalSetup() {
  const repoRoot = path.resolve(__dirname, "..", "..");
  const run = (args: string[], input?: string) =>
    execFileSync(PHP_BINARY, args, { cwd: repoRoot, env: { ...process.env, ...SCREENSHOTS_ENV }, input, stdio: [input === undefined ? "ignore" : "pipe", "pipe", "inherit"] }).toString();

  console.log(`Screenshots: loading the demo business into the database ${DATABASE}`);
  run(["e2e/screenshots/reset.php"]);
  run(["vendor/bin/phinx", "migrate", "-q"]);
  run(["vendor/bin/phinx", "seed:run", "-q"]);
  const seed = run(["e2e/screenshots/seed.php"]);
  fs.mkdirSync(path.dirname(SEED_FILE), { recursive: true });
  fs.writeFileSync(SEED_FILE, seed);
  process.stdout.write(run(["e2e/screenshots/finance.php"], seed));
}
