import { execFileSync } from "child_process";
import fs from "fs";
import path from "path";
import { expect, test } from "@playwright/test";
import { PHP_BINARY } from "../env";
import { migrationClashes } from "../migrations";

/**
 * Checks on the source that need no server or database (see setup/lint.php). They catch a broken
 * file wherever it is, including pages and templates no other test happens to load.
 */
let problems: Record<string, string[]>;
// Not while the file loads: Playwright loads it once to list the tests and again to run them
test.beforeAll(() => {
  problems = JSON.parse(execFileSync(PHP_BINARY, [path.join(__dirname, "..", "setup", "lint.php")], { encoding: "utf8", maxBuffer: 16 * 1024 * 1024 }));
});

test("every PHP file parses", () => {
  expect(problems.php).toEqual([]);
});

test("every require/include of a file relative to __DIR__ finds that file", () => {
  expect(problems.includes).toEqual([]);
});

test("every Twig template compiles, with only filters, functions and tags that exist", () => {
  expect(problems.twig).toEqual([]);
});

test("every template named in a render() call or an extends/include/embed/import tag exists", () => {
  expect(problems.templates).toEqual([]);
});

test("links to AdamRMS pages open in the same tab, apart from the allowed ones (print views, previews, embeds...)", () => {
  expect(problems.newTabs).toEqual([]);
});

test("every migration has its own version and class name", () => {
  expect(migrationClashes()).toEqual({ versions: [], classNames: [] });
});

test("no badge uses Bootstrap's light style, which can't be read in some themes", () => {
  // Written as a class (badge-light) or as a status's "badge" => "light". The theme audit only sees badges its records show
  const root = path.join(__dirname, "..", "..");
  const files = fs.readdirSync(path.join(root, "src"), { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile() && /\.(php|twig)$/.test(entry.name)).map((entry) => path.join(entry.parentPath, entry.name));
  const light = files.filter((file) => /badge-light|["']?badge["']?\s*(=>|:)\s*["']light["']/.test(fs.readFileSync(file, "utf8")));
  expect(light.map((file) => path.relative(root, file))).toEqual([]);
});

test("nothing in the app, its migrations or its image sends telemetry to Bithell Studios' server", () => {
  const root = path.join(__dirname, "..", "..");
  const files = ["Dockerfile", "migrate.sh", "phinx.php"].map((file) => path.join(root, file));
  for (const dir of ["src", "db", "docker", "bin"]) {
    for (const entry of fs.readdirSync(path.join(root, dir), { recursive: true, withFileTypes: true })) {
      if (entry.isFile()) files.push(path.join(entry.parentPath, entry.name));
    }
  }
  const mentions = files.filter((file) => fs.existsSync(file) && fs.readFileSync(file, "utf8").includes("telemetry.bithell.studio"));
  expect(mentions.map((file) => path.relative(root, file))).toEqual([]);
});
