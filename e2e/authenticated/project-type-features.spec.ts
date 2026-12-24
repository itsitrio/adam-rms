import { cacheCdn } from "../cdn";
import { printed } from "../documents";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * What a project's type switches off (projectTypes.php and projectTypeData.php): the project page doesn't show it, its
 * documents don't print it, and nothing can add it, though what is already there can still be taken away.
 */

const FEATURES = ["client", "venue", "delivery", "assets", "subrentals", "sales", "crew", "vacancies", "finance", "purchasing", "files", "notes", "subprojects"] as const;
type Feature = (typeof FEATURES)[number];
const DATES = { start: "2037-03-01 09:00:00", end: "2037-03-02 18:00:00" };
const NAME = "Type features";

/** A type of business A's with everything on except `off` */
function newType(a: Tenant, off: readonly Feature[] = [], retired = 0) {
  const name = `${NAME} ${Date.now()}${Math.floor(Math.random() * 1000)}`;
  dbQuery(`INSERT INTO projectsTypes (instances_id, projectsTypes_name, projectsTypes_retired, ${FEATURES.map((feature) => `projectsTypes_config_${feature}`).join(", ")}) VALUES (?, ?, ?, ${FEATURES.map(() => "?").join(", ")})`,
    [a.instanceId, name, retired, ...FEATURES.map((feature) => (off.includes(feature) ? 0 : 1))]);
  return dbQuery<{ id: number }>("SELECT projectsTypes_id id FROM projectsTypes WHERE projectsTypes_name = ?", [name])[0].id;
}
const setType = (project: number, type: number) => dbQuery("UPDATE projects SET projectsTypes_id = ? WHERE projects_id = ?", [type, project]);
const typeOf = (project: number) => dbQuery<{ id: number }>("SELECT projectsTypes_id id FROM projects WHERE projects_id = ?", [project])[0].id;
/** A project of a new type with everything on except `off` */
async function typedProject(asA: Session, a: Tenant, off: readonly Feature[] = []) {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  setType(project, newType(a, off));
  return project;
}
const addLine = (asA: Session, a: Tenant, project: number, type: number, comment: string) =>
  asA.api("/api/projects/newPayment.php", { instances_id: a.instanceId, formData: formData({ projects_id: project, payments_type: type, payments_amount: "10.00", payments_quantity: 1, payments_date: "2037-03-01", payments_comment: comment, payments_supplier: "", payments_reference: "", payments_method: "" }) });
const lineId = (project: number, type: number) => dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ? AND payments_type = ? AND payments_deleted = 0", [project, type])[0].id;
/** A project with something of most features: a client, a venue, shipping, a sales, a subrental and a staff line, crew and a note */
async function fullProject(asA: Session, a: Tenant) {
  const project = await typedProject(asA, a);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ?, projects_trackingReference = 'Waybill 77' WHERE projects_id = ?", [a.clientId, a.locationId, project]);
  for (const [type, comment] of [[2, "Gaffer tape"], [3, "Hired crane"], [4, "Late callout"]] as const) expect((await addLine(asA, a, project, type, comment)).json).toMatchObject({ result: true });
  dbQuery("INSERT INTO crewAssignments (projects_id, crewAssignments_role, crewAssignments_personName) VALUES (?, 'Rigger', 'Robin Example')", [project]);
  dbQuery("INSERT INTO projectsNotes (projects_id, projectsNotes_title, projectsNotes_text, projectsNotes_userid) VALUES (?, 'Parking', 'Round the back', ?)", [project, a.users.full.id]);
  return project;
}

test.afterEach(() => { dbQuery(`UPDATE projectsTypes SET projectsTypes_deleted = 1 WHERE projectsTypes_name LIKE '${NAME} %'`); });

test("nothing of a feature the type lacks can be added", async ({ asA, tenants: { a } }) => {
  const project = await typedProject(asA, a, FEATURES);
  const id = { instances_id: a.instanceId, projects_id: project };
  const refused: [string, Params, string][] = [
    ["projects/changeClient.php", { ...id, clients_id: a.clientId }, "a client"],
    ["projects/changeVenue.php", { ...id, locations_id: a.locationId }, "a venue"],
    ["projects/changeShipping.php", { ...id, projects_trackingReference: "Waybill 1" }, "delivery or shipping"],
    ["projects/changeProjectDeliverDates.php", { ...id, projects_dates_deliver_start: DATES.start, projects_dates_deliver_end: DATES.end }, "delivery or shipping"],
    ["projects/assets/assign.php", { ...id, assets_id: a.spareAssetId }, "rental assets"],
    ["projects/crew/assign.php", { instances_id: a.instanceId, users: [a.users.full.id], formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "" }) }, "crew"],
    ["projects/newNote.php", { ...id, projectsNotes_title: "Parking" }, "notes"],
    ["projects/changeSubProject.php", { ...id, projects_parent_project_id: a.projectId }, "sub-projects"],
    ["projects/changeInvoiceNotes.php", { ...id, projects_invoiceNotes: "Thanks" }, "finances"],
    ["purchaseOrders/new.php", { ...id, purchaseOrders_type: "labor", purchaseOrders_payeeName: NAME, lines: JSON.stringify([{ quantity: "1", description: "Rigging", rate: "100" }]) }, "purchase orders"],
  ];
  for (const [endpoint, params, lacks] of refused) {
    const response = await asA.api(`/api/${endpoint}`, params);
    expect(response.json, endpoint).toMatchObject({ result: false, error: { code: "TYPE-ERROR", message: expect.stringContaining(`don't have ${lacks}`) } });
  }
  for (const type of [1, 2, 3, 4]) expect((await addLine(asA, a, project, type, "Refused")).json.error.code, `payments_type ${type}`).toBe("TYPE-ERROR");
  expect(lineId(project, 2)).toBeNull();
});

