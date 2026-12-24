import type { Page } from "@playwright/test";

/**
 * Opens a tab on a page with a tab bar (the project and asset pages), by its link's href (e.g. "#assets-board").
 * The main tabs are in the row; the rest are under "More" where the row has no room for them, which this opens first.
 */
export async function openTab(page: Page, href: string) {
  const link = page.locator(`.tab-bar a[href="${href}"]`);
  if (await link.evaluate((a) => !!a.closest(".tab-bar-more")) && !(await link.isVisible())) {
    await page.locator(`.tab-bar-more:has(a[href="${href}"]) > .dropdown-toggle`).click();
  }
  await link.click();
}
