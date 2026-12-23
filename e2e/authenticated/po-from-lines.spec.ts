import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { expectFinances, type Finances, newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * Purchase orders made from a project's crew and finance lines (src/common/libs/bCMS/purchaseOrderSources.php): what goes
 * on them, how they and the lines keep up with each other, vendors' quotes, and muted lines.
 */

const DATES = { start: "2036-11-03 09:00:00", end: "2036-11-04 18:00:00" };
const ZERO: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
async function refused(session: Session, endpoint: string, params: Params, message: RegExp) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(succeeded(response), response.body.slice(0, 300)).toBe(false);
  expect(response.json, response.body.slice(0, 600)).not.toBeNull();
  expect(response.json.error.message).toMatch(message);
}
async function project(session: Session, a: Tenant) {
  const id = await newProject(session, a, a.users.full.id, DATES);
  await expectFinances(session, a, id, ZERO); // Starts its running totals
  return id;
}
async function crew(session: Session, projectId: number, person: string, fields: Record<string, string> = {}) {
  const [id] = (await ok(session, "projects/crew/assign", {
    formData: formData({ projects_id: projectId, crewAssignments_role: "Stagehand", crewAssignments_comment: "", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_cost: "20", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "50", ...fields }), users: [person],
  })).crewAssignments;
  return { id: id as number, key: `crew:${id}` };
}
async function payment(session: Session, projectId: number, type: number, fields: Record<string, string> = {}) {
  await ok(session, "projects/newPayment", { formData: formData({ projects_id: projectId, payments_type: type, payments_amount: "50.00", payments_quantity: 2, payments_cost: "30.00", payments_date: "2036-11-03", payments_comment: "Line array", ...fields }) });
  const [{ id }] = dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [projectId]);
  return { id, key: `payment:${id}` };
}
const make = async (session: Session, projectId: number, sources: string[], params: Params = {}) =>
  (await ok(session, "purchaseOrders/createFromLines", { projects_id: projectId, sources: JSON.stringify(sources), ...params })).purchaseOrders as { purchaseOrders_id: number; number: string; payee: string; type: string }[];
type Line = Record<string, any>;
const lines = (id: number) => dbQuery<Line>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL ORDER BY purchaseOrderLines_order", [id]);
/** [description, quantity, time, rate] of each line */
const said = (id: number) => lines(id).map((line) => [line.purchaseOrderLines_description, Number(line.purchaseOrderLines_quantity), line.purchaseOrderLines_timeQuantity === null ? null : Number(line.purchaseOrderLines_timeQuantity), line.purchaseOrderLines_rate]);
const po = (id: number) => dbQuery<Line>("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0];
const status = (session: Session, id: number, to: string) => ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: to });
const costs = async (session: Session, id: number) => Number((await ok(session, "projects/data", { id })).FINANCIALS.costs.amount);
/** What the page sends back for a line */
const sent = (line: Line, changes: Record<string, unknown> = {}) => ({ id: line.purchaseOrderLines_id, quantity: line.purchaseOrderLines_quantity, description: line.purchaseOrderLines_description, ...changes });