test("a feature that needs another one is off without it", async ({ asA, tenants: { a } }) => {
  const project = await typedProject(asA, a, ["finance"]);
  expect((await addLine(asA, a, project, 2, "Sold")).json.error.code).toBe("TYPE-ERROR");
  // A type with only sales off still takes the other lines
  setType(project, newType(a, ["sales"]));
  expect((await addLine(asA, a, project, 2, "Sold")).json.error.code).toBe("TYPE-ERROR");
  expect((await addLine(asA, a, project, 3, "Hired")).json).toMatchObject({ result: true });
});

test("what a project has from before its type changed can be taken away but not edited", async ({ asA, tenants: { a } }) => {
  const project = await fullProject(asA, a);
  setType(project, newType(a, FEATURES));
  const id = { instances_id: a.instanceId, projects_id: project };
  const sale = lineId(project, 2);
  expect((await asA.api("/api/projects/changePaymentCost.php", { instances_id: a.instanceId, payments_id: sale, payments_cost: "5.00" })).json.error.code).toBe("TYPE-ERROR");
  expect((await asA.api("/api/projects/deletePayment.php", { instances_id: a.instanceId, payments_id: sale })).json).toMatchObject({ result: true });
  const [{ crew }] = dbQuery<{ crew: number }>("SELECT crewAssignments_id crew FROM crewAssignments WHERE projects_id = ?", [project]);
  expect((await asA.api("/api/projects/crew/unassign.php", { instances_id: a.instanceId, crewAssignments_id: crew })).json).toMatchObject({ result: true });
  expect((await asA.api("/api/projects/changeVenue.php", { ...id, locations_id: "" })).json).toMatchObject({ result: true });
  expect((await asA.api("/api/projects/changeShipping.php", { ...id, projects_trackingReference: "" })).json).toMatchObject({ result: true });
  dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [a.projectId, project]);
  expect((await asA.api("/api/projects/changeSubProject.php", { ...id, projects_parent_project_id: -1 })).json).toMatchObject({ result: true });
});

test("documents leave out what the type lacks, whatever is asked for", async ({ asA, tenants: { a } }) => {
  const project = await fullProject(asA, a);
  const [{ venue }] = dbQuery<{ venue: string }>("SELECT locations_name venue FROM locations WHERE locations_id = ?", [a.locationId]);
  const [{ client }] = dbQuery<{ client: string }>("SELECT clients_name client FROM clients WHERE clients_id = ?", [a.clientId]);
  const options = "&assets=on&venue=on&finance=on&prices=on&sales=on&subHires=on&staff=on&clientAddress=on&notes=on";
  const everything = (await printed(asA, project, "quote", options)).text;
  for (const text of ["Gaffer tape", "Hired crane", "Late callout", client, venue]) expect(everything).toContain(text);

  setType(project, newType(a, ["sales", "client", "venue", "delivery"]));
  const less = (await printed(asA, project, "quote", options)).text;
  for (const text of ["Hired crane", "Late callout"]) expect(less).toContain(text);
  for (const text of ["Gaffer tape", client, venue, "Waybill 77"]) expect(less).not.toContain(text);

  // Documents the type can't have aren't made at all
  const made = async (type: string) => (await asA.page(`/project/projectInvoice.php?id=${project}&type=${type}${options}`)).body;
  expect(await made("deliveryNote")).toContain("have delivery or shipping");
  setType(project, newType(a, ["finance", "crew"]));
  for (const type of ["quote", "invoice"]) expect(await made(type)).toContain("have finances");
  expect(await made("callSheet")).toContain("have crew");
  expect(await made("deliveryNote")).toContain("docDefinition");
});

