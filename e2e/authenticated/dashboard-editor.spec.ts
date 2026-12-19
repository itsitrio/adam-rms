import type { Page } from "@playwright/test";
import { test, expect, dbQuery, newSession, seedTenants, succeeded, type Session } from "../tenants";
import { BASE_URL } from "../env";

declare const $: any; // jQuery, in the page
import { login } from "../fixtures";
import { cacheCdn } from "../cdn";

/**
 * The dashboard people arrange for themselves (issue 56): each person's own layout in each business, the
 * business's default for everyone or for one role, and the old "hide this widget" list (users_widgets, set by
 * api/account/widgetToggle.php) that the mobile app and the business stats page still use.
 */

/** The built-in dashboard, which everyone sees until they or their business arrange it. "My calendar" isn't in it */
const BUILT_IN = ["inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding", "myMaintenance", "projectCalendar"];
/** The business-wide figures need BUSINESS:BUSINESS_STATS:VIEW, which A's limited user doesn't have */
const LIMITED_BUILT_IN = ["myMaintenance", "projectCalendar"];

/** The widgets a dashboard shows, in order, with their widths */
function widgets(html: string) {
  return [...html.matchAll(/class="[^"]*dashboardWidget"[^>]*data-widget="(\w+)"[^>]*data-width="(\w+)"/g)].map((m) => ({ widget: m[1], width: m[2] }));
}
async function shown(session: Session) {
  return widgets((await session.page("/")).body).map((w) => w.widget);
}
const layout = (...names: string[]) => JSON.stringify(names.map((widget) => ({ widget, width: "half" })));
const setHidden = (userId: number, hidden: string) => dbQuery("UPDATE users SET users_widgets = ? WHERE users_userid = ?", [hidden, userId]);

async function openDashboard(page: Page, email: string, password: string) {
  await cacheCdn(page.context());
  await login(page, email, password);
  await page.goto("/");
}
/** Saving reloads the page: wait for that, so the checks after it read the saved dashboard, not the edited one */
async function saveAndWaitForReload(page: Page) {
  const reloaded = page.waitForEvent("framenavigated", (frame) => frame === page.mainFrame());
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await reloaded;
  await page.waitForLoadState("domcontentloaded");
}
async function domWidgets(page: Page) {
  return page.locator("#dashboardWidgets .dashboardWidget").evaluateAll((els) => els.map((el) => ({ widget: el.getAttribute("data-widget"), width: el.getAttribute("data-width") })));
}

test.beforeEach(({ tenants: { a, b } }) => {
  seedTenants();
  for (const user of [a.users.full, a.users.limited, b.users.full, b.users.limited]) setHidden(user.id, "");
});

test("someone with no layout of their own sees the built-in dashboard", async ({ asA, asLimitedA }) => {
  const html = (await asA.page("/")).body;
  expect(widgets(html).map((w) => w.widget)).toEqual(BUILT_IN);
  // The business's figures are quarter-width tiles, four to a row
  expect(widgets(html).slice(0, 4).every((w) => w.width === "quarter")).toBe(true);
  expect(widgets(html).slice(4).every((w) => w.width === "full")).toBe(true);
  // My calendar is left out, but can still be added
  expect(html).toContain('class="list-group-item list-group-item-action dashboardAddWidget" data-widget="myCalendar"');
  expect(await shown(asLimitedA)).toEqual(LIMITED_BUILT_IN);
});

test("reordering, resizing, removing and adding widgets is saved and kept after a reload", async ({ page, tenants: { a, password } }) => {
  setHidden(a.users.full.id, "userCount"); // Hidden the old way, so it's one they can add
  await openDashboard(page, a.users.full.email, password);
  expect((await domWidgets(page)).map((w) => w.widget)).not.toContain("userCount");

  await page.getByRole("button", { name: "Edit dashboard" }).click();
  await page.getByRole("button", { name: "Move Maintenance jobs outstanding up" }).click(); // From the keyboard-friendly buttons
  await page.getByRole("combobox", { name: "Width of Assets" }).selectOption("half");
  await page.getByRole("button", { name: "Remove My maintenance jobs" }).click();
  const shownModal = page.evaluate(() => new Promise((resolve) => $("#dashboardAddModal").one("shown.bs.modal", resolve)));
  await page.getByRole("button", { name: "Add a widget" }).click();
  await shownModal;
  await page.locator("#dashboardAddModal").getByRole("button", { name: /^Users/ }).click();
  await expect(page.locator("#dashboardAddModal")).toBeHidden();
  await saveAndWaitForReload(page);

  const expected = [
    { widget: "inventoryTotal", width: "half" },
    { widget: "maintenanceOutstanding", width: "quarter" },
    { widget: "storageUsage", width: "quarter" },
    { widget: "projectCalendar", width: "full" },
    { widget: "userCount", width: "quarter" },
  ];
  await expect.poll(() => domWidgets(page)).toEqual(expected);
  await page.reload();
  expect(await domWidgets(page)).toEqual(expected);
  // Putting it back on the dashboard un-hides it
  expect(dbQuery<{ users_widgets: string }>("SELECT users_widgets FROM users WHERE users_userid = ?", [a.users.full.id])[0].users_widgets).toBe("");
});

test("widgets can be dragged into a new place", async ({ page, tenants: { a, password } }) => {
  await openDashboard(page, a.users.full.email, password);
  await page.getByRole("button", { name: "Edit dashboard" }).click();
  // The calendars draw after the page loads and move the widgets: measure once they have
  await expect(page.locator(".fc-daygrid-body").first()).toBeVisible();
  await page.waitForLoadState("networkidle");
  const handle = page.getByRole("button", { name: "Drag to move Users" });
  const target = page.locator('.dashboardWidget[data-widget="inventoryTotal"]');
  const from = (await handle.boundingBox())!;
  const to = (await target.boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  for (let step = 1; step <= 20; step++) {
    await page.mouse.move(from.x + ((to.x + 10 - from.x) * step) / 20, from.y + ((to.y + 10 - from.y) * step) / 20);
    await page.waitForTimeout(20);
  }
  await page.waitForTimeout(200); // Let Sortable settle on the drop position
  await page.mouse.up();
  await expect.poll(async () => (await domWidgets(page))[0].widget).toBe("userCount");
  await saveAndWaitForReload(page);
  await expect.poll(async () => (await domWidgets(page))[0]?.widget).toBe("userCount");
});

test("one person's layout doesn't change anyone else's", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  expect(succeeded(await asA.api("/api/account/widgetLayout.php", { layout: layout("projectCalendar", "inventoryTotal") }))).toBe(true);
  expect(await shown(asA)).toEqual(["projectCalendar", "inventoryTotal"]);
  expect(await shown(asLimitedA)).toEqual(LIMITED_BUILT_IN);
  expect(dbQuery("SELECT * FROM dashboardLayouts WHERE instances_id = ?", [b.instanceId])).toHaveLength(0);
  expect(dbQuery("SELECT users_userid FROM dashboardLayouts WHERE instances_id = ? AND dashboardLayouts_deleted = 0", [a.instanceId])).toEqual([{ users_userid: a.users.full.id }]);
});

test("a layout is per business for someone in two", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const shared = await newSession(request, sharedUser.email, password);
  const switchTo = (id: number) => shared.api("/api/instances/switch.php", { instances_id: id });
  await switchTo(a.instanceId);
  expect(succeeded(await shared.api("/api/account/widgetLayout.php", { layout: layout("myCalendar") }))).toBe(true);
  expect(await shown(shared)).toEqual(["myCalendar"]);
  await switchTo(b.instanceId);
  expect(await shown(shared)).toEqual(BUILT_IN);
  await request.dispose();
});

