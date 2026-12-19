import { execFileSync } from "child_process";
import path from "path";
import { expect, test } from "@playwright/test";
import { PHP_BINARY } from "../env";

/**
 * The in-app help's pages (website/docs, shown by src/help/), checked without a server: see setup/help-lint.php.
 * A help page that links to another page, or shows a picture, that isn't there fails here before anyone sees it.
 */
const result: { pages: string[]; problems: Record<string, string[]> } = JSON.parse(
  execFileSync(PHP_BINARY, [path.join(__dirname, "..", "setup", "help-lint.php")], { encoding: "utf8", maxBuffer: 16 * 1024 * 1024 }),
);

test("the help has the user guide and the server administration pages, and not the contributor guide", () => {
  expect(result.pages).toContain("user-guide/intro");
  expect(result.pages).toContain("user-guide/assets/maintenance");
  expect(result.pages).toContain("hosting/intro");
  expect(result.pages.filter((page) => page.startsWith("contributor/"))).toEqual([]);
});

test("every help page renders", () => {
  expect(result.problems.rendering).toEqual([]);
});

test("every link in a help page goes to a page that exists, and every picture is there", () => {
  expect(result.problems.links).toEqual([]);
});

test("every help_for names an app page that exists", () => {
  expect(result.problems.helpFor).toEqual([]);
});

test("every help_server_permission and help_instance_permission is a permission", () => {
  expect(result.problems.permissions).toEqual([]);
});