test("the project page shows only what the type includes", async ({ page, asA, tenants: { a } }) => {
  await cacheCdn(page);
  await login(page, a.users.full.email);
  // Talent only: nothing to rent, sell, buy in or deliver
  const project = await fullProject(asA, a);
  for (const type of [2, 3]) dbQuery("UPDATE payments SET payments_deleted = 1 WHERE projects_id = ? AND payments_type = ?", [project, type]);
  setType(project, newType(a, ["assets", "subrentals", "sales", "delivery", "purchasing", "subprojects", "vacancies"]));
  const quiet = newType(a, ["assets", "subrentals", "sales", "delivery", "purchasing", "subprojects", "vacancies", "notes", "venue"]);
  await page.goto(`/project/?id=${project}`);
  await expect(page.locator("#projectClientCard .card-title")).toHaveText("Client");
  await expect(page.locator("#editProjectClient")).toHaveCount(1);
  for (const gone of ["#editProjectShipTo", "#editProjectCarrier", "#editProjectTracking", "#projectAssetDatesContainer", "#projectPurchaseOrders", "#projectBudget", "#newSubProject", "#assignParentProject",
    '.newPayment[data-type="2"]', '.newPayment[data-type="3"]', '[data-delivery-note="true"]', '#pdfGenerate [name="sales"]', '#pdfGenerate [name="subHires"]', '#pdfGenerate [name="assets"]']) await expect(page.locator(gone), gone).toHaveCount(0);
  for (const kept of ['a[href="#crew-view"]', 'a[href="#payments-view"]', '.dropdown-item.newPayment[data-type="4"]', '#pdfGenerate [name="staff"]', '#pdfGenerate [name="prices"]', '#pdfGenerate [name="venue"]', "#projectCallSheets"]) await expect(page.locator(kept), kept).toHaveCount(1);
  await expect(page.locator("#crew-view")).not.toContainText("Crew Role Vacancies");

  // Changing the type says what will be hidden, and changes it only after a yes
  await page.evaluate(() => (window as any).$("#editProjectType").click());
  await page.locator(".bootbox select").selectOption(String(quiet));
  await page.locator(".bootbox .bootbox-accept").click();
  const confirm = page.locator(".bootbox-confirm");
  await expect(confirm).toContainText("This project has a venue and 1 note, which this type doesn't show. They are kept but hidden. Change type?");
  expect(typeOf(project)).not.toBe(quiet);
  await Promise.all([page.waitForEvent("load"), confirm.locator(".bootbox-accept").click()]);
  expect(typeOf(project)).toBe(quiet);
  await expect(page.locator("#projectVenueCard")).toHaveCount(0);
  await expect(page.locator("#newProjectNote")).toHaveCount(0);
});

test("a type is refused while it would lose money or bookings, and has to be confirmed if it only hides things", async ({ asA, tenants: { a } }) => {
  const project = await fullProject(asA, a);
  const change = (type: number, extra: Params = {}) => asA.api("/api/projects/changeProjectType.php", { instances_id: a.instanceId, projects_id: project, projectsTypes_id: type, ...extra });
  const before = typeOf(project);

  const noSales = await change(newType(a, ["sales", "crew", "notes"]), { confirmed: 1 });
  expect(noSales.json.error).toMatchObject({ code: "TYPE-ERROR", message: "This project has 1 sales line and 1 crew assignment, which this type doesn't include. Remove them first, or choose another type." });
  expect((await change(newType(a, [], 1))).json.error).toMatchObject({ code: "TYPE-ERROR", message: expect.stringContaining("retired") });
  expect(typeOf(project)).toBe(before);

  const noNotes = newType(a, ["notes"]);
  expect((await change(noNotes)).json.error).toMatchObject({ code: "TYPE-CONFIRM", message: expect.stringContaining("1 note") });
  expect(typeOf(project)).toBe(before);
  expect((await change(noNotes, { confirmed: 1 })).json).toMatchObject({ result: true });
  expect(typeOf(project)).toBe(noNotes);
  // Nothing to lose, so nothing to confirm. The hidden note is still there
  expect(succeeded(await change(newType(a, ["files"])))).toBe(true);
  expect(dbQuery("SELECT 1 FROM projectsNotes WHERE projects_id = ? AND projectsNotes_deleted = 0", [project])).toHaveLength(1);
});

test("vacancies of a type without them aren't listed", async ({ asA, tenants: { a } }) => {
  const project = await typedProject(asA, a);
  dbQuery(`INSERT INTO projectsVacantRoles (projects_id, projectsVacantRoles_name, projectsVacantRoles_deleted, projectsVacantRoles_open, projectsVacantRoles_showPublic, projectsVacantRoles_added, projectsVacantRoles_slots, projectsVacantRoles_slotsFilled,
    projectsVacantRoles_firstComeFirstServed, projectsVacantRoles_fileUploads, projectsVacantRoles_collectPhone, projectsVacantRoles_privateToPM) VALUES (?, 'Vacancy of a typed project', 0, 1, 0, '2024-01-01 00:00:00', 5, 0, 0, 0, 0, 0)`, [project]);
  expect((await asA.page("/project/crew/vacancies.php")).body).toContain("Vacancy of a typed project");
  setType(project, newType(a, ["vacancies"]));
  expect((await asA.page("/project/crew/vacancies.php")).body).not.toContain("Vacancy of a typed project");
});