test("reset to default goes back to the business's layout", async ({ asA }) => {
  await asA.api("/api/account/widgetLayout.php", { layout: layout("myCalendar") });
  expect(await shown(asA)).toEqual(["myCalendar"]);
  expect(succeeded(await asA.api("/api/account/widgetLayout.php", { reset: 1 }))).toBe(true);
  expect(await shown(asA)).toEqual(BUILT_IN);
});

test("a business default applies to people without a layout of their own, and not to those with one", async ({ asA, asLimitedA }) => {
  await asA.api("/api/account/widgetLayout.php", { layout: layout("myCalendar") });
  const response = await asA.api("/api/instances/dashboardDefault.php", { layout: layout("projectCalendar", "myMaintenance"), instancePositions_id: "" });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  expect(await shown(asLimitedA)).toEqual(["projectCalendar", "myMaintenance"]);
  expect(await shown(asA)).toEqual(["myCalendar"]);

  // Removing it brings back the built-in dashboard
  expect(succeeded(await asA.api("/api/instances/dashboardDefault.php", { remove: 1, instancePositions_id: "" }))).toBe(true);
  expect(await shown(asLimitedA)).toEqual(LIMITED_BUILT_IN);
});

test("a role's default applies to that role only, before the business's", async ({ asA, asLimitedA, tenants: { a } }) => {
  await asA.api("/api/instances/dashboardDefault.php", { layout: layout("myMaintenance"), instancePositions_id: "" });
  await asA.api("/api/instances/dashboardDefault.php", { layout: layout("myCalendar", "projectCalendar"), instancePositions_id: a.positions.limited });
  expect(await shown(asLimitedA)).toEqual(["myCalendar", "projectCalendar"]);
  expect(await shown(asA)).toEqual(["myMaintenance"]); // The full-access role has no default of its own
});