test("lines are grouped into a purchase order for each payee and type, at what they cost", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const rules = JSON.stringify({ dailyAfter: "8", dailyMultiplier: "1.5", mealCost: "15" });
  const shift = { crewAssignments_start: "2036-11-03T08:00", crewAssignments_end: "2036-11-03T18:00", crewAssignments_overtimeOverride: rules, crewAssignments_mealPenalties: "1" };
  const sam = await crew(asA, id, "Sam Freelance", shift);
  const samAgain = await crew(asA, id, "Sam Freelance", shift);
  const agency = await crew(asA, id, "Alex Agency", { vendors_id: String(a.vendorId) });
  const user = await crew(asA, id, String(a.users.limited.id), { crewAssignments_quantity: "", crewAssignments_rateUnit: "flat", crewAssignments_cost: "300" });
  const hire = await payment(asA, id, 3, { vendors_id: String(a.vendorId) });
  const typed = await payment(asA, id, 2, { payments_supplier: "Tape Shop", payments_comment: "Gaffer tape" });
  const nobody = await payment(asA, id, 2, { payments_comment: "Batteries" });
  const keys = [sam, samAgain, agency, user, hire, typed].map((source) => source.key);

  await refused(asA, "purchaseOrders/createFromLines", { projects_id: id, sources: JSON.stringify([...keys, nobody.key]) }, /Choose who Batteries is for/);
  const staffLine = dbQuery<{ id: number }>("SELECT payments_id id FROM crewAssignments WHERE crewAssignments_id = ?", [sam.id])[0].id;
  // Sam's Staff line stands for them, so they're only there once
  const made = await make(asA, id, [...keys, `payment:${staffLine}`, nobody.key], { payee: "Corner Store", type: "goods" });
  const vendor = `${a.marker} vendor`;
  expect(made.map((purchaseOrder) => [purchaseOrder.type, purchaseOrder.payee])).toEqual([
    ["Labor", "Sam Freelance"], ["Labor", vendor], ["Labor", expect.any(String)], ["Subrental", vendor], ["Goods", "Tape Shop"], ["Goods", "Corner Store"],
  ]);
  expect(po(made[0].purchaseOrders_id)).toMatchObject({ purchaseOrders_status: "draft", projects_id: id, vendors_id: null, purchaseOrders_payeeUser: null });
  expect(po(made[1].purchaseOrders_id).vendors_id).toBe(a.vendorId);
  expect(po(made[2].purchaseOrders_id).purchaseOrders_payeeUser).toBe(a.users.limited.id);

  const shiftLines = [["Stagehand", 1, 8, 2000], ["Stagehand - Overtime (1.5x)", 1, 2, 3000], ["Stagehand - Meal penalties", 1, null, 1500]];
  expect(said(made[0].purchaseOrders_id)).toEqual([...shiftLines, ...shiftLines]);
  expect(said(made[2].purchaseOrders_id)).toEqual([["Stagehand", 1, null, 30000]]);
  expect(said(made[3].purchaseOrders_id)).toEqual([["Line array", 2, null, 3000]]);
  expect(lines(made[0].purchaseOrders_id)[0]).toMatchObject({ purchaseOrderLines_sourceType: "crew", purchaseOrderLines_sourceId: sam.id, purchaseOrderLines_sourcePart: "regular", purchaseOrderLines_prevailing: 1, purchaseOrderLines_start: "2036-11-03 08:00:00" });
  // The line for nobody is now supplied by who it was given to
  expect(dbQuery("SELECT payments_supplier s FROM payments WHERE payments_id = ?", [nobody.id])).toEqual([{ s: "Corner Store" }]);

  // Two the same are printed as one, without anyone's name or the client's price
  const { body } = await asA.page(`/purchaseOrderPdf.php?id=${made[0].purchaseOrders_id}&preview=1`);
  expect(body.match(/Stagehand - Overtime/g)).toHaveLength(1);
  expect(body).toContain("£470.00"); // (8 x £20 + 2 x £30 + £15) x 2, as the crew cost
  expect(await costs(asA, id)).toBe(47000 + 20000 + 30000 + 6000 * 3);

  // A line is on one purchase order at a time
  await refused(asA, "purchaseOrders/createFromLines", { projects_id: id, sources: JSON.stringify([hire.key]) }, new RegExp(`already on ${made[3].number}`));
  const page = (await asA.page(`/project/?id=${id}`)).body;
  for (const { number } of made) expect(page).toContain(number);
});

