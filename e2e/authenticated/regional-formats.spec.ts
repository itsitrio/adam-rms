import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, formData, succeeded, type Session, type Tenant, test } from "../tenants";

/**
 * Regional formats (src/common/libs/Regions/regions.php). A business picks a region, which decides how dates and
 * times are written, which day weeks start on and how numbers are grouped; each person can pick their own region for
 * their own screens. Documents always use the business's region. A business starts in GB, the formats the app
 * always used.
 */

const START = "2030-01-05 15:30:00";
const END = "2030-01-07 10:00:00";

function setRegion(session: Session, t: Tenant, region: string) {
  return session.api("/api/instances/editInstance.php", { instances_id: t.instanceId, formData: formData({ instances_config_region: region }) });
}
function setOwnRegion(session: Session, region: string) {
  return session.api("/api/account/region.php", { region });
}
/** Other specs expect a business, and its people, in GB */
function reset(t: Tenant) {
  dbQuery("UPDATE instances SET instances_config_region = 'GB', instances_config_documents = NULL WHERE instances_id = ?", [t.instanceId]);
  dbQuery("UPDATE users SET users_region = NULL WHERE users_userid IN (?, ?)", [t.users.full.id, t.users.limited.id]);
}

/** The PDF is built in the browser from a script, where Twig's JS escaping writes spaces and the like as \u0020 */
function jsEscaped(text: string) {
  return text.replace(/[^A-Za-z0-9,._]/g, (c) => `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`);
}

test("the business's region writes a project's dates, a person's own region changes only their screens, and documents keep the business's", async ({ asA, asLimitedA, tenants: { a } }) => {
  reset(a);
  try {
    const id = await newProject(asA, a, a.users.full.id, { start: START, end: END });
    expect(succeeded(await asA.api("/api/projects/changeProjectDates.php", { instances_id: a.instanceId, projects_id: id, projects_dates_use_start: START, projects_dates_use_end: END }))).toBe(true);
    // The limited user can't change the dates, so sees them written out rather than in the date picker
    const project = async (session: Session) => (await session.page(`/project/?id=${id}`)).body;

    let shown = await project(asLimitedA);
    expect(shown).toContain("05 Jan 2030 03:30pm - 07 Jan 2030 10:00am");
    expect(shown).toContain('"weekStart":1');

    expect(succeeded(await setRegion(asA, a, "US"))).toBe(true);
    shown = await project(asLimitedA);
    expect(shown).toContain("Jan 5, 2030 3:30 PM - Jan 7, 2030 10:00 AM");
    // The date pickers and calendars are told the region's formats and that weeks start on Sunday
    expect(shown).toContain('"datetime":"MMM D, YYYY h:mm A"');
    expect(shown).toContain('"weekStart":0');

    // A person's own region, for their screens only
    expect(succeeded(await setOwnRegion(asLimitedA, "DE"))).toBe(true);
    expect(await project(asLimitedA)).toContain("05.01.2030 15:30 - 07.01.2030 10:00");
    shown = await project(asA);
    expect(shown).toContain("Jan 5, 2030 &ndash; Jan 7, 2030");
    expect(shown).not.toContain("05.01.2030");

    // A document is the business's, whoever looks at it
    expect(succeeded(await setOwnRegion(asA, "DE"))).toBe(true);
    expect(await project(asA)).toContain("05.01.2030 &ndash; 07.01.2030");
    const quote = (await asA.page(`/project/projectInvoice.php?id=${id}&type=quote`)).body;
    expect(quote).toContain(jsEscaped("Jan 5, 2030 3:30 PM"));
    expect(quote).not.toContain(jsEscaped("05.01.2030"));

    // Back to the business's region, and nonsense refused
    expect(succeeded(await setOwnRegion(asLimitedA, ""))).toBe(true);
    expect(await project(asLimitedA)).toContain("Jan 5, 2030 3:30 PM - Jan 7, 2030 10:00 AM");
    expect(succeeded(await setOwnRegion(asLimitedA, "XX"))).toBe(false);
    expect(succeeded(await setRegion(asA, a, "XX"))).toBe(false);
    expect(dbQuery<{ region: string }>("SELECT instances_config_region region FROM instances WHERE instances_id = ?", [a.instanceId])[0].region).toBe("US");
    expect(dbQuery<{ region: string | null }>("SELECT users_region region FROM users WHERE users_userid = ?", [a.users.limited.id])[0].region).toBeNull();
  } finally {
    reset(a);
  }
});

test("a business's documents follow its region, unless it picked other formats", async ({ asA, tenants: { a } }) => {
  reset(a);
  try {
    const quote = async () => (await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote`)).body;
    // A format picked while in GB that is GB's own moves with the region; another stays
    expect(succeeded(await asA.api("/api/instances/editInstanceDocuments.php", { dateFormat: "j M Y", timeFormat: "H:i" }))).toBe(true);
    expect(succeeded(await setRegion(asA, a, "US"))).toBe(true);
    const settings = JSON.parse(dbQuery<{ documents: string }>("SELECT instances_config_documents documents FROM instances WHERE instances_id = ?", [a.instanceId])[0].documents);
    expect([settings.dateFormat, settings.timeFormat]).toEqual(["", "H:i"]);
    expect(await quote()).toContain(jsEscaped("Jan 1, 2030 09:00"));
  } finally {
    reset(a);
  }
});

test("the date pickers read and send dates in the region's format", async ({ page, asA, tenants: { a, password } }) => {
  reset(a);
  try {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    // France writes the day first with slashes, which PHP's own date reading would take as month first
    for (const [region, typed] of [
      ["US", "Jan 5, 2030 3:30 PM - Jan 7, 2030 10:00 AM"],
      ["GB", "05 Jan 2030 03:30pm - 07 Jan 2030 10:00am"],
      ["FR", "05/01/2030 15:30 - 07/01/2030 10:00"],
    ]) {
      expect(succeeded(await setRegion(asA, a, region))).toBe(true);
      await page.goto("/project/new.php", { waitUntil: "domcontentloaded" });
      const name = `Regional dates ${region} ${Date.now()}`;
      await page.locator("#projects_name").fill(name);
      const dates = page.locator("#datePickerInput");
      await dates.click();
      await dates.fill(typed);
      await dates.press("End"); // The picker reads what's typed as keys go up
      await page.locator(".daterangepicker .applyBtn:visible").click();
      await expect(dates, region).toHaveValue(typed);
      await page.locator("#saveButton").click();
      await page.waitForURL(/\/project\/\?id=\d+/, { waitUntil: "domcontentloaded" });
      const stored = dbQuery<{ start: string; end: string }>("SELECT DATE_FORMAT(projects_dates_use_start, '%Y-%m-%d %H:%i:%s') start, DATE_FORMAT(projects_dates_use_end, '%Y-%m-%d %H:%i:%s') end FROM projects WHERE projects_name = ? AND instances_id = ?", [name, a.instanceId]);
      expect(stored, region).toEqual([{ start: START, end: END }]);
      // The project's own date picker starts on them, written the same way
      await expect(page.locator("#datePickerInput"), region).toHaveValue(typed);
    }
  } finally {
    reset(a);
  }
});
