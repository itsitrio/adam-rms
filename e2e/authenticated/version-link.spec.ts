import fs from "node:fs";
import path from "node:path";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { expect, test } from "../tenants";

/** Where the Docker image build writes the version and the repository it was built from (see .github/workflows/dockerBuild.yml) */
const versionFolder = path.resolve(__dirname, "../../src/version");

/**
 * Write version files for one test, as an image build would, and take them away again after it,
 * leaving any that were already there as they were
 */
async function withVersionFiles(files: Record<string, string>, run: () => Promise<void>) {
  const folderExisted = fs.existsSync(versionFolder);
  const previous = Object.fromEntries(Object.keys(files).map((name) => {
    const file = path.join(versionFolder, name);
    return [name, fs.existsSync(file) ? fs.readFileSync(file, "utf8") : null];
  }));
  fs.mkdirSync(versionFolder, { recursive: true });
  try {
    for (const [name, content] of Object.entries(files)) fs.writeFileSync(path.join(versionFolder, name), content);
    await run();
  } finally {
    for (const [name, content] of Object.entries(previous)) {
      const file = path.join(versionFolder, name);
      if (content === null) fs.rmSync(file, { force: true });
      else fs.writeFileSync(file, content);
    }
    if (!folderExisted && fs.readdirSync(versionFolder).length === 0) fs.rmdirSync(versionFolder);
  }
}

/** The footer's version link, and its copyright and licence links, on a few pages */
async function footerLinks(page: Page) {
  return {
    version: await page.locator("#versionLink").getAttribute("href"),
    source: await page.locator("#copyrightNotice a").nth(1).getAttribute("href"),
    licence: await page.locator("#copyrightNotice a").nth(2).getAttribute("href"),
  };
}

/** With no version files, as in a copy run from a git checkout, the footer links to this fork's releases, not the upstream project's */
test("the footer version links to this repository's releases", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  for (const path of ["/", "/assets.php", "/clients.php"]) {
    await page.goto(path);
    expect(await footerLinks(page), path).toEqual({
      version: "https://github.com/itsitrio/adam-rms/releases",
      source: "https://github.com/itsitrio/adam-rms",
      licence: "https://github.com/itsitrio/adam-rms/blob/main/LICENSE",
    });
    await expect(page.locator("#copyrightNotice"), path).toContainText("Bithell Studios Ltd; © 2026");
    await expect(page.locator("#copyrightNotice"), path).toContainText("Itrio and contributors. Licensed under the GNU AGPLv3.");
  }
});

/** An image built from a release links to that release's source, in the repository it was built from (AGPLv3 section 13) */
test("the footer links to the release and repository the running copy was built from", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await withVersionFiles({ "TAG.txt": "v9.8.7\n", "REPOSITORY.txt": "https://github.com/example-org/my-fork\n" }, async () => {
    await page.goto("/");
    expect(await footerLinks(page)).toEqual({
      version: "https://github.com/example-org/my-fork/releases/tag/v9.8.7",
      source: "https://github.com/example-org/my-fork",
      licence: "https://github.com/example-org/my-fork/blob/main/LICENSE",
    });
  });
  // A repository that isn't a plain https address is ignored
  await withVersionFiles({ "TAG.txt": "v9.8.7\n", "REPOSITORY.txt": "javascript:alert(1)\n" }, async () => {
    await page.goto("/");
    expect((await footerLinks(page)).version).toBe("https://github.com/itsitrio/adam-rms/releases/tag/v9.8.7");
  });
  // Only the commit known: its commit page
  await withVersionFiles({ "COMMIT.txt": "0123abc4567def\n" }, async () => {
    await page.goto("/");
    expect((await footerLinks(page)).version).toBe("https://github.com/itsitrio/adam-rms/commit/0123abc4567def");
  });
});