test("a draft follows its lines, and an issued one only when it is told to", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  const person = await crew(asA, id, "Sync Person");
  const [{ purchaseOrders_id: order, number }] = await make(asA, id, [person.key]);
  const edit = (fields: Record<string, string>) => ok(asA, "projects/crew/edit", { crewAssignments_id: person.id, ...fields });

  await edit({ crewAssignments_quantity: "12", crewAssignments_cost: "25", crewAssignments_role: "Rigger" });
  expect(said(order)).toEqual([["Rigger", 1, 12, 2500]]);

  // What came from the project can't be changed on the purchase order, but what's added there is kept
  const [line] = lines(order);
  await ok(asA, "purchaseOrders/lines", { purchaseOrders_id: order, lines: JSON.stringify([sent(line, { description: "Changed", rate: "1", timeQuantity: "1", notes: "Bring a harness", subrows: [{ description: "Walkaway meal" }] }), { description: "Parking", rate: "10" }]) });
  expect(said(order)).toEqual([["Rigger", 1, 12, 2500], ["Parking", 1, null, 1000]]);
  await edit({ crewAssignments_quantity: "11" });
  expect(lines(order)[0]).toMatchObject({ purchaseOrderLines_id: line.purchaseOrderLines_id, purchaseOrderLines_notes: "Bring a harness", purchaseOrderLines_timeQuantity: "11.000" });
  expect(dbQuery("SELECT 1 FROM purchaseOrderLines WHERE purchaseOrderLines_parent = ? AND purchaseOrderLines_deleted = 0", [line.purchaseOrderLines_id])).toHaveLength(1);
  await refused(asA, "purchaseOrders/edit", { purchaseOrders_id: order, purchaseOrders_type: "goods" }, /has to be a labor one/);
  await refused(asA, "purchaseOrders/edit", { purchaseOrders_id: order, projects_id: a.projectId }, /can't be moved/);
  await refused(asA, "projects/crew/edit", { crewAssignments_id: person.id, vendors_id: String(a.vendorId) }, new RegExp(`is on ${number}`));
  // Changing who it is for there changes who supplies the line
  await ok(asA, "purchaseOrders/edit", { purchaseOrders_id: order, vendors_id: a.vendorId });
  expect(dbQuery("SELECT vendors_id v FROM crewAssignments WHERE crewAssignments_id = ?", [person.id])).toEqual([{ v: a.vendorId }]);

  await status(asA, order, "issued");
  await edit({ crewAssignments_quantity: "10" });
  expect(said(order)[0]).toEqual(["Rigger", 1, 11, 2500]);
  expect((await asA.page(`/project/?id=${id}`)).body).toContain(`Differs from PO ${number}`);
  expect((await asA.page(`/purchaseOrder.php?id=${order}`)).body).toContain('id="poDiffers"');
  // Which takes permission to issue purchase orders, as any revision does
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[actions, ...permissions].join(","), a.positions.limited]);
  try {
    allow("PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:EDIT", "PURCHASE_ORDERS:CREATE", "PROJECTS:PROJECT_CREW:VIEW");
    expect(succeeded(await asLimitedA.api("/api/purchaseOrders/updateFromLines.php", { purchaseOrders_id: order }))).toBe(false);
    // Nor can they make one without seeing what the lines cost
    await refused(asLimitedA, "purchaseOrders/createFromLines", { projects_id: id, sources: JSON.stringify([person.key]) }, /can't see what this project's lines cost/);
  } finally {
    allow();
  }
  expect(await ok(asA, "purchaseOrders/updateFromLines", { purchaseOrders_id: order })).toMatchObject({ revised: true, revision: 2 });
  expect(said(order)[0]).toEqual(["Rigger", 1, 10, 2500]);
  expect((await asA.page(`/project/?id=${id}`)).body).not.toContain("Differs from PO");
  await refused(asA, "purchaseOrders/updateFromLines", { purchaseOrders_id: order }, /already matches/);

  // Cancelling it frees the line. Then it can't take it back from another
  await status(asA, order, "cancelled");
  const [{ purchaseOrders_id: second }] = await make(asA, id, [person.key]);
  await refused(asA, "purchaseOrders/status", { purchaseOrders_id: order, status: "issued" }, /can't be reopened/);
  await ok(asA, "purchaseOrders/delete", { purchaseOrders_id: second });
  await status(asA, order, "issued");

  // Removing the crew member is flagged on the issued one, and takes their line off a draft
  const other = await crew(asA, id, "Draft Person");
  const [{ purchaseOrders_id: draft }] = await make(asA, id, [other.key]);
  for (const removed of [person, other]) await ok(asA, "projects/crew/unassign", { crewAssignments_id: removed.id });
  expect(said(draft)).toEqual([]);
  expect(said(order)).toHaveLength(2);
  expect((await asA.page(`/purchaseOrder.php?id=${order}`)).body).toContain("(removed from the project)");
  await ok(asA, "purchaseOrders/updateFromLines", { purchaseOrders_id: order });
  expect(said(order)).toEqual([["Parking", 1, null, 1000]]);

  // The same for a finance line, each way its cost can change
  const hire = await payment(asA, id, 3, { payments_supplier: "Hire Co" });
  const [{ purchaseOrders_id: subrental }] = await make(asA, id, [hire.key]);
  await ok(asA, "projects/changePaymentCost", { payments_id: hire.id, payments_cost: "35" });
  expect(said(subrental)).toEqual([["Line array", 2, null, 3500]]);
  const change = { payments_id: hire.id, payments_amount: "60", payments_quantity: "3", payments_comment: "Bigger array", payments_supplier: "Hire Co", payments_cost: "40" };
  await refused(asA, "projects/editPayment", { formData: formData({ ...change, payments_supplier: "Someone Else" }) }, /change who the purchase order is for/);
  await ok(asA, "projects/editPayment", { formData: formData(change) });
  expect(said(subrental)).toEqual([["Bigger array", 3, null, 4000]]);
  await expectFinances(asA, a, id, { ...ZERO, subHire: 18000, grandTotal: 18000 });
  await ok(asA, "projects/deletePayment", { payments_id: hire.id });
  expect(said(subrental)).toEqual([]);
  await expectFinances(asA, a, id, ZERO);
});

