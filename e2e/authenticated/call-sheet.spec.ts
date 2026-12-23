import { cacheCdn } from "../cdn";
import { generate, make, printed, store, storeFiles } from "../documents";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Session, succeeded, type Tenant, test } from "../tenants";

/** Call sheets (src/common/libs/Documents/callSheet.php): a project's crew by day, never with money on them */

let restore: () => void;
test.beforeAll(() => { restore = storeFiles(); });
test.afterAll(() => restore());
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

const DATES = { start: "2037-03-02 08:00:00", end: "2037-03-04 18:00:00" };
async function addCrew(session: Session, project: number, users: (string | number)[], fields: Record<string, string>) {
  const added = await session.api("/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_comment: "", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00", crewAssignments_cost: "30.00", ...fields }), users });
  expect(added.json).toMatchObject({ result: true });
}
/** A project with crew over two days, a vacancy, and someone without a time */
async function crewedProject(asA: Session, a: Tenant) {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ? WHERE projects_id = ?", [a.clientId, a.locationId, id]);
  await addCrew(asA, id, ["Late Person"], { crewAssignments_role: "Lighting", crewAssignments_start: "2037-03-02T13:00", crewAssignments_end: "2037-03-02T23:00", crewAssignments_comment: "Bring a harness" });
  await addCrew(asA, id, [a.users.limited.id], { crewAssignments_role: "Rigger", crewAssignments_start: "2037-03-02T07:30", crewAssignments_end: "2037-03-03T18:00" });
  await addCrew(asA, id, ["Night Person"], { crewAssignments_role: "Security", crewAssignments_start: "2037-03-03T20:00", crewAssignments_end: "2037-03-04T06:00" });
  await addCrew(asA, id, ["Untimed Person"], { crewAssignments_role: "Driver" });
  await addCrew(asA, id, ["Nobody"], { crewAssignments_role: "Stagehand", crewAssignments_start: "2037-03-02T09:00", crewAssignments_end: "2037-03-02T17:00" });
  dbQuery("UPDATE crewAssignments SET crewAssignments_personName = NULL WHERE projects_id = ? AND crewAssignments_role = 'Stagehand'", [id]);
  // Muted, which is about what the client pays: they still work
  dbQuery("UPDATE crewAssignments SET crewAssignments_muted = 1 WHERE projects_id = ? AND crewAssignments_role = 'Driver'", [id]);
  // The number they gave when they applied for a role on the project
  dbQuery("INSERT INTO projectsVacantRoles (projects_id, projectsVacantRoles_name, projectsVacantRoles_description) VALUES (?, 'Rigger', '')", [id]);
  dbQuery("INSERT INTO projectsVacantRolesApplications (projectsVacantRoles_id, users_userid, projectsVacantRolesApplications_phone, projectsVacantRolesApplications_status) SELECT MAX(projectsVacantRoles_id), ?, '555 0100', 1 FROM projectsVacantRoles", [a.users.limited.id]);
  return id;
}

test("a call sheet lists the crew by day in the order they start, in every layout and without prices", async ({ asA, tenants: { a } }) => {
  const id = await crewedProject(asA, a);
  expect(succeeded(await asA.api("/api/projects/changeCallSheetNotes.php", { projects_id: id, projects_callSheetNotes: "Park behind the hall" }))).toBe(true);
  for (const layout of ["current", "ruled", "accent", "soft"]) {
    expect(succeeded(await asA.api("/api/instances/editInstanceDocuments.php", { layout, timeFormat: "H:i", dateFormat: "Y-m-d", callSheetFooter: "Call {manager} if you are late" }))).toBe(true);
    const { rows, text } = await printed(asA, id, "callSheet", "&preview=1&vacancies=on&phones=on");
    const from = rows.indexOf("Monday, 2037-03-02");
    expect(rows.slice(from), layout).toEqual(expect.arrayContaining(["Monday, 2037-03-02"]));
    expect(rows.slice(from, from + 10).map((line) => line.replace(`Limited ${a.marker} user`, "Limited")), layout).toEqual([
      "Monday, 2037-03-02",
      "07:30 - 2037-03-03 18:00 | Rigger | Limited | 555 0100",
      "09:00 - 17:00 | Stagehand | Open",
      "13:00 - 23:00 | Lighting | Late Person | Bring a harness",
      "Tuesday, 2037-03-03",
      "2037-03-02 07:30 - 18:00 | Rigger | Limited | 555 0100",
      "20:00 - 2037-03-04 06:00 | Security | Night Person",
      "Time to be confirmed",
      "Driver | Untimed Person",
    ].concat(rows.slice(from + 9, from + 10)));
    for (const shown of ["Park behind the hall", `${a.marker} location`, `${a.marker} client`, "Call Full", "2037-03-02 08:00"]) expect(text, shown).toContain(shown);
    expect(text).not.toMatch(/£|45\.00|450|30\.00/);
  }
  const some = (await printed(asA, id, "callSheet", "&preview=1&days[]=2037-03-03")).text;
  expect(some).toContain("Security");
  for (const left of ["Lighting", "Driver", "Stagehand", "555 0100"]) expect(some, left).not.toContain(left);
  expect((await asA.page(`/project/projectInvoice.php?id=${id}&type=callSheet&vacancies=on`)).body, "nothing in the page's source either").not.toMatch(/45\.00|450\.00/);
});

test("call sheets are kept without a number, for those who can see the crew", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await crewedProject(asA, a);
  const { file } = await generate(asA, id, "callSheet");
  await generate(asA, id, "callSheet");
  expect(dbQuery<{ name: string }>("SELECT s3files_name name FROM s3files WHERE s3files_meta_type = 29 AND s3files_meta_subType = ? ORDER BY s3files_id", [id]).map((stored) => stored.name)).toEqual(["v1", "v2"]);
  expect(dbQuery("SELECT documents_id FROM documents WHERE projects_id = ?", [id])).toEqual([]);
  expect((await asLimitedA.page(`/project/projectInvoice.php?id=${id}&type=callSheet`)).body).not.toContain("docDefinition");
  expect((await store(asLimitedA, await make(asA, id, "callSheet"))).result).toBe(false);
  for (const [session, allowed] of [[asA, true], [asLimitedA, false]] as const) expect(succeeded(await session.api("/api/file/index.php", { f: file }))).toBe(allowed);
  expect(succeeded(await asA.api("/api/projects/changeCallSheetNotes.php", { projects_id: id, projects_callSheetNotes: "x".repeat(5001) }))).toBe(false);
});

test("the dialog on the Crew tab keeps its notes", async ({ page, asA, tenants: { a, password } }) => {
  const id = await crewedProject(asA, a);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${id}`);
  await openTab(page, "#crew-view");
  await page.getByRole("button", { name: "Call Sheet", exact: true }).click();
  const modal = page.locator("#callSheetModal");
  await expect(modal.locator('input[name="days[]"]:checked')).toHaveCount(3);
  await modal.locator("#callSheetNotes").fill("Park behind the hall");
  await expect(modal.locator('button[name="upload"]')).toBeDisabled();
  await expect(modal.locator("#callSheetNotesState")).toContainText("Saved");
  const [tab] = await Promise.all([page.waitForEvent("popup"), modal.locator('button[name="upload"]').click()]);
  await tab.waitForEvent("close");
  await page.goto(`/project/?id=${id}`);
  await openTab(page, "#file-view");
  await expect(page.locator("#projectCallSheets li")).toHaveCount(1);
  await expect(page.locator("#callSheetNotes")).toHaveValue("Park behind the hall");
  expect(errors).toEqual([]);
});
