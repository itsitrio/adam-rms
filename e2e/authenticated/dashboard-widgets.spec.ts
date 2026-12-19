import { test, expect, dbQuery, seedTenants, succeeded, type Session, type Tenant } from "../tenants";

/**
 * The dashboard widgets added with the editor (issue 56). Each shows only the viewer's business, and only what their
 * permissions already let them see elsewhere. Business B's records are set up to match too, so a widget that
 * forgot to filter by business would show them.
 */

const NEW_WIDGETS = ["notice", "quickActions", "todayAgenda", "myProjects", "goingOut", "needsAttention", "moneyOwed", "myShifts"];

/** The HTML of one widget on the dashboard, or null if it isn't there */
function widgetHtml(html: string, widget: string) {
  const start = html.indexOf(`dashboardWidget" data-widget="${widget}"`);
  if (start === -1) return null;
  const ends = [html.indexOf('dashboardWidget" data-widget="', start + 10), html.indexOf('id="dashboardEmpty"', start)].filter((i) => i !== -1);
  return html.slice(start, Math.min(...ends));
}
/** Shows just this widget to the session's user, and returns its HTML */
async function show(session: Session, widget: string) {
  const saved = await session.api("/api/account/widgetLayout.php", { layout: JSON.stringify([{ widget, width: "full" }]) });
  expect(succeeded(saved), saved.body.slice(0, 500)).toBe(true);
  const page = await session.page("/");
  expect(page.body, "no PHP errors").not.toMatch(/Fatal error|Warning:|Notice:|Deprecated:|Uncaught/);
  return widgetHtml(page.body, widget);
}

/** The money owed widget's totals, in pence */
function totals(html: string) {
  const amount = (id: string) => {
    const match = html.match(new RegExp(`id="${id}">£([\\d,]+)\\.(\\d\\d)<`));
    expect(match, id).not.toBeNull();
    return Number(match![1].replace(/,/g, "")) * 100 + Number(match![2]);
  };
  return { outstanding: amount("moneyOwedOutstanding"), overdue: amount("moneyOwedOverdue") };
}

const day = (offset: number, time = "12:00:00") => {
  const date = new Date(Date.now() + offset * 86400000);
  return `${date.toISOString().slice(0, 10)} ${time}`;
};
/** Sets the dates of a business's project and sub-project */
function setDates(t: Tenant, dates: { use_start?: string; use_end?: string; deliver_start?: string; deliver_end?: string }) {
  for (const [column, value] of Object.entries(dates)) {
    dbQuery(`UPDATE projects SET projects_dates_${column} = ? WHERE projects_id IN (?, ?)`, [value, t.projectId, t.subProjectId]);
  }
}
/** Puts a business's projects on its "second" status, and gives that status a pipeline stage */
function setStage(t: Tenant, stage: string) {
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_pipelineStage = ? WHERE projectsStatuses_id = ?", [stage, t.projectStatusIds.second]);
  dbQuery("UPDATE projects SET projectsStatuses_id = ? WHERE projects_id IN (?, ?)", [t.projectStatusIds.second, t.projectId, t.subProjectId]);
}

test.beforeEach(({ tenants: { a } }) => {
  seedTenants();
  // Other specs can leave the limited user on a project's crew
  dbQuery("UPDATE crewAssignments SET crewAssignments_deleted = 1 WHERE users_userid = ?", [a.users.limited.id]);
});
test.afterAll(() => {
  seedTenants();
});

test("every new widget can be added and opens without errors", async ({ asA, tenants: { b } }) => {
  for (const widget of NEW_WIDGETS) {
    const html = await show(asA, widget);
    expect(html, widget).not.toBeNull();
    expect(html, `${widget} shows nothing of business B`).not.toContain(b.marker);
  }
});

