import type { Locator, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { expect, test } from "../tenants";

/**
 * The project and asset pages' tab bars keep to one line on tablets and phones: the main tabs stay in the row and the
 * rest go into a "More" menu, which shows the open tab's name when it's one of those. On a wide screen every tab is
 * in the row, as before.
 */

test.use({ hasTouch: true });

const sizes = { tablet: { width: 820, height: 1180 }, phone: { width: 390, height: 844 } };

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
});

/** The tops of the bar's visible items: one value when the bar is one line */
async function rows(bar: Locator) {
  return bar.evaluate((ul) => new Set(Array.from(ul.children).filter((li) => !(li as HTMLElement).hidden).map((li) => Math.round((li as HTMLElement).offsetTop))).size);
}

async function checkCollapsed(page: Page, bar: Locator, main: string[], label: string) {
  expect(await rows(bar), `${label}: the tab bar is one line`).toBe(1);
  for (const href of main) {
    const tab = bar.locator(`.nav-link[href="${href}"]`);
    await expect(tab, `${label}: ${href} is in the row`).toBeVisible();
    expect((await tab.boundingBox())!.height, `${label}: ${href} is at least 44px tall`).toBeGreaterThanOrEqual(44);
  }
  await expect(bar.locator(".tab-bar-more > .dropdown-toggle"), `${label}: More is shown`).toBeVisible();
}

test("the project page's tabs fit on one line, with the rest under More", async ({ page, tenants: { a } }) => {
  const main = ["#details-view", "#assets-view", "#file-view", "#payments-view"];
  const bar = page.locator("#nav-bar");
  const more = bar.locator(".tab-bar-more > .dropdown-toggle");

  await page.setViewportSize(sizes.tablet);
  await page.goto(`/project/?id=${a.projectId}`);
  await checkCollapsed(page, bar, main, "tablet");
  await expect(bar.locator('a[href="#details-view"]')).toHaveText("Overview");
  await expect(bar.locator('a[href="#file-view"]')).toHaveText("Documents");
  await expect(more).toHaveText("More");

  // A tab from the menu opens, and More then shows its name
  await more.click();
  const crew = bar.locator('.dropdown-menu a[href="#crew-view"]');
  await expect(crew).toBeVisible();
  await expect(bar.locator('.dropdown-menu a[href="#log-view"]')).toBeVisible();
  expect((await crew.boundingBox())!.height, "menu items are at least 44px tall").toBeGreaterThanOrEqual(44);
  await crew.click();
  await expect(page.locator("#crew-view")).toBeVisible();
  await expect(more).toHaveText("Crew");
  await expect(more).toHaveClass(/active/);
  await bar.locator('a[href="#details-view"]').click();
  await expect(more).toHaveText("More");
  await expect(more).not.toHaveClass(/active/);

  await page.setViewportSize(sizes.phone);
  await checkCollapsed(page, bar, main, "phone");
  // A long name on More is cut short rather than pushing the row onto two lines
  await more.click();
  await bar.locator('.dropdown-menu a[href="#log-view"]').click();
  await expect(page.locator("#log-view")).toBeVisible();
  await expect(more).toHaveText("Comments & History");
  expect(await rows(bar), "phone, with a long name on More: the tab bar is one line").toBe(1);

  // Wide enough for every tab: all in the row and no More
  await page.setViewportSize({ width: 1600, height: 900 });
  await expect(more).toBeHidden();
  await expect(bar.locator('.nav-link[href="#crew-view"]')).toBeVisible();
  expect(await rows(bar), "desktop: the tab bar is one line").toBe(1);
});

test("the asset page's tabs fit on one line, with Location and Barcodes under More", async ({ page, tenants: { a } }) => {
  const main = ["#calendarBoxAsset", "#bookingsListAsset", "#editAsset", "#maintenance"];
  const bar = page.locator("#asset-tab-bar");
  const more = bar.locator(".tab-bar-more > .dropdown-toggle");

  await page.setViewportSize(sizes.phone);
  await page.goto(`/asset.php?id=${a.assetTypeId}&asset=${a.assetId}`);
  await checkCollapsed(page, bar, main, "phone");
  await more.click();
  await expect(bar.locator('.dropdown-menu a[href="#barcodes"]')).toBeVisible();
  await bar.locator('.dropdown-menu a[href="#location"]').click();
  await expect(page.locator("#location")).toBeVisible();
  await expect(more).toHaveText("Location");

  await page.setViewportSize(sizes.tablet);
  expect(await rows(bar), "tablet: the tab bar is one line").toBe(1);
  for (const href of main) await expect(bar.locator(`.nav-link[href="${href}"]`), `tablet: ${href} is in the row`).toBeVisible();
});
