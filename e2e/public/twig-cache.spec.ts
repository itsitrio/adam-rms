import { execFileSync } from "child_process";
import { createHash } from "crypto";
import fs from "fs";
import os from "os";
import path from "path";
import { expect, test } from "@playwright/test";
import { APP_ENV, PHP_BINARY } from "../env";

/**
 * Outside development mode the app caches compiled templates. That cache used to be the shared temp folder, never
 * checked for changes: after an upgrade on a server where the temp folder survives (no fresh Docker container), pages
 * kept coming from the old version's templates, and two copies of the app on one server used each other's.
 */
const repoRoot = path.join(__dirname, "..", "..");
const srcDir = path.join(repoRoot, "src");

function renderOutsideDevMode(template: string): { output: string; cache: string; autoReload: boolean } {
  const { DEV_MODE: _devMode, ...env } = { ...process.env, ...APP_ENV };
  return JSON.parse(
    execFileSync(PHP_BINARY, [path.join(__dirname, "..", "setup", "twig-cache.php"), template], { cwd: repoRoot, env, encoding: "utf8" }),
  );
}

test("a template changed by an upgrade is compiled again, not served from the cache", () => {
  const name = `e2e-twig-cache-${process.pid}-${Date.now()}.twig`;
  const file = path.join(srcDir, name);
  try {
    fs.writeFileSync(file, "before the upgrade");
    const past = new Date(Date.now() - 3600_000);
    fs.utimesSync(file, past, past);
    expect(renderOutsideDevMode(name).output).toBe("before the upgrade");

    fs.writeFileSync(file, "after the upgrade");
    const future = new Date(Date.now() + 60_000); // Later than the compiled copy, as an upgraded file would be
    fs.utimesSync(file, future, future);
    expect(renderOutsideDevMode(name).output).toBe("after the upgrade");
  } finally {
    fs.rmSync(file, { force: true });
  }
});

test("each copy of the app has its own folder of compiled templates", () => {
  const { cache, autoReload } = renderOutsideDevMode("404.twig");
  expect(autoReload).toBe(true);
  const id = createHash("sha1").update(fs.realpathSync(srcDir)).digest("hex").slice(0, 16);
  expect(path.basename(cache)).toBe(`twig-${id}`);
  expect(path.resolve(path.dirname(cache))).toBe(path.resolve(os.tmpdir()));
});