test("my projects lists current and upcoming projects I manage or crew, from my business only", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  for (const t of [a, b]) setDates(t, { use_start: day(3), use_end: day(4), deliver_start: day(2), deliver_end: day(5) });
  const html = (await show(asA, "myProjects"))!;
  expect(html).toContain(`${a.marker} project`);
  expect(html).toContain("Manager");
  expect(html).not.toContain(b.marker);
  // The limited user neither manages nor crews it. Other specs leave projects the limited user manages, so check
  // that every project listed is one of theirs rather than that the list is empty.
  const limited = (await show(asLimitedA, "myProjects"))!;
  expect(limited).not.toContain(`/project/?id=${a.projectId}"`);
  expect(limited).not.toContain(`/project/?id=${a.subProjectId}"`);
  const listed = [...limited.matchAll(/\/project\/\?id=(\d+)"/g)].map((m) => Number(m[1]));
  for (const id of listed) {
    const [mine] = dbQuery<{ n: number }>(
      "SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND instances_id = ? AND (projects_manager = ? OR projects_id IN (SELECT projects_id FROM crewAssignments WHERE users_userid = ? AND crewAssignments_deleted = 0))",
      [id, a.instanceId, a.users.limited.id, a.users.limited.id]);
    expect(Number(mine.n), `project ${id} is the limited user's own`).toBe(1);
  }
  if (listed.length === 0) expect(limited).toContain("You aren't managing or crewing any current or upcoming projects.");

  // Finished projects drop off
  setDates(a, { use_start: day(-5), use_end: day(-4), deliver_start: day(-6), deliver_end: day(-3) });
  expect(await show(asA, "myProjects")).not.toContain(`${a.marker} project`);
});

test("going out and coming back lists projects by their delivery dates in the next 7 days", async ({ asLimitedA, tenants: { a, b } }) => {
  for (const t of [a, b]) setDates(t, { deliver_start: day(2), deliver_end: day(6) });
  const html = (await show(asLimitedA, "goingOut"))!;
  const [out, back] = html.split("Coming back in the next 7 days");
  expect(out).toContain(`${a.marker} project`);
  expect(back).toContain(`${a.marker} project`);
  expect(html).not.toContain(b.marker);

  setDates(a, { deliver_start: day(9), deliver_end: day(12) });
  expect(await show(asLimitedA, "goingOut")).not.toContain(`${a.marker} project`);
});

test("needs attention counts overdue returns, quotes awaiting a reply and booked kit with open maintenance", async ({ asA, tenants: { a, b } }) => {
  // A quote that's been sent
  for (const t of [a, b]) setStage(t, "OPPORTUNITY");
  // Kit still out on a project that has ended (the seeded projects end in 2030, so move them back)
  for (const t of [a, b]) {
    setDates(t, { use_start: "2024-01-02 09:00:00", use_end: "2024-01-04 18:00:00", deliver_start: "2024-01-01 09:00:00", deliver_end: "2024-01-05 18:00:00" });
    dbQuery("UPDATE assetsMovements SET assetsMovements_to = 'PROJECT', projects_id = ?, assetsMovements_customLocation = NULL WHERE assetsMovements_id = ?", [t.projectId, t.movementId]);
  }
  let html = (await show(asA, "needsAttention"))!;
  const section = (key: string) => html.slice(html.indexOf(`data-section="${key}"`)).split('data-section="')[1];
  expect(section("OVERDUE")).toContain(`${a.marker} project`);
  expect(section("OVERDUE")).toMatch(/badge-warning[^>]*>1</);
  expect(section("QUOTES")).toContain(`${a.marker} project`);
  expect(section("QUOTES")).toContain(`${a.marker} sub-project`);
  // The job doesn't flag or block its asset. Other tests' projects may be listed here, so count from what's there now
  const maintenanceCount = () => Number(section("MAINTENANCE").match(/class="badge[^"]*"[^>]*>(\d+)</)![1]);
  const maintenanceBefore = maintenanceCount();
  expect(section("MAINTENANCE")).not.toContain(`${a.marker} project`);
  expect(html).not.toContain(b.marker);

  // An open job that flags the asset, booked on a project that hasn't finished
  for (const t of [a, b]) {
    dbQuery("UPDATE maintenanceJobs SET maintenanceJobs_flagAssets = 1, maintenanceJobsStatuses_id = NULL WHERE maintenanceJobs_id = ?", [t.maintenanceJobId]);
    setDates(t, { use_start: day(3), use_end: day(4), deliver_start: day(2), deliver_end: day(5) });
  }
  html = (await show(asA, "needsAttention"))!;
  const ownRow = section("MAINTENANCE").split("<li>").find((row) => row.includes(`${a.marker} project`));
  expect(ownRow).toMatch(/\b1 asset\b/);
  expect(section("MAINTENANCE")).toMatch(/badge-warning/);
  expect(maintenanceCount()).toBeGreaterThan(maintenanceBefore);
  expect(html).not.toContain(b.marker);
});

test("money owed totals what's outstanding and overdue, as the Receivables page does", async ({ asA, tenants: { a, b } }) => {
  // Other specs leave won, unpaid projects in business A, so measure what A's own records add to the totals
  const before = totals((await show(asA, "moneyOwed"))!);
  // Large amounts, so A's project is among the largest overdue whatever else is owed
  for (const t of [a, b]) {
    setStage(t, "WON");
    setDates(t, { use_start: "2024-01-02 09:00:00", use_end: "2024-01-04 18:00:00", deliver_start: "2024-01-01 09:00:00", deliver_end: "2024-01-05 18:00:00" });
    dbQuery("UPDATE projectsFinanceCache SET projectsFinanceCache_grandTotal = 500000000 WHERE projects_id = ?", [t.projectId]);
    dbQuery("UPDATE projectsFinanceCache SET projectsFinanceCache_grandTotal = 250000000 WHERE projects_id = ?", [t.subProjectId]);
  }
  // The sub-project isn't due until 2030
  dbQuery("UPDATE projects SET projects_paymentDueDate = '2030-01-01' WHERE projects_id = ?", [a.subProjectId]);
  const html = (await show(asA, "moneyOwed"))!;
  const after = totals(html);
  expect(after.outstanding - before.outstanding).toBe(750000000); // Both of A's projects; none of B's
  expect(after.overdue - before.overdue).toBe(500000000); // Only the project, which is past due
  expect(html).toContain(`${a.marker} project`);
  expect(html).not.toContain(`${a.marker} sub-project`);
  expect(html).not.toContain(b.marker);

  // Written off isn't owed
  dbQuery("UPDATE projects SET projects_collectionStatus = 'WRITTEN_OFF' WHERE projects_id = ?", [a.projectId]);
  const writtenOff = totals((await show(asA, "moneyOwed"))!);
  expect(writtenOff.outstanding - before.outstanding).toBe(250000000);
  expect(writtenOff.overdue - before.overdue).toBe(0);
});

test("a user without the payments ledger permission never gets money owed", async ({ asA, asLimitedA }) => {
  expect((await asLimitedA.page("/")).body).not.toContain('data-widget="moneyOwed"'); // Not in their list of widgets to add
  await asA.api("/api/instances/dashboardDefault.php", { layout: JSON.stringify([{ widget: "moneyOwed", width: "full" }, { widget: "myCalendar", width: "full" }]), instancePositions_id: "" });
  const html = (await asLimitedA.page("/")).body;
  expect(widgetHtml(html, "moneyOwed")).toBeNull();
  expect(widgetHtml(html, "myCalendar")).not.toBeNull();
  // Nor by saving it in their own layout
  await asLimitedA.api("/api/account/widgetLayout.php", { layout: JSON.stringify([{ widget: "moneyOwed", width: "full" }]) });
  expect(widgetHtml((await asLimitedA.page("/")).body, "moneyOwed")).toBeNull();
});

test("my shifts lists my upcoming crew roles, and vacancies only to those who may apply", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  for (const t of [a, b]) setDates(t, { use_start: day(3), use_end: day(4) });
  const html = (await show(asA, "myShifts"))!;
  expect(html).toContain(`${a.marker} crew role`);
  expect(html).toContain(`${a.marker} vacancy`);
  expect(html).not.toContain(b.marker);

  // The limited user has applied already, and can't see vacancies anyway
  const limited = (await show(asLimitedA, "myShifts"))!;
  expect(limited).toContain("You have no upcoming crew roles.");
  expect(limited).not.toContain("Vacancies you could apply for");

  // Once applied for, it isn't offered again
  dbQuery("UPDATE projectsVacantRolesApplications SET users_userid = ? WHERE projectsVacantRolesApplications_id = ?", [a.users.full.id, a.vacancyApplicationId]);
  expect(await show(asA, "myShifts")).not.toContain(`${a.marker} vacancy`);
});

test("today lists what starts, ends, goes out or comes back today, and maintenance due today", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  for (const t of [a, b]) {
    setDates(t, { deliver_start: day(0, "08:00:00"), use_start: day(0, "10:00:00"), use_end: day(2), deliver_end: day(3) });
    dbQuery("UPDATE maintenanceJobs SET maintenanceJobs_timestamp_due = ?, maintenanceJobsStatuses_id = NULL WHERE maintenanceJobs_id = ?", [day(0, "13:00:00"), t.maintenanceJobId]);
  }
  const html = (await show(asLimitedA, "todayAgenda"))!;
  // Times are written as the business's region does: GB, the formats the app always used, has a 12-hour clock
  expect(html).toMatch(/08:00am<\/span>\s*<span class="font-weight-bold">Goes out:<\/span>\s*<a[^>]*>E2E_TENANT_A_SECRET project/);
  expect(html).toMatch(/10:00am<\/span>\s*<span class="font-weight-bold">Starts:<\/span>/);
  expect(html).toContain(`${a.marker} maintenance job`);
  expect(html).not.toContain(b.marker);
  expect(await show(asA, "todayAgenda")).not.toContain(b.marker);
});

