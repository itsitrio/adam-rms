import type { Browser, Page } from "@playwright/test";
import { test, expect, dbQuery, seedTenants } from "../tenants";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { cacheCdn } from "../cdn";

/**
 * The dashboard on phones and tablets: the business's figures as small tiles (two to a row on a phone, four on a
 * tablet), and calendars that open in a list on a phone - a month grid is too narrow to read there - and remember
 * the view someone picks on that device.
 */

const PHONE = { width: 390, height: 844 };
const TABLET = { width: 1180, height: 820 };
const TILES = ["inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding"];
const day = (offset: number) => `${new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10)} 12:00:00`;

async function openDashboard(browser: Browser, viewport: { width: number; height: number }, email: string, password: string) {
  const context = await browser.newContext({ viewport, hasTouch: true, baseURL: BASE_URL });
  await cacheCdn(context);
  const page = await context.newPage();
  await login(page, email, password);
  await page.goto("/");
  await expect(page.locator('.dashboardWidget[data-widget="projectCalendar"] .fc-view')).toBeVisible();
  return page;
}
/** Where each tile is, by its widget name */
async function tileBoxes(page: Page) {
  const boxes: Record<string, { x: number; y: number; width: number; height: number }> = {};
  for (const widget of TILES) boxes[widget] = (await page.locator(`.dashboardWidget[data-widget="${widget}"] .statTile`).boundingBox())!;
  return boxes;
}
const calendar = (page: Page) => page.locator('.dashboardWidget[data-widget="projectCalendar"]');

test.beforeEach(({ tenants: { a } }) => {
  seedTenants(); // Removes business A's saved layouts, so A's user sees the built-in dashboard
  dbQuery("UPDATE users SET users_widgets = '' WHERE users_userid = ?", [a.users.full.id]);
  // A project in the next few weeks, so the list has something in it
  dbQuery("UPDATE projects SET projects_dates_use_start = ?, projects_dates_use_end = ? WHERE projects_id = ?", [day(2), day(3), a.projectId]);
});

test("on a phone the tiles sit two to a row and the calendar opens in a list, until Month is chosen", async ({ browser, tenants: { a, password } }) => {
  const page = await openDashboard(browser, PHONE, a.users.full.email, password);

  const tiles = await tileBoxes(page);
  expect(tiles.storageUsage.y).toBe(tiles.inventoryTotal.y);
  expect(tiles.storageUsage.x).toBeGreaterThan(tiles.inventoryTotal.x + tiles.inventoryTotal.width - 1);
  expect(tiles.userCount.y).toBeGreaterThan(tiles.inventoryTotal.y);
  expect(tiles.maintenanceOutstanding.y).toBe(tiles.userCount.y);
  expect(tiles.inventoryTotal.height).toBeLessThan(120);
  // Each tile links to its page
  await expect(page.locator('.dashboardWidget[data-widget="inventoryTotal"] a.stretched-link')).toHaveAttribute("href", /\/assets\.php$/);
  await expect(page.locator('.dashboardWidget[data-widget="userCount"] a.stretched-link')).toHaveAttribute("href", /\/instances\/users\.php$/);
  await expect(page.locator('.dashboardWidget[data-widget="maintenanceOutstanding"] a.stretched-link')).toHaveAttribute("href", /\/maintenance\/$/);
  // The project calendar has a heading, and the built-in dashboard has no second calendar
  await expect(calendar(page).locator(".card-header")).toHaveText("Project calendar");
  await expect(page.locator('.dashboardWidget[data-widget="myCalendar"]')).toHaveCount(0);

  // A list of the coming weeks, with the project in it
  await expect(calendar(page).locator(".fc-listFourWeeks-view")).toBeVisible();
  await expect(calendar(page).locator(".fc-list-event").first()).toContainText(`${a.marker} project`);
  // The title has a line of its own above the buttons, and the buttons are big enough to tap
  const title = (await calendar(page).locator(".fc-toolbar-title").boundingBox())!;
  const today = (await calendar(page).getByRole("button", { name: "Today" }).boundingBox())!;
  expect(today.y).toBeGreaterThanOrEqual(title.y + title.height - 1);
  const month = calendar(page).getByRole("button", { name: "Month" });
  expect((await month.boundingBox())!.height).toBeGreaterThanOrEqual(44);
  // Nothing runs off the side of the screen
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(PHONE.width);

  // Month, chosen on this phone, is kept after a reload
  await month.click();
  await expect(calendar(page).locator(".fc-dayGridMonth-view")).toBeVisible();
  await page.reload();
  await expect(calendar(page).locator(".fc-dayGridMonth-view")).toBeVisible();
  await expect(calendar(page).locator(".fc-listFourWeeks-view")).toHaveCount(0);
  await page.context().close();
});

test("on a tablet the four tiles share a row and the calendar opens in Month", async ({ browser, tenants: { a, password } }) => {
  const page = await openDashboard(browser, TABLET, a.users.full.email, password);
  const tiles = await tileBoxes(page);
  for (const widget of TILES) expect(tiles[widget].y, widget).toBe(tiles.inventoryTotal.y);
  // Tiles side by side are the same height
  for (const widget of TILES) expect(tiles[widget].height, widget).toBe(tiles.inventoryTotal.height);
  await expect(calendar(page).locator(".fc-dayGridMonth-view")).toBeVisible();
  await page.context().close();
});
