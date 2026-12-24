import { cacheCdn } from "../cdn";
import { printed } from "../documents";
import { login } from "../fixtures";
import { expectFinances, type Finances, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * Lines typed onto a purchase order added to its project (src/common/libs/bCMS/purchaseOrderToProject.php): what they are
 * there, and that the purchase order then keeps up with them as one made from them does (po-from-lines.spec.ts).
 */

const DATES = { start: "2036-11-10 09:00:00", end: "2036-11-11 18:00:00" };
const ZERO: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };
type Row = Record<string, any>;

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
async function project(session: Session, a: Tenant) {
  const id = await newProject(session, a, a.users.full.id, DATES);
  await expectFinances(session, a, id, ZERO); // Starts its running totals
  return id;
}
async function heading(session: Session, projectId: number, name: string) {
  await ok(session, "projects/quote/newSection", { projects_id: projectId, projectsQuoteSections_name: name });
  return dbQuery<{ id: number }>("SELECT MAX(projectsQuoteSections_id) id FROM projectsQuoteSections WHERE projects_id = ?", [projectId])[0].id;
}
/** A purchase order with these lines typed onto it, and their IDs */
async function order(session: Session, projectId: number | "", lines: Row[], fields: Params = {}) {
  const { purchaseOrders_id: id } = await ok(session, "purchaseOrders/new", { purchaseOrders_type: "goods", purchaseOrders_payeeName: "Corner Store", projects_id: projectId, lines: JSON.stringify(lines), ...fields });
  return { id: id as number, lines: poLines(id).map((line) => line.purchaseOrderLines_id as number) };
}
const poLines = (id: number) => dbQuery<Row>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL ORDER BY purchaseOrderLines_order", [id]);
const payment = (id: number) => dbQuery<Row>("SELECT * FROM payments WHERE payments_id = ?", [id])[0];
const status = (session: Session, id: number, to: string) => ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: to });
const differs = async (session: Session, id: number) => (await session.page(`/purchaseOrder.php?id=${id}`)).body.includes('id="poDiffers"');
const add = async (session: Session, id: number, type: string, lines: Row[], params: Params = {}) =>
  (await ok(session, "purchaseOrders/addToProject", { purchaseOrders_id: id, type, lines: JSON.stringify(lines), ...params })).payments as Record<number, number>;
const edit = (session: Session, id: number, fields: Record<string, string>) => {
  const now = payment(id);
  return ok(session, "projects/editPayment", { formData: formData({ payments_id: id, payments_amount: String(now.payments_amount / 100), payments_quantity: String(now.payments_quantity), payments_comment: now.payments_comment, ...fields }) });
};

