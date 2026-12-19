import type { Locator, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, newProject } from "../projects";
import { startFakeS3, uploadFile, type FakeS3 } from "../s3";
import { dbQuery, expect, formData, succeeded, test, type Session, type Tenant } from "../tenants";
import { openTab } from "../tabs";

/**
 * Links to other AdamRMS pages open in the same tab (issue 55). They stay ordinary links, so a middle-click
 * still opens the page in a new tab and leaves the one you were on where it was.
 */

let s3: FakeS3;
test.beforeEach(async ({ page, tenants: { a, password } }) => {
  s3 = await startFakeS3();
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
});
test.afterEach(async () => {
  await s3.stop();
  dbQuery("DELETE FROM s3files WHERE s3files_original_name = 'Uploaded_by_e2e.pdf' OR s3files_original_name = 'Uploaded by e2e.pdf'");
});

/** Middle-clicks `link` (opens a new tab, this page stays put), then clicks it (this tab goes to the asset, no new tab) */
async function expectSameTabLink(page: Page, link: Locator, assetId: number) {
  const assetPage = new RegExp(`/asset\\.php\\?.*asset=${assetId}\\b`);
  const context = page.context();
  const here = page.url();
  const before = context.pages().length;

  const newTab = context.waitForEvent("page");
  await link.click({ button: "middle" });
  const opened = await newTab;
  // The new tab starts on about:blank, so wait for it to get to the asset rather than reading its address at once
  await expect(opened, "middle-click opens the asset in a new tab").toHaveURL(assetPage, { timeout: 10_000 });
  expect(page.url(), "middle-click leaves this tab where it was").toBe(here);
  await opened.close();

  let tabsOpened = 0;
  const count = () => tabsOpened++;
  context.on("page", count);
  await link.click();
  await expect(page, "a plain click goes to the asset in this tab").toHaveURL(assetPage, { timeout: 10_000 });
  await expect(page.locator(".content-wrapper")).toBeVisible();
  context.off("page", count);
  expect(tabsOpened, "a plain click opens no new tab").toBe(0);
  expect(context.pages()).toHaveLength(before);
}

async function newAssetOfNewType(asA: Session, a: Tenant, typeName: string) {
  const type = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: typeName,
  }) });
  const typeId = type.json.response.assetTypes_id as number;
  const asset = (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: typeId }) })).json.response.assets_id as number;
  return { typeId, asset };
}

test("the assets page's links to an asset open in the same tab, in the table and in the cards", async ({ page, asA, tenants: { a } }) => {
  const typeName = `Same tab type ${Date.now()}`;
  const { typeId, asset } = await newAssetOfNewType(asA, a, typeName);
  // An image, so the cards link the picture to the asset too
  expect(succeeded(await uploadFile(asA, s3, { typeid: 2, subtype: typeId }))).toBe(true);
  const search = `/assets.php?keyword[]=${encodeURIComponent(typeName)}`;

  await page.goto(`${search}&view=table`);
  const row = page.locator("#assetSearchTable tbody tr", { hasText: typeName });
  await expectSameTabLink(page, row.locator("a", { hasText: typeName }), asset);
  await page.goto(`${search}&view=table`);
  await expectSameTabLink(page, row.locator('a.btn[href*="/asset.php"]'), asset);

  await page.goto(`${search}&view=grid`);
  const card = page.locator(".card", { has: page.locator("h2", { hasText: typeName }) });
  await expectSameTabLink(page, card.locator('.card-body a[href*="/asset.php"]').first(), asset);
  await page.goto(`${search}&view=grid`);
  await expectSameTabLink(page, card.locator('.card-footer a[href*="/asset.php"]'), asset);
});

test("a project's asset list and dispatch board link to the asset in the same tab", async ({ page, asA, tenants: { a } }) => {
  const { asset } = await newAssetOfNewType(asA, a, `Same tab project type ${Date.now()}`);
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-03-01 09:00:00", end: "2037-03-02 18:00:00" });
  expect((await assign(asA, a, project, asset)).json).toMatchObject({ result: true });
  const link = (pane: string) => page.locator(`${pane} a[href*="/asset.php"][href*="asset=${asset}&"]`).first();

  await page.goto(`/project/?id=${project}`);
  await page.locator('a[href="#assets-view"]').click();
  // The list opens on a summary: pick this business, then unfold the asset's category
  await page.locator('#assets-view a[href="#asset-list-tabs-thisinstance"]').click();
  await page.locator(`#asset-list-tabs-thisinstance tr.showHideFilter[data-filter="categoryFilter${a.categoryId}"]`).click();
  await expectSameTabLink(page, link("#asset-list-tabs-thisinstance"), asset);

  await page.goto(`/project/?id=${project}`);
  await openTab(page, "#assets-board");
  await expectSameTabLink(page, link("#assets-board"), asset);
});