test("several vendors can quote for the same lines, and only the one chosen counts", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  const hire = await payment(asA, id, 3, { payments_supplier: "Estimate" });
  const person = await crew(asA, id, "Quoted Person", { crewAssignments_overtimeOverride: JSON.stringify({ dailyAfter: "8", dailyMultiplier: "1.5" }) });
  const finances = { ...ZERO, subHire: 10000, staff: 33000, grandTotal: 43000 }; // £30 an hour for 8 hours and £45 for 2
  await expectFinances(asA, a, id, finances);
  const asked = await make(asA, id, [hire.key, person.key], { quoteFrom: JSON.stringify([`vendor:${a.vendorId}`, "Cheap Hire"]) });
  expect(asked.map(({ type, payee }) => [type, payee])).toEqual([["Subrental", `${a.marker} vendor`], ["Labor", `${a.marker} vendor`], ["Subrental", "Cheap Hire"], ["Labor", "Cheap Hire"]]);
  const [hireA, crewA, hireB] = asked.map((purchaseOrder) => purchaseOrder.purchaseOrders_id);
  expect(po(hireA).purchaseOrders_status).toBe("quoteRequested");
  // They aren't told what was estimated, and the estimate still counts
  expect(said(hireA)).toEqual([["Line array", 2, null, null]]);
  const estimate = 6000 + 8 * 2000 + 2 * 3000;
  expect(await costs(asA, id)).toBe(estimate);

  const quote = (order: number, amount: string) => ok(asA, "purchaseOrders/lines", { purchaseOrders_id: order, lines: JSON.stringify(lines(order).map((line, i) => sent(line, i === 0 ? { quote: amount } : {}))) });
  await refused(asA, "purchaseOrders/chooseQuote", { purchaseOrders_id: hireA }, /Enter what was quoted/);
  expect(succeeded(await asLimitedA.api("/api/purchaseOrders/chooseQuote.php", { purchaseOrders_id: hireA }))).toBe(false);
  await quote(hireA, "28");
  await quote(hireB, "25.50");
  await quote(crewA, "22");
  expect(said(crewA)).toEqual([["Stagehand", 1, 8, 2200], ["Stagehand - Overtime (1.5x)", 1, 2, 3300]]);
  expect(await costs(asA, id)).toBe(estimate);
  await refused(asA, "purchaseOrders/status", { purchaseOrders_id: hireA, status: "issued" }, /hasn't been chosen/);

  await ok(asA, "purchaseOrders/chooseQuote", { purchaseOrders_id: hireA });
  expect(dbQuery("SELECT payments_cost cost, vendors_id vendor, payments_amount price FROM payments WHERE payments_id = ?", [hire.id])).toEqual([{ cost: 2800, vendor: a.vendorId, price: 5000 }]);
  expect(await costs(asA, id)).toBe(estimate - 400);
  await expectFinances(asA, a, id, finances);
  expect((await asA.page(`/purchaseOrder.php?id=${hireB}`)).body).toContain("Alternative quote");

  // Changing your mind, and putting the other away
  expect(await ok(asA, "purchaseOrders/chooseQuote", { purchaseOrders_id: hireB, cancelOthers: "1" })).toEqual({ chosen: 1, cancelled: [asked[0].number] });
  expect(po(hireA).purchaseOrders_status).toBe("cancelled");
  expect(dbQuery("SELECT payments_cost cost, vendors_id vendor, payments_supplier supplier FROM payments WHERE payments_id = ?", [hire.id])).toEqual([{ cost: 2550, vendor: null, supplier: "Cheap Hire" }]);
  await status(asA, hireB, "issued");

  // Once it has been issued another can't be chosen over it
  const [{ purchaseOrders_id: late }] = await make(asA, id, [hire.key], { quoteFrom: JSON.stringify(["Late Hire"]) });
  await quote(late, "1");
  await refused(asA, "purchaseOrders/chooseQuote", { purchaseOrders_id: late }, /has been issued/);
  expect(await costs(asA, id)).toBe(estimate - 900);

  // A crew price that is a markup follows the cost, as when it's edited
  await ok(asA, "purchaseOrders/chooseQuote", { purchaseOrders_id: crewA });
  expect(dbQuery("SELECT crewAssignments_cost cost, vendors_id vendor FROM crewAssignments WHERE crewAssignments_id = ?", [person.id])).toEqual([{ cost: 2200, vendor: a.vendorId }]);
  await expectFinances(asA, a, id, { ...finances, staff: 36300, grandTotal: 46300 });
  expect(await costs(asA, id)).toBe(5100 + 8 * 2200 + 2 * 3300);
});

