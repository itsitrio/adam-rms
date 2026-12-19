import type { Browser, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { expect, test } from "../tenants";

/**
 * Small layout fixes for phones and tablets: an asset's Archive and Delete are small buttons at the foot of its card,
 * fields use 16px text on phones (iPhones zoom in on smaller ones when tapped), and the footer's version number
 * doesn't break into the middle of the credit line on a tablet.
 */
async function open(browser: Browser, state: Awaited<ReturnType<typeof loggedInState>>, viewport: { width: number; height: number }, url: string): Promise<Page> {
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport, hasTouch: true, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(url, { waitUntil: "load" });
  return page;
}

test("on a phone: Archive and Delete at the foot of the asset's card, and 16px fields", async ({ browser, seeded: { a, password }, tenants }) => {
  const state = await loggedInState(browser, a.users.full.email, password);
  const page = await open(browser, state, { width: 390, height: 844 }, `/asset.php?id=${tenants.a.assetTypeId}&asset=${tenants.a.assetId}`);

  const actions = page.locator("#assetCardActions");
  await expect(actions.locator("button")).toHaveText(["Archive", "Delete"]);
  // Below the asset's details, and small rather than full-width
  const details = await page.locator("#assetCurrentPlace").boundingBox();
  for (const button of [actions.locator(".archiveAssetButton"), actions.locator(".deleteAssetButton")]) {
    const found = (await button.boundingBox())!;
    expect(found.y).toBeGreaterThan(details!.y + details!.height);
    expect(found.width).toBeLessThan(200);
  }
  // The buttons still ask before doing anything
  await actions.locator(".deleteAssetButton").click();
  await expect(page.locator(".bootbox")).toContainText("Are you sure you wish to delete this asset?");

  const sizes = await page.evaluate(() =>
    ["input.form-control", "select", "textarea"].map((selector) => {
      const field = document.querySelector(selector);
      return field ? getComputedStyle(field).fontSize : `no ${selector}`;
    }),
  );
  expect(sizes).toEqual(["16px", "16px", "16px"]);
  await page.context().close();
});

test("on a tablet: the version number isn't in the middle of the footer's credit line", async ({ browser, seeded: { a, password } }) => {
  const state = await loggedInState(browser, a.users.full.email, password);
  const page = await open(browser, state, { width: 1180, height: 820 }, "/newAsset.php");
  // The version is on the credit's last line (after it) or below it, not on a line the credit carries on after
  const lastLineTop = await page.locator("#copyrightNotice").evaluate((credit) => Math.max(...Array.from(credit.getClientRects()).map((r) => r.top)));
  const version = (await page.locator("#versionLink").boundingBox())!;
  expect(version.y).toBeGreaterThanOrEqual(lastLineTop - 1);
  // Desktop fields keep their size
  expect(await page.locator("input.form-control").first().evaluate((field) => getComputedStyle(field).fontSize)).not.toBe("16px");
  await page.context().close();
});
