import type { Locator, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { expect, test } from "../tenants";

/**
 * The project and asset pages' tab bars keep to one line, on every screen. Where there's room for every tab they are
 * all in the row; where there isn't, the main tabs are in the row and the rest are in a "More" menu, which shows the
 * open tab's name when it's one of those.
 */

test.use({ hasTouch: true });

const sizes = { tablet: { width: 820, height: 1180 }, phone: { width: 390, height: 844 }, desktop: { width: 1920, height: 1080 } };

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
});

/** The tops of the bar's visible items: one value when the bar is one line */
async function rows(bar: Locator) {
  return bar.evaluate((ul) => new Set(Array.from(ul.children).filter((li) => !(li as HTMLElement).hidden).map((li) => Math.round((li as HTMLElement).offsetTop))).size);
}

async function checkBar(page: Page, bar: Locator, main: string[], label: string) {
  expect(await rows(bar), `${label}: the tab bar is one line`).toBe(1);
  await expect(bar.locator(":scope > li > .nav-link"), `${label}: only the main tabs and More are in the row`).toHaveCount(main.length + 1);
  for (const href of main) {
    const tab = bar.locator(`.nav-link[href="${href}"]`);
    await expect(tab, `${label}: ${href} is in the row`).toBeVisible();
    expect((await tab.boundingBox())!.height, `${label}: ${href} is at least 44px tall`).toBeGreaterThanOrEqual(44);
  }
  await expect(bar.locator(".tab-bar-more > .dropdown-toggle"), `${label}: More is shown`).toBeVisible();
}

/** On a screen with room for them, every tab is in the row and there's no More */
async function checkWideBar(bar: Locator, all: string[], label: string) {
  await expect(bar.locator(".tab-bar-more"), `${label}: no More`).toBeHidden();
  expect(await rows(bar), `${label}: the tab bar is one line`).toBe(1);
  expect(await bar.evaluate((ul) => ul.scrollWidth - ul.clientWidth), `${label}: the tabs fit in the bar`).toBeLessThanOrEqual(1);
  for (const href of all) await expect(bar.locator(`:scope > li > .nav-link[href="${href}"]`), `${label}: ${href} is in the row`).toBeVisible();
}

test("the project page's main tabs are on one line, with the rest under More", async ({ page, tenants: { a } }) => {
  const main = ["#details-view", "#assets-view", "#file-view", "#payments-view"];
  const bar = page.locator("#nav-bar");
  const more = bar.locator(".tab-bar-more > .dropdown-toggle");

  await page.setViewportSize(sizes.tablet);
  await page.goto(`/project/?id=${a.projectId}`);
  await checkBar(page, bar, main, "tablet");
  await expect(bar.locator('a[href="#details-view"]')).toHaveText("Overview");
  await expect(bar.locator('a[href="#file-view"]')).toHaveText("Documents");
  await expect(more).toHaveText("More");

  // A tab from the menu opens, and More then shows its name
  await more.click();
  const crew = bar.locator('.dropdown-menu a[href="#crew-view"]');
  await expect(crew).toBeVisible();
  await expect(bar.locator('.dropdown-menu a[href="#log-view"]')).toBeVisible();
  expect((await crew.boundingBox())!.height, "menu items are at least 44px tall").toBeGreaterThanOrEqual(44);
  // Opening a tab leaves the page where it is (no jump down to the tab's pane) and puts the tab in the address. The
  // page is made taller first, so it can stay scrolled whichever tab is open
  await page.evaluate(() => { document.body.style.paddingBottom = "3000px"; window.scrollTo(0, 10); });
  await crew.click();
  await expect(page.locator("#crew-view")).toBeVisible();
  await expect(page).toHaveURL(/#crew-view$/);
  expect(await page.evaluate(() => window.scrollY), "the page doesn't move when a tab opens").toBe(10);
  await page.evaluate(() => { document.body.style.paddingBottom = ""; });
  await expect(more).toHaveText("Crew");
  await expect(more).toHaveClass(/active/);
  await bar.locator('a[href="#details-view"]').click();
  await expect(more).toHaveText("More");
  await expect(more).not.toHaveClass(/active/);

  await page.setViewportSize(sizes.phone);
  await checkBar(page, bar, main, "phone");
  // A long name on More is cut short rather than pushing the row onto two lines
  await more.click();
  await bar.locator('.dropdown-menu a[href="#log-view"]').click();
  await expect(page.locator("#log-view")).toBeVisible();
  await expect(more).toHaveText("Comments & History");
  expect(await rows(bar), "phone, with a long name on More: the tab bar is one line").toBe(1);

  // On a wide screen they all fit, so every tab is in the row and More is gone. The open tab stays open
  await page.setViewportSize(sizes.desktop);
  await checkWideBar(bar, [...main, "#crew-view", "#log-view"], "desktop");
  await expect(bar.locator('a[href="#log-view"]')).toHaveClass(/active/);
  await bar.locator('a[href="#crew-view"]').click();
  await expect(page.locator("#crew-view")).toBeVisible();
  await expect(page).toHaveURL(/#crew-view$/);
  await expect(bar.locator(":scope > li > .nav-link.active")).toHaveCount(1);

  // Made narrow again, the rest go back under More, which shows the open tab
  await page.setViewportSize(sizes.tablet);
  await checkBar(page, bar, main, "tablet again");
  await expect(more).toHaveText("Crew");
  await expect(more).toHaveClass(/active/);
  await bar.locator('a[href="#details-view"]').click();
  await expect(more).toHaveText("More");

  // A tab under More opens from the page's address, and More shows its name
  await page.goto(`/project/?id=${a.projectId}#crew-view`);
  await page.reload();
  await expect(page.locator("#crew-view")).toBeVisible();
  await expect(more).toHaveText("Crew");
});

test("the asset page's main tabs are on one line, with Location and Barcodes under More", async ({ page, tenants: { a } }) => {
  const main = ["#calendarBoxAsset", "#bookingsListAsset", "#editAsset", "#maintenance"];
  const bar = page.locator("#asset-tab-bar");
  const more = bar.locator(".tab-bar-more > .dropdown-toggle");

  await page.setViewportSize(sizes.phone);
  await page.goto(`/asset.php?id=${a.assetTypeId}&asset=${a.assetId}`);
  await checkBar(page, bar, main, "phone");
  await more.click();
  await expect(bar.locator('.dropdown-menu a[href="#barcodes"]')).toBeVisible();
  await bar.locator('.dropdown-menu a[href="#location"]').click();
  await expect(page.locator("#location")).toBeVisible();
  await expect(more).toHaveText("Location");

  await page.setViewportSize(sizes.tablet);
  expect(await rows(bar), "tablet: the tab bar is one line").toBe(1);
  for (const href of main) await expect(bar.locator(`.nav-link[href="${href}"]`), `tablet: ${href} is in the row`).toBeVisible();
  await page.setViewportSize(sizes.desktop);
  await checkWideBar(bar, [...main, "#location", "#barcodes"], "desktop");
});
