import type { Locator } from "@playwright/test";
import { test, expect } from "../fixtures";
import { test as tenantsTest } from "../tenants";

/**
 * The top bar: Log out, the business switcher and the theme are in the account menu behind the user's picture (next
 * to the menu button, a slightly-off tap logged people out). On phones the search is a button that opens a box over
 * the bar, and a bar along the bottom has Dashboard, Assets, Projects, Scan and More.
 */
async function box(locator: Locator) {
  const found = await locator.boundingBox();
  expect(found, "it has a size on the page").not.toBeNull();
  return found!;
}

test.describe("on a phone", () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

  test("the bottom bar, search and the account menu", async ({ page }) => {
    await page.goto("/assets.php", { waitUntil: "load" });

    // The bottom bar: five places, the section being shown highlighted, tall enough to tap
    const bar = page.locator("#bottom-bar");
    await expect(bar).toBeVisible();
    await expect(bar.locator(".bottom-bar-item")).toHaveText(["Dashboard", "Assets", "Projects", "Scan", "More"]);
    await expect(bar.locator(".bottom-bar-item.active")).toHaveText("Assets");
    const barBox = await box(bar);
    expect(barBox.height).toBeGreaterThanOrEqual(52);
    expect(barBox.y + barBox.height).toBeCloseTo(844, 0);
    // The end of the page doesn't hide behind it
    const footerPadding = await page.locator("#main-footer").evaluate((footer) => parseFloat(getComputedStyle(footer).paddingBottom));
    expect(footerPadding).toBeGreaterThanOrEqual(barBox.height);

    // The menu button and the account button are apart, and big enough to tap
    const menu = await box(page.locator("#menu-button"));
    const account = await box(page.locator("#account-menu-button"));
    for (const button of [menu, account]) {
      expect(button.width).toBeGreaterThanOrEqual(44);
      expect(button.height).toBeGreaterThanOrEqual(44);
    }
    expect(account.x).toBeGreaterThan(menu.x + menu.width + 100);
    // The bar names the page, or the business when the page has no title
    await expect(page.locator("#top-bar-title")).toBeVisible();
    await expect(page.locator("#top-bar-title")).toHaveText(/\S/);

    // Search is a button that opens a box over the bar; Escape closes it
    const searchBox = page.locator("#top-bar-search input[name=term]");
    await expect(searchBox).toBeHidden();
    await page.locator("#top-bar-search-open").tap();
    await expect(searchBox).toBeVisible();
    await expect(searchBox).toBeFocused();
    expect((await box(searchBox)).width).toBeGreaterThan(250);
    await page.keyboard.press("Escape");
    await expect(searchBox).toBeHidden();
    // ...and so does its close button
    await page.locator("#top-bar-search-open").tap();
    await page.locator("#top-bar-search-close").tap();
    await expect(searchBox).toBeHidden();

    // More opens the sidebar
    await bar.getByText("More").tap();
    await expect(page.locator("body")).toHaveClass(/\bsidebar-open\b/);
    await page.locator("#sidebar-overlay").click({ position: { x: 370, y: 400 } });
    await expect(page.locator("body")).not.toHaveClass(/\bsidebar-open\b/);

    // The account menu, with Log out last
    await page.locator("#account-menu-button").tap();
    const items = page.locator("#account-menu .dropdown-menu");
    await expect(items.locator("#account-link")).toBeVisible();
    await expect(items.getByText("Switch business")).toBeVisible();
    await expect(items.locator("#toggle-theme")).toContainText("Switch to");
    await expect(items.locator("#help-menu-link")).toBeVisible();
    await expect(items.locator("a.dropdown-item:visible").last()).toHaveText("Log out");
    // Log out logs out: the page it lands on is no longer the app's
    await Promise.all([
      page.waitForURL((url) => url.pathname === "/", { waitUntil: "load" }),
      items.locator("#logout-link").tap(),
    ]);
    await expect(page.locator("#account-menu-button")).toHaveCount(0);
  });
});

test.describe("on a tablet", () => {
  test.use({ viewport: { width: 820, height: 1180 }, hasTouch: true });

  test("there's no bottom bar, and search, help and the business's name are in the top bar", async ({ page }) => {
    await page.goto("/", { waitUntil: "load" });
    await expect(page.locator("#bottom-bar")).toBeHidden();
    await expect(page.locator("#top-bar-search input[name=term]")).toBeVisible();
    await expect(page.locator("#top-bar-search-open")).toBeHidden();
    await expect(page.locator("#top-bar-title")).toBeHidden();
    await expect(page.locator("#help-link")).toBeVisible();
    await expect(page.locator("#account-menu-button .account-business")).toBeVisible();
    await page.locator("#account-menu-button").tap();
    await expect(page.locator("#logout-link")).toBeVisible();
    // The ? is in the bar, so the menu doesn't repeat it
    await expect(page.locator("#help-menu-link")).toBeHidden();
  });
});

tenantsTest("the bottom bar only links to what the user may open, as the sidebar does", async ({ asA, asLimitedA }) => {
  const links = (body: string) => {
    const start = body.indexOf('id="bottom-bar"');
    return [...body.slice(start, body.indexOf("</nav>", start)).matchAll(/href="([^"]*)"/g)].map((match) => match[1].replace(/^https?:\/\/[^/]+/, ""));
  };
  // Business A's full user may scan barcodes; its limited user may view projects but not scan
  expect(links((await asA.page("/")).body)).toEqual(["/", "/assets.php", "/project/list.php", "/maintenance/barcode.php", "#"]);
  expect(links((await asLimitedA.page("/")).body)).toEqual(["/", "/assets.php", "/project/list.php", "#"]);
});
