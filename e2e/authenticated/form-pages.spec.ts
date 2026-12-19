import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { dbQuery, expect, formData, test } from "../tenants";

/**
 * Pages that are one form, such as New Asset: the card grows with the screen up to about 960px wide instead of
 * taking a fixed half of it, fields that belong together sit two to a row on tablets, and on a phone the form is one
 * column that fits the screen. The links under the fields are buttons big enough to tap.
 */

const tabletLandscape = { width: 1180, height: 820 };
const tabletPortrait = { width: 820, height: 1180 };
const phone = { width: 390, height: 844 };

const box = async (page: Page, selector: string) => (await page.locator(selector).first().boundingBox())!;

/** Whether the Manufacturer and Asset Type fields are side by side: same top, Asset Type to the right */
async function manufacturerAndTypeShareARow(page: Page) {
  const manufacturer = await box(page, "#manufacturer + .select2");
  const type = await box(page, "#assetType + .select2");
  return Math.abs(manufacturer.y - type.y) < 2 && type.x > manufacturer.x + manufacturer.width;
}

test("New Asset is wide with fields side by side on tablets, one column on phones, and still adds an asset", async ({ browser, asA, tenants: { a, password } }) => {
  test.setTimeout(60_000);
  // An asset type made by "Unknown/Generic" (manufacturer 1), the one the page starts on
  const typeName = `Form page type ${Date.now()}`;
  const created = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: 1, assetCategories_id: a.categoryId, assetTypes_name: typeName, assetTypes_dayRate: "1.00",
  }) });
  const typeId: number = created.json.response.assetTypes_id;
  const state = await loggedInState(browser, a.users.full.email, password);

  for (const [name, viewport] of Object.entries({ tabletLandscape, tabletPortrait, phone })) {
    const context = await browser.newContext({ baseURL: BASE_URL, viewport, hasTouch: true, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy) });
    await cacheCdn(context);
    await context.addCookies(state.cookies);
    const page = await context.newPage();
    await page.goto("/newAsset.php", { waitUntil: "load" });
    const card = await box(page, "#addNewForm");

    if (name === "phone") {
      expect(await manufacturerAndTypeShareARow(page), name).toBe(false);
      // Nothing makes the page wider than the screen
      expect(await page.evaluate(() => document.documentElement.scrollWidth), name).toBeLessThanOrEqual(viewport.width);
    } else {
      expect(card.width, name).toBeGreaterThan(700);
      expect(await manufacturerAndTypeShareARow(page), name).toBe(true);
    }

    // The actions under the fields are buttons, at least 44px tall on a touch screen
    for (const action of ["#unknownManufacturerShortlink", "#addNewType", "#saveButton"]) {
      expect((await box(page, action)).height, `${name} ${action}`).toBeGreaterThanOrEqual(44);
    }

    if (name === "tabletPortrait") {
      // "Add new type" shows the new type's details with fields paired, and a hidden field leaves no gap
      await page.locator("#addNewType").click();
      const typeName = await box(page, "#addNewType-name");
      const productLink = await box(page, "#addNewType-productLink");
      expect(Math.abs(typeName.y - productLink.y)).toBeLessThan(2);
      const field1 = await box(page, '.definableFieldsGroup[data-fieldcount="1"]');
      const field2 = await box(page, '.definableFieldsGroup[data-fieldcount="2"]');
      expect(Math.abs(field1.y - field2.y)).toBeLessThan(2);
      expect(field2.x).toBeGreaterThan(field1.x);
    }

    if (name === "tabletLandscape") {
      // Choosing the type and saving still adds the asset, with what the page shows after choosing a type
      await page.locator("#assetType + .select2").click();
      await page.locator('.select2-search__field[aria-controls="select2-assetType-results"]').fill(typeName);
      await page.locator(".select2-results__option", { hasText: typeName }).click();
      await expect(page.locator("#assetTagDiv")).toBeVisible();
      // Asset Groups and Asset Tag share a row
      expect(Math.abs((await box(page, "#assetGroupsDiv")).y - (await box(page, "#assetTagDiv")).y)).toBeLessThan(2);
      await page.locator('label[for="assetUnserialized"]').click();
      await page.locator("#assetQuantity").fill("3");
      await expect(page.locator("#saveButton")).toHaveClass(/btn-primary/);
      const saved = page.waitForResponse((r) => r.url().includes("/api/assets/newAssetFromType.php"));
      await page.locator("#saveButton").click();
      expect((await (await saved).json()).result).toBe(true);
      expect(dbQuery("SELECT assets_quantity, instances_id FROM assets WHERE assetTypes_id = ? AND assets_deleted = 0", [typeId])).toEqual([{ assets_quantity: 3, instances_id: a.instanceId }]);
    }
    await context.close();
  }
});