test("only someone who may edit the business's settings can set its default", async ({ asLimitedA, tenants: { a } }) => {
  const response = await asLimitedA.api("/api/instances/dashboardDefault.php", { layout: layout("myCalendar"), instancePositions_id: "" });
  expect(succeeded(response)).toBe(false);
  expect(dbQuery("SELECT * FROM dashboardLayouts WHERE instances_id = ?", [a.instanceId])).toHaveLength(0);
  const page = (await asLimitedA.page("/")).body;
  expect(page).toContain("Edit dashboard");
  expect(page).not.toContain("Save as default for the business");
});

test("widgets hidden with the old widgetToggle.php stay off, whichever layout is shown", async ({ asA, asLimitedA }) => {
  expect(succeeded(await asLimitedA.api("/api/account/widgetToggle.php", { widgetName: "myMaintenance" }))).toBe(true);
  expect(await shown(asLimitedA)).toEqual(LIMITED_BUILT_IN.filter((w) => w !== "myMaintenance"));

  await asA.api("/api/instances/dashboardDefault.php", { layout: layout("myMaintenance", "myCalendar"), instancePositions_id: "" });
  expect(await shown(asLimitedA)).toEqual(["myCalendar"]);

  // Toggling it again shows it again
  expect(succeeded(await asLimitedA.api("/api/account/widgetToggle.php", { widgetName: "myMaintenance" }))).toBe(true);
  expect(await shown(asLimitedA)).toEqual(["myMaintenance", "myCalendar"]);
});

test("the business-wide figures need the business stats permission, whichever layout names them", async ({ asA, asLimitedA }) => {
  await asA.api("/api/instances/dashboardDefault.php", { layout: layout("userCount", "inventoryTotal", "myCalendar"), instancePositions_id: "" });
  expect(await shown(asLimitedA)).toEqual(["myCalendar"]);
  expect(await shown(asA)).toEqual(["userCount", "inventoryTotal", "myCalendar"]);
  expect((await asLimitedA.page("/")).body).not.toContain('data-widget="userCount"'); // Not offered to add either
});

test("a layout naming unknown widgets, or the same one twice, is cleaned up", async ({ asA }) => {
  const sent = JSON.stringify([{ widget: "myCalendar", width: "enormous" }, { widget: "nope" }, { widget: "myCalendar", width: "half" }, "junk"]);
  expect(succeeded(await asA.api("/api/account/widgetLayout.php", { layout: sent }))).toBe(true);
  expect(widgets((await asA.page("/")).body)).toEqual([{ widget: "myCalendar", width: "third" }]);
  expect(succeeded(await asA.api("/api/account/widgetLayout.php", { layout: "not json" }))).toBe(false);
});

test("an empty dashboard says how to add widgets", async ({ asA }) => {
  await asA.api("/api/account/widgetLayout.php", { layout: "[]" });
  const html = (await asA.page("/")).body;
  expect(widgets(html)).toEqual([]);
  expect(html).toContain("There's nothing on your dashboard.");
});