test("a muted line isn't the client's, and its cost counts once it's on a purchase order", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const hire = await payment(asA, id, 3, { payments_comment: "Muted array", payments_muted: "1" });
  const person = await crew(asA, id, "Muted Person", { crewAssignments_role: "Muted rigger", crewAssignments_muted: "1" });
  await expectFinances(asA, a, id, ZERO);
  const quote = async () => (await asA.page(`/project/projectInvoice.php?id=${id}&type=quote&finance=1&subHires=1&staff=1`)).body.replace(/\\u([0-9A-F]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16)));
  expect(await quote()).not.toMatch(/Muted (array|rigger)/);
  expect((await asA.page(`/project/?id=${id}`)).body).toContain("2 muted lines aren't in what the client is charged");
  expect(await costs(asA, id)).toBe(0);

  const [{ purchaseOrders_id: subrental }] = await make(asA, id, [hire.key], { payee: "Hire Co" });
  expect(await costs(asA, id)).toBe(6000);
  await make(asA, id, [person.key]);
  expect(await costs(asA, id)).toBe(26000);
  await expectFinances(asA, a, id, ZERO);
  // Changing them doesn't charge for them
  await ok(asA, "projects/crew/edit", { crewAssignments_id: person.id, crewAssignments_quantity: "5" });
  await ok(asA, "projects/editPayment", { formData: formData({ payments_id: hire.id, payments_amount: "70", payments_quantity: "1", payments_comment: "Muted array", payments_supplier: "Hire Co" }) });
  await expectFinances(asA, a, id, ZERO);
  await status(asA, subrental, "cancelled");
  expect(await costs(asA, id)).toBe(10000);

  const mute = (muted: number, sources: string[]) => ok(asA, "projects/setMuted", { projects_id: id, sources: JSON.stringify(sources), muted });
  await mute(0, [hire.key, person.key]);
  await mute(0, [hire.key]); // Again changes nothing
  await expectFinances(asA, a, id, { ...ZERO, subHire: 7000, staff: 15000, grandTotal: 22000 });
  const charged = await quote();
  for (const line of ["Muted array", "Muted rigger"]) expect(charged).toContain(line);
  await mute(1, [person.key]);
  await expectFinances(asA, a, id, { ...ZERO, subHire: 7000, grandTotal: 7000 });
  await mute(1, [hire.key]);
  await ok(asA, "projects/deletePayment", { payments_id: hire.id });
  await ok(asA, "projects/crew/unassign", { crewAssignments_id: person.id });
  await expectFinances(asA, a, id, ZERO);

  // The business can have new lines start that way. Payments received never do
  await ok(asA, "instances/editInstanceDocuments", { startMuted: "true" });
  await payment(asA, id, 2);
  await payment(asA, id, 2, { payments_muted: "0" });
  await payment(asA, id, 1, { payments_quantity: "1", payments_amount: "10" });
  await crew(asA, id, "Default Person");
  await expectFinances(asA, a, id, { ...ZERO, sales: 10000, received: 1000, grandTotal: 9000 });
});