test("lines go on the project as a subrental, a sale or labor, and the purchase order follows them", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const video = await heading(asA, id, "Video");
  const typed = await order(asA, id, [
    { description: "LED wall panel", quantity: "4", rate: "80", notes: "With flight cases" }, { description: "Gaffer tape", quantity: "3", rate: "7.33" }, { description: "Delivery", rate: "40" }, { description: "Stagehand", quantity: "2", timeQuantity: "8", unit: "hour", rate: "33.33" },
  ], { purchaseOrders_type: "labor", vendors_id: a.vendorId, purchaseOrders_payeeName: "" });
  const [wall, tape, delivery, hands] = typed.lines;
  const before = poLines(typed.id);

  // 35% over £80.00, and 12.5% over £7.33
  const subrental = (await add(asA, typed.id, "subrental", [{ id: wall, markup: "35" }], { projectsQuoteSections_id: video }))[wall];
  expect(payment(subrental)).toMatchObject({ projects_id: id, payments_type: 3, payments_comment: "LED wall panel", payments_quantity: 4, payments_cost: 8000, payments_amount: 10800, vendors_id: a.vendorId, payments_supplier: null, payments_muted: 0 });
  const sales = await add(asA, typed.id, "sale", [{ id: tape, markup: "12.5" }, { id: delivery }]);
  expect(payment(sales[tape])).toMatchObject({ payments_type: 2, payments_amount: 825, payments_cost: 733, payments_quantity: 3 });
  expect(payment(sales[delivery])).toMatchObject({ payments_type: 2, payments_amount: 0, payments_cost: 4000 });
  // One stagehand costs eight hours at £33.33
  const labor = (await add(asA, typed.id, "labor", [{ id: hands, price: "£400" }]))[hands];
  expect(payment(labor)).toMatchObject({ payments_type: 4, payments_amount: 40000, payments_cost: 26664, payments_quantity: 2 });
  await expectFinances(asA, a, id, { ...ZERO, subHire: 43200, sales: 2475, staff: 80000, grandTotal: 125675 });
  expect(Number((await ok(asA, "projects/data", { id })).FINANCIALS.costs.amount)).toBe(32000 + 2199 + 4000 + 53328);

  // The purchase order says what it did, linked as one made from the lines is
  const link = (paymentId: number) => ({ purchaseOrderLines_sourceType: "payment", purchaseOrderLines_sourceId: paymentId, purchaseOrderLines_sourcePart: "line", purchaseOrderLines_prevailing: 1, purchaseOrderLines_quotedRate: null });
  expect(poLines(typed.id)).toEqual([[subrental, 0], [sales[tape], 1], [sales[delivery], 2], [labor, 3]].map(([paymentId, i]) => ({ ...before[i], ...link(paymentId) })));
  const page = (await asA.page(`/purchaseOrder.php?id=${typed.id}`)).body;
  expect(page).toContain(`"payment:${subrental}":"LED wall panel"`);
  expect(page).not.toContain("poToProjectModal"); // Nothing is left to add
  expect(dbQuery("SELECT projectsQuoteSections_id s FROM projectsQuotePlacements WHERE projects_id = ?", [id])).toEqual([{ s: video }]);
  const quote = (await printed(asA, id, "quote", "&assets=1&prices=1&finance=1&staff=1&sales=1&subHires=1")).rows.join("\n");
  expect(quote).toMatch(/Video[\s\S]*LED wall panel[\s\S]*£432\.00[\s\S]*Video Total/);
  expect(quote).toMatch(/Delivery.*£0\.00/); // Without a price

  // A draft follows the project. The time stays, at the rate that comes to the cost, or as near as a penny gets
  await edit(asA, subrental, { payments_quantity: "5", payments_cost: "90", payments_comment: "LED wall tile" });
  expect(poLines(typed.id)[0]).toMatchObject({ purchaseOrderLines_quantity: "5.000", purchaseOrderLines_rate: 9000, purchaseOrderLines_description: "LED wall tile", purchaseOrderLines_notes: "With flight cases" });
  await edit(asA, labor, { payments_cost: "280" });
  expect(poLines(typed.id)[3]).toMatchObject({ purchaseOrderLines_timeQuantity: "8.000", purchaseOrderLines_rate: 3500 });
  await edit(asA, labor, { payments_cost: "280.05" });
  expect(poLines(typed.id)[3]).toMatchObject({ purchaseOrderLines_timeQuantity: "8.000", purchaseOrderLines_rate: 3501 });
  // On the purchase order, the time can't be changed, and nor can a type that has no place for it
  await ok(asA, "purchaseOrders/lines", { purchaseOrders_id: typed.id, lines: JSON.stringify(poLines(typed.id).map((line) => ({ id: line.purchaseOrderLines_id, description: "Changed", timeQuantity: "2", rate: "1", notes: "Changed" }))) });
  expect(poLines(typed.id)[3]).toMatchObject({ purchaseOrderLines_description: "Stagehand", purchaseOrderLines_quantity: "2.000", purchaseOrderLines_timeQuantity: "8.000", purchaseOrderLines_rate: 3501, purchaseOrderLines_notes: "Changed" });
  const retyped = await asA.api("/api/purchaseOrders/edit.php", { purchaseOrders_id: typed.id, purchaseOrders_type: "service" });
  expect(retyped.json.error.message).toMatch(/has to be a labor one/);

  // Once it's issued it says that it differs, until it's brought up to date
  await status(asA, typed.id, "issued");
  expect(await differs(asA, typed.id)).toBe(false);
  await edit(asA, labor, { payments_cost: "300" });
  expect(poLines(typed.id)[3].purchaseOrderLines_rate).toBe(3501);
  expect(await differs(asA, typed.id)).toBe(true);
  await ok(asA, "purchaseOrders/updateFromLines", { purchaseOrders_id: typed.id });
  expect(poLines(typed.id)[3]).toMatchObject({ purchaseOrderLines_timeQuantity: "8.000", purchaseOrderLines_rate: 3750 });
  expect(await differs(asA, typed.id)).toBe(false);

  // A line is on one purchase order at a time, and cancelling frees it
  const again = { projects_id: id, sources: JSON.stringify([`payment:${labor}`]), type: "service" };
  expect((await asA.api("/api/purchaseOrders/createFromLines.php", again)).json.error.message).toMatch(/already on/);
  await status(asA, typed.id, "cancelled");
  const [{ purchaseOrders_id: other }] = (await ok(asA, "purchaseOrders/createFromLines", again)).purchaseOrders;
  expect(poLines(other)).toMatchObject([{ purchaseOrderLines_quantity: "2.000", purchaseOrderLines_rate: 30000 }]);
  // Reopened, what it has for that line is a quote of what it was, for the eight hours
  expect((await asA.api("/api/purchaseOrders/status.php", { purchaseOrders_id: typed.id, status: "issued" })).json.error.message).toMatch(/can't be reopened/);
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_statusBefore = 'draft' WHERE purchaseOrders_id = ?", [typed.id]);
  await status(asA, typed.id, "draft");
  expect(poLines(typed.id)[3]).toMatchObject({ purchaseOrderLines_prevailing: 0, purchaseOrderLines_quotedRate: 30000, purchaseOrderLines_timeQuantity: "8.000", purchaseOrderLines_rate: 3750 });
  expect(poLines(typed.id)[0].purchaseOrderLines_prevailing).toBe(1);
});