test("quick actions only offer what the person may do", async ({ asA, asLimitedA }) => {
  const full = (await show(asA, "quickActions"))!;
  for (const action of ["New project", "New asset", "Scan a barcode", "New client", "New maintenance job", "Crew vacancies"]) expect(full).toContain(action);
  const limited = (await show(asLimitedA, "quickActions"))!;
  expect(limited).toContain("New maintenance job");
  for (const action of ["New project", "New asset", "Scan a barcode", "New client", "Crew vacancies"]) expect(limited).not.toContain(action);
});

test("the pinned notice is set by the business, shown as plain text, and only to its own people", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  expect(await show(asLimitedA, "notice")).toContain("Nothing has been pinned here yet.");
  const notice = `${a.marker} notice <script>alert(1)</script>\nSecond line`;
  expect(succeeded(await asA.api("/api/instances/dashboardNotice.php", { notice }))).toBe(true);
  const html = (await show(asLimitedA, "notice"))!;
  expect(html).toContain(`${a.marker} notice &lt;script&gt;alert(1)&lt;/script&gt;<br />`);
  expect(html).not.toContain("<script>alert(1)");
  expect(html).not.toContain("Change notice"); // Only for those who may set it
  expect(await show(asA, "notice")).toContain("Change notice");
  expect(dbQuery("SELECT instances_dashboardNotice FROM instances WHERE instances_id = ?", [b.instanceId])[0].instances_dashboardNotice).toBeNull();

  expect(succeeded(await asLimitedA.api("/api/instances/dashboardNotice.php", { notice: "Changed by the limited user" }))).toBe(false);
  expect(succeeded(await asA.api("/api/instances/dashboardNotice.php", { notice: "x".repeat(1001) }))).toBe(false);
  expect(succeeded(await asA.api("/api/instances/dashboardNotice.php", { notice: "  " }))).toBe(true);
  expect(dbQuery("SELECT instances_dashboardNotice FROM instances WHERE instances_id = ?", [a.instanceId])[0].instances_dashboardNotice).toBeNull();
});