test("lines are chosen on the project's page, and their purchase order shows there", async ({ page, asA, tenants: { a } }) => {
  await cacheCdn(page.context());
  const id = await project(asA, a);
  await crew(asA, id, "Picked Person");
  await crew(asA, id, "Left Person");
  await payment(asA, id, 2, { payments_supplier: "Tape Shop", payments_comment: "Gaffer tape" });
  await login(page, a.users.full.username, a.users.full.password);
  await page.goto(`/project/?id=${id}`);
  await openTab(page, "#crew-view");
  await page.locator("#crew-view").getByLabel("Select Stagehand, Picked Person").check();
  await openTab(page, "#payments-view");
  await expect(page.locator("#payments-view .purchaseLineCheck:checked")).toHaveCount(1); // The same person's Staff line
  await page.locator("#payments-view").getByLabel("Select Gaffer tape").check();
  await expect(page.locator("#purchaseBarCount")).toHaveText("2 lines selected");
  await page.locator("#purchaseBar").getByRole("button", { name: "Create purchase order" }).click();
  await expect(page.locator("#purchaseSummary")).toHaveText("This makes 2 purchase orders: Labor for Picked Person; Goods for Tape Shop.");
  await page.locator("#purchaseCreate").click();
  await expect(page.locator("#projectPurchaseOrders tbody tr")).toHaveCount(2);

  await openTab(page, "#payments-view");
  await page.locator("#payments-view").getByLabel("Select Gaffer tape").check();
  await page.locator("#purchaseBar").getByRole("button", { name: "Mute", exact: true }).click();
  await expect(page.locator("#payments-view .purchaseMuted")).toContainText("Muted");
  await page.locator("#payments-view .purchaseMuted .purchaseLinePo a").click();
  await expect(page.locator(".poSource")).toContainText("Gaffer tape");
  await expect(page.locator("#poLines [data-field=rate]")).not.toBeEditable();
});
