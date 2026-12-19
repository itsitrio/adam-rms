import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { expect, test, type Tenant } from "../tenants";

/**
 * List tables people use on the move (maintenance jobs, an asset's holds, clients, payments, projects) show each row
 * as a two-line item on a phone (the "table-stack" pattern in static-assets/css/responsive.css), and on a tablet keep
 * the table but scroll it sideways inside its card, so the page itself never scrolls sideways.
 */

/** Whether the page is wider than the screen, so it scrolls sideways */
const pageScrollsSideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);

async function logIn(page: Page, browser: import("@playwright/test").Browser, email: string, password: string) {
  const state = await loggedInState(browser, email, password);
  await cacheCdn(page.context());
  await page.context().addCookies(state.cookies);
}

test.describe("on a phone", () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

  const lists: { name: string; url: (t: Tenant) => string; table: string; row?: string; button?: string }[] = [
    { name: "maintenance jobs", url: () => "/maintenance/", table: ".card table.table-stack" },
    { name: "an asset's holds", url: (t) => `/asset.php?id=${t.assetTypeId}&asset=${t.assetId}`, table: "#assetHolds table", row: "tr:has(.assetHoldRemove)", button: ".assetHoldRemove" },
    { name: "clients", url: () => "/clients.php", table: ".card table.table-stack", button: ".archiveButton" },
    { name: "payments", url: () => "/ledger.php", table: ".card table.table-stack" },
    { name: "projects", url: () => "/project/list.php", table: ".card table.table-stack" },
  ];

  test("list tables show each row as an item that can be tapped, the page doesn't scroll sideways and row buttons are in reach", async ({ page, browser, asA, seeded: { a, password } }) => {
    await logIn(page, browser, a.users.full.email, password);
    // A hold that can be taken off from the asset page, whatever other specs have left on the asset
    const saved = await asA.api("/api/assets/holds/save.php", {
      instances_id: a.instanceId, assets_id: a.assetId, assetHolds_assignMode: "ALLOW", assetHolds_dispatchMode: "BLOCK", assetHolds_overridable: 1, assetHolds_reason: "Loose handle",
    });
    expect(saved.json).toMatchObject({ result: true });
    for (const list of lists) {
      await test.step(list.name, async () => {
        await page.goto(list.url(a), { waitUntil: "load" });
        expect(await pageScrollsSideways(page), `${list.name} scrolls sideways`).toBe(false);
        const table = page.locator(list.table).first();
        await expect(table.locator("thead")).toBeHidden();
        // The first row with a title (the project list has an empty row before its first project)
        const row = (list.row ? table.locator(list.row) : table.locator("tbody > tr", { has: page.locator(".stack-title") })).first();
        await expect(row).toBeVisible();
        expect(await row.evaluate((r) => getComputedStyle(r).display)).toBe("flex");
        // The row's title is on its first line, and nothing in the row is wider than the screen
        await expect(row.locator(".stack-title").first()).toBeVisible();
        const rowBox = (await row.boundingBox())!;
        expect(rowBox.x + rowBox.width).toBeLessThanOrEqual(390);
        if (list.button) {
          const button = row.locator(list.button);
          await button.scrollIntoViewIfNeeded();
          await expect(button).toBeInViewport({ ratio: 1 });
          const box = (await button.boundingBox())!;
          expect(box.x + box.width, `${list.name}'s ${list.button} is off the screen`).toBeLessThanOrEqual(390);
          expect(box.height).toBeGreaterThanOrEqual(44);
        }
      });
    }

    // Tapping anywhere on a maintenance job opens it
    await page.goto("/maintenance/", { waitUntil: "load" });
    const row = page.locator("table.table-stack tbody > tr").first();
    const href = await row.locator("a.stack-link").getAttribute("href");
    const box = (await row.boundingBox())!;
    // Bottom right of the item, away from the "#12" link itself
    await page.touchscreen.tap(box.x + box.width - 20, box.y + box.height - 6);
    await expect(page).toHaveURL(href!);
    await asA.api("/api/assets/holds/delete.php", { instances_id: a.instanceId, assetHolds_id: saved.json.response.assetHolds_id });
  });
});

test.describe("on a tablet", () => {
  test.use({ viewport: { width: 820, height: 1180 }, hasTouch: true });

  test("the maintenance table scrolls inside its card rather than widening the page", async ({ page, browser, seeded: { a, password } }) => {
    await logIn(page, browser, a.users.full.email, password);
    await page.goto("/maintenance/", { waitUntil: "load" });
    expect(await pageScrollsSideways(page)).toBe(false);
    const table = page.locator("table.table-stack").first();
    // Still a table at this width
    await expect(table.locator("thead")).toBeVisible();
    expect(await table.locator("tbody > tr").first().evaluate((r) => getComputedStyle(r).display)).toBe("table-row");
    expect(await table.evaluate((t) => getComputedStyle(t.parentElement!).overflowX)).toBe("auto");
  });
});
