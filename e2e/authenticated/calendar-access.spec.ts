import { expect } from "@playwright/test";
import { dbQuery, mentions, seedTenants, test } from "../tenants";

/**
 * The business calendar shows every project in the business, and the address of its calendar feed, which shows them
 * to anyone who has it without logging in. So it needs permission to view projects, as the project pages do.
 */
const NOT_FOUND = "Oops! Page not found.";

test.describe("without permission to view projects", () => {
  test.beforeEach(({ tenants: { a } }) => {
    // The limited role, less PROJECTS:VIEW
    dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, 'PROJECTS:VIEW', 'ASSETS:ASSET_TYPES:VIEW') WHERE instancePositions_id = ?", [a.positions.limited]);
  });
  test.afterEach(() => {
    seedTenants();
  });

  test("the calendar and a location's calendar are refused, and the feed address isn't shown", async ({ asA, asLimitedA, tenants: { a } }) => {
    for (const url of ["/instances/calendar.php", `/instances/calendar.php?location=${a.locationId}`]) {
      const page = await asLimitedA.page(url);
      expect(mentions(page, NOT_FOUND), url).toBe(true);
      expect(mentions(page, "calendar-export.php"), url).toBe(false);
      expect(mentions(await asA.page(url), NOT_FOUND), `control: the full-access user can open ${url}`).toBe(false);
    }
  });

  test("the menu, the dashboard and the locations page don't offer the calendar", async ({ asA, asLimitedA }) => {
    const dashboard = await asLimitedA.page("/");
    expect(mentions(dashboard, "/instances/calendar.php")).toBe(false);
    expect(mentions(dashboard, 'data-widget="projectCalendar"')).toBe(false);
    expect(mentions(await asLimitedA.page("/location/"), "/instances/calendar.php?location=")).toBe(false);

    expect(mentions(await asA.page("/"), "/instances/calendar.php"), "control: the full-access user has the menu link").toBe(true);
    expect(mentions(await asA.page("/location/"), "/instances/calendar.php?location="), "control: the full-access user has location calendars").toBe(true);
  });
});

test("with permission to view projects, the calendar opens with its feed address", async ({ asLimitedA }) => {
  const page = await asLimitedA.page("/instances/calendar.php");
  expect(mentions(page, NOT_FOUND)).toBe(false);
  expect(mentions(page, "calendar-export.php")).toBe(true);
});