test("lines are added to the project of an issued purchase order without a revision, muted if new lines start that way", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const { id: po, lines: [mic, fuse] } = await order(asA, id, [{ description: "Radio mic\nwith a spare pack", quantity: "2", rate: "15", unit: "each" }, { description: "Fuse" }]);
  await status(asA, po, "issued");
  const documents = () => dbQuery("SELECT documents_id, documents_total FROM documents WHERE purchaseOrders_id = ?", [po]);
  const before = documents();
  await ok(asA, "instances/editInstanceDocuments", { startMuted: "true" });
  const made = await add(asA, po, "subrental", [{ id: mic, price: "20" }, { id: fuse, price: "1" }]);
  // For a name, it's who supplies the line. It has no vendor
  expect(payment(made[mic])).toMatchObject({ payments_muted: 1, payments_supplier: "Corner Store", vendors_id: null, payments_cost: 1500 });
  expect(payment(made[fuse])).toMatchObject({ payments_cost: null, payments_amount: 100 });
  await expectFinances(asA, a, id, ZERO);
  expect(documents()).toEqual(before);
  expect(await differs(asA, po)).toBe(false);
  await ok(asA, "projects/setMuted", { projects_id: id, sources: JSON.stringify([`payment:${made[mic]}`]), muted: 0 });
  await expectFinances(asA, a, id, { ...ZERO, subHire: 4000, grandTotal: 4000 });
  await ok(asA, "projects/deletePayment", { payments_id: made[mic] });
  expect(await differs(asA, po)).toBe(true);
});

test("what can't be added is refused, and then none of the lines are", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  const elsewhere = await heading(asA, await project(asA, a), "Elsewhere");
  const mine = await heading(asA, id, "Mine");
  const { id: po, lines: [good, part, nameless, free] } = await order(asA, id, [{ description: "Cable", quantity: "2", rate: "5" }, { description: "Half", quantity: "2.5", rate: "5" }, { rate: "5" }, { description: "Free", subrows: [{ description: "A note" }] }]);
  const [{ id: subrow }] = dbQuery<{ id: number }>("SELECT purchaseOrderLines_id id FROM purchaseOrderLines WHERE purchaseOrderLines_parent = ?", [free]);
  const nothing = () => {
    expect(dbQuery("SELECT 1 FROM payments WHERE projects_id = ?", [id])).toHaveLength(0);
    expect(dbQuery("SELECT 1 FROM projectsQuotePlacements WHERE projects_id = ?", [id])).toHaveLength(0);
    expect(poLines(po).filter((line) => line.purchaseOrderLines_sourceType !== null)).toHaveLength(0);
  };
  const refused = async (lines: unknown, message: RegExp, params: Params = {}, session = asA) => {
    const response = await session.api("/api/purchaseOrders/addToProject.php", { purchaseOrders_id: po, type: "sale", lines: JSON.stringify(lines), ...params });
    expect(response.json?.error?.message, response.body.slice(0, 300)).toMatch(message);
    nothing();
  };
  await refused([{ id: good }, { id: part }], /Half can't be added.*whole quantities/);
  await refused([{ id: good }, { id: nameless }], /Line 3 can't be added.*description/);
  await refused([{ id: good, markup: "10" }, { id: free, markup: "10" }], /Free has no cost/);
  await refused([{ id: good }, { id: subrow }], /has been removed/);
  await refused([{ id: good }, { id: a.purchaseOrderLineId }], /has been removed/); // On another purchase order
  await refused([{ id: good }, { id: b.purchaseOrderLineId }], /has been removed/);
  await refused([{ id: good }, { id: good }], /aren't valid/);
  await refused([{ id: good, price: "5", markup: "10" }], /not both/);
  await refused([{ id: good, price: "a lot" }], /must be an amount/);
  await refused([{ id: good, markup: "-5" }], /must be a percentage/);
  await refused([], /at least one/);
  await refused([{ id: good }], /what to add/, { type: "costOnly" });
  for (const section of [elsewhere, b.quoteSectionId]) await refused([{ id: good }], /isn't on the project's quote/, { projectsQuoteSections_id: section });

  // Every permission it needs, one at a time
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const needed = ["PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:EDIT", "PROJECTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:CREATE", "FINANCE:PAYMENTS_LEDGER:VIEW", "PURCHASE_ORDERS:ISSUE", "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES"];
  const allow = (without: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [needed.filter((permission) => permission !== without).join(","), a.positions.limited]);
  const page = async () => (await asLimitedA.page(`/purchaseOrder.php?id=${po}`)).body;
  const request = { purchaseOrders_id: po, type: "sale", lines: JSON.stringify([{ id: good }]) };
  try {
    allow("PURCHASE_ORDERS:ISSUE");
    expect(await page()).toContain("poToProjectModal");
    await status(asA, po, "issued");
    for (const without of needed.slice(1, 7)) {
      allow(without);
      expect(succeeded(await asLimitedA.api("/api/purchaseOrders/addToProject.php", request)), without).toBe(false);
      expect(await page(), without).not.toContain("poToProjectModal");
      nothing();
    }
    allow(needed[7]);
    await refused([{ id: good }], /can't put lines under the headings/, { projectsQuoteSections_id: mine }, asLimitedA);
    const shown = await page();
    expect(shown).toContain("poToProjectModal");
    expect(shown).not.toContain("poToProjectHeading\">");
    expect(succeeded(await asLimitedA.api("/api/purchaseOrders/addToProject.php", request)), "control").toBe(true);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
  const twice = await asA.api("/api/purchaseOrders/addToProject.php", request);
  expect(twice.json.error.message).toMatch(/Cable is already on the project/);

  // Without a project, or once it's closed
  await status(asA, po, "closed");
  const closed = await asA.api("/api/purchaseOrders/addToProject.php", { ...request, lines: JSON.stringify([{ id: free }]) });
  expect(closed.json.error.message).toMatch(/is closed/);
  const homeless = await order(asA, "", [{ description: "Cable" }]);
  const none = await asA.api("/api/purchaseOrders/addToProject.php", { purchaseOrders_id: homeless.id, type: "sale", lines: JSON.stringify([{ id: homeless.lines[0] }]) });
  expect(none.json.error.message).toMatch(/Choose a project/);
  const { body } = await asA.page(`/purchaseOrder.php?id=${homeless.id}`);
  expect(body).toContain('id="poToProjectHint"');
  expect(body).not.toContain("poToProjectModal");
});

test("lines are added from the purchase order's page", async ({ page, asA, tenants: { a } }) => {
  await cacheCdn(page.context());
  const id = await project(asA, a);
  await heading(asA, id, "Video");
  const { id: po } = await order(asA, id, [{ description: "LED wall panel", quantity: "4", rate: "80" }, { description: "Half", quantity: "2.5", rate: "5" }, { description: "Case", quantity: "2", rate: "10" }], { purchaseOrders_type: "subrental" });
  await login(page, a.users.full.username, a.users.full.password);
  await page.goto(`/purchaseOrder.php?id=${po}`);
  await page.locator(".poLine").first().getByRole("button", { name: "Add to project as…" }).click();
  const dialog = page.locator("#poToProjectModal");
  await expect(dialog.getByLabel("Add as")).toHaveValue("subrental");
  await expect(dialog.getByLabel("Markup", { exact: true })).toHaveValue("");
  const wall = dialog.locator("tbody tr").first();
  await expect(wall).toContainText("No price");
  await dialog.getByLabel("Markup", { exact: true }).fill("35");
  await expect(wall).toContainText("£108.00");
  await expect(wall).toContainText("£432.00");
  await expect(dialog.getByLabel("Half", { exact: true })).toBeDisabled();
  await dialog.getByLabel("Case", { exact: true }).check();
  await dialog.getByLabel("Client price").selectOption("amount");
  await dialog.getByLabel("Price each of LED wall panel, £").fill("110.50");
  await expect(wall).toContainText("£442.00");
  await dialog.getByLabel("Quote heading").selectOption({ label: "Video" });
  await dialog.getByRole("button", { name: "Add to project" }).click();
  await expect(page.locator(".poSource")).toHaveText([/From the project: LED wall panel/, /From the project: Case/]);
  await expect(page.locator(".poToProject")).toHaveCount(1);
  expect(dbQuery("SELECT payments_amount p FROM payments WHERE projects_id = ? ORDER BY payments_id", [id])).toEqual([{ p: 11050 }, { p: 0 }]);
});
