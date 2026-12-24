import fs from "fs";
import os from "os";
import path from "path";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, expectFinances, type Finances, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * Receiving purchase orders (src/common/libs/bCMS/purchaseOrderReceiving.php): receipts and their reversal, the time crew
 * really worked, goods becoming assets, rented gear going back, and their files. The vendors' bills are in vendor-bills.spec.ts.
 */

const DATES = { start: "2036-11-03 09:00:00", end: "2036-11-04 18:00:00" };
const ZERO: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
const day = (days: number) => {
  const date = new Date();
  date.setDate(date.getDate() + days);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
};
const TODAY = day(0);
type Line = Record<string, any>;

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE assets SET assets_deleted = 1 WHERE instances_id = ? AND purchaseOrderReceiptLines_id IS NOT NULL", [a.instanceId]);
  dbQuery("UPDATE crewAssignments SET crewAssignments_deleted = 1 WHERE crewAssignments_personName LIKE 'Receiving %'");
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
const lines = (id: number) => dbQuery<Line>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL ORDER BY purchaseOrderLines_order", [id]);
const po = (id: number) => dbQuery<Line>("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0];
const statusOf = (id: number) => po(id).purchaseOrders_status;
const page = async (session: Session, id: number) => (await session.page(`/purchaseOrder.php?id=${id}`)).body;
/** An issued purchase order with these lines */
async function issued(session: Session, type: string, list: Params[], fields: Params = {}) {
  const { purchaseOrders_id: id } = await ok(session, "purchaseOrders/new", { purchaseOrders_type: type, purchaseOrders_payeeName: "Receiving Vendor", ...fields });
  await ok(session, "purchaseOrders/lines", { purchaseOrders_id: id, lines: JSON.stringify(list) });
  await ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: "issued" });
  return id as number;
}
const receipt = (id: number, list: Params[], more: Params = {}): Params => ({ purchaseOrders_id: id, date: TODAY, lines: JSON.stringify(list), ...more });
const receive = (session: Session, id: number, list: Params[], more: Params = {}) => ok(session, "purchaseOrders/receive", receipt(id, list, more));
const reverse = (session: Session, id: number) => ok(session, "purchaseOrders/reverseReceipt", { purchaseOrderReceipts_id: id, reason: "Entered twice" });

async function project(session: Session, a: Tenant) {
  const id = await newProject(session, a, a.users.full.id, DATES);
  await expectFinances(session, a, id, ZERO);
  return id;
}
/** 10 hours at a cost of £20 and a price of £30, with whatever's in `fields` */
async function crew(session: Session, projectId: number, person: string, fields: Record<string, string> = {}) {
  const [id] = (await ok(session, "projects/crew/assign", {
    formData: formData({ projects_id: projectId, crewAssignments_role: "Stagehand", crewAssignments_comment: "", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_cost: "20", crewAssignments_price: "30", ...fields }), users: [person],
  })).crewAssignments;
  return { id: id as number, key: `crew:${id}` };
}
const entry = (id: number) => dbQuery<Line>("SELECT * FROM crewAssignments WHERE crewAssignments_id = ?", [id])[0];
async function crewOrder(session: Session, projectId: number, sources: string[]) {
  const { purchaseOrders } = await ok(session, "purchaseOrders/createFromLines", { projects_id: projectId, sources: JSON.stringify(sources) });
  const id = purchaseOrders[0].purchaseOrders_id as number;
  await ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: "issued" });
  return id;
}
const worked = (source: string, time: string, update = "") => ({ crew: JSON.stringify([{ source, time, update }]) });
const costs = async (session: Session, id: number) => Number((await ok(session, "projects/data", { id })).FINANCIALS.costs.amount);
/** [part or null, time] of what a receipt has for each line and part */
const parts = (id: number) => dbQuery<Line>("SELECT purchaseOrderReceiptLines_part part, purchaseOrderReceiptLines_timeQuantity time FROM purchaseOrderReceiptLines WHERE purchaseOrderReceipts_id = ? ORDER BY purchaseOrderReceiptLines_id", [id]).map((line) => [line.part, Number(line.time)]);

test("some of a purchase order can be received, then the rest, and either can be reversed", async ({ asA, tenants: { a } }) => {
  const draft = (await ok(asA, "purchaseOrders/new", { purchaseOrders_type: "goods", purchaseOrders_payeeName: "Receiving Vendor" })).purchaseOrders_id;
  await refused(asA, "purchaseOrders/receive", receipt(draft, []), /Issue the purchase order/);
  const id = await issued(asA, "goods", [{ description: "Tape", quantity: "10", rate: "2.50" }, { description: "Cable", quantity: "4", rate: "20" }], { purchaseOrders_vendorNotes: "" });
  const [tape, cable] = lines(id).map((line) => line.purchaseOrderLines_id as number);
  for (const [params, message] of [
    [receipt(id, []), /Enter how much/], [receipt(id, [{ line: a.subrentalLineId, quantity: "1" }]), /has been removed/], [receipt(id, [{ line: tape, quantity: "x" }]), /isn't a number/],
    [receipt(id, [{ line: tape, quantity: "-1" }]), /isn't a number/], [receipt(id, [{ line: tape, quantity: "1" }], { date: day(3) }), /can't be in the future/], [receipt(id, [{ line: tape, quantity: "1" }], { date: "" }), /Enter the date/],
  ] as [Params, RegExp][]) await refused(asA, "purchaseOrders/receive", params, message);

  const first = await receive(asA, id, [{ line: tape, quantity: "4" }], { note: "One box short" });
  expect(first).toMatchObject({ status: "partReceived", warnings: [] });
  const listed = async (query: string) => (await asA.page(`/purchaseOrders.php?q=Receiving+Vendor&${query}`)).body.includes(`/purchaseOrder.php?id=${id}"`);
  expect(await listed("show=toReceive")).toBe(true);
  expect((await asA.page("/purchaseOrders.php?show=toReceive")).body).toContain("£95.00"); // 6 x £2.50 + 4 x £20

  // More than was ordered can come, and is pointed out
  const second = await receive(asA, id, [{ line: tape, quantity: "7" }, { line: cable, quantity: "4" }]);
  expect(second).toMatchObject({ status: "received", warnings: ["Tape: 1 more than ordered"] });
  expect(lines(id).map((line) => Number(line.purchaseOrderLines_receivedQuantity))).toEqual([11, 4]);
  expect(await listed("show=toReceive")).toBe(false);
  let body = await page(asA, id);
  expect(body).toContain("One box short");
  expect(body).toContain("1 more than ordered");
  // A line that more came of can still be saved as it is, but not cut below what came
  const sent = (changes: Params) => ({ purchaseOrders_id: id, lines: JSON.stringify(lines(id).map((line, i) => ({ id: line.purchaseOrderLines_id, description: line.purchaseOrderLines_description, quantity: line.purchaseOrderLines_quantity, rate: String(line.purchaseOrderLines_rate / 100), ...(i === 0 ? changes : {}) }))) });
  await ok(asA, "purchaseOrders/lines", sent({ description: "Gaffer tape" }));
  await refused(asA, "purchaseOrders/lines", sent({ quantity: "9" }), /can't be less than what has been received/);

  await refused(asA, "purchaseOrders/reverseReceipt", { purchaseOrderReceipts_id: second.purchaseOrderReceipts_id, reason: " " }, /Say why/);
  await reverse(asA, second.purchaseOrderReceipts_id);
  expect(statusOf(id)).toBe("partReceived");
  expect(lines(id).map((line) => Number(line.purchaseOrderLines_receivedQuantity))).toEqual([4, 0]);
  await refused(asA, "purchaseOrders/reverseReceipt", { purchaseOrderReceipts_id: second.purchaseOrderReceipts_id, reason: "Again" }, /already been reversed/);
  body = await page(asA, id);
  expect(body).toContain("Entered twice");
  await reverse(asA, first.purchaseOrderReceipts_id);
  expect(statusOf(id)).toBe("confirmed");
});

test("the time crew really worked changes what they cost, and the client's price only if it should", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const rules = JSON.stringify({ dailyAfter: "10", dailyMultiplier: "1.5" });
  const estimate = await crew(asA, id, "Receiving Estimate", { crewAssignments_estimate: "1", crewAssignments_overtimeOverride: rules });
  const quoted = await crew(asA, id, "Receiving Quoted", { crewAssignments_overtimeOverride: rules });
  const alone = await crew(asA, id, "Receiving Alone");
  const [estimateOrder, quotedOrder, aloneOrder] = [await crewOrder(asA, id, [estimate.key]), await crewOrder(asA, id, [quoted.key]), await crewOrder(asA, id, [alone.key])];
  await expectFinances(asA, a, id, { ...ZERO, staff: 90000, grandTotal: 90000 });
  expect(await costs(asA, id)).toBe(60000);

  // The form offers what fits each: actuals for an estimate, and otherwise nothing until it's ticked
  expect(await page(asA, estimateOrder)).toMatch(/class="custom-control-input poUpdateCrew" id="poUpdateCrew\d+" checked/);
  expect(await page(asA, quotedOrder)).toMatch(/class="custom-control-input poUpdateCrew" id="poUpdateCrew\d+">/);
  await refused(asA, "purchaseOrders/receive", receipt(quotedOrder, [{ line: lines(quotedOrder)[0].purchaseOrderLines_id, quantity: "1" }]), /how long .* really took/);

  // The client pays for 12 hours: 10 at £30 and 2 at £45
  const priced = await receive(asA, estimateOrder, [], worked(estimate.key, "12", "price"));
  expect(priced.status).toBe("received");
  expect(entry(estimate.id)).toMatchObject({ crewAssignments_quantity: "12.00", crewAssignments_actualQuantity: null });
  expect(parts(priced.purchaseOrderReceipts_id)).toEqual([[null, 10], ["overtime", 2]]);
  await expectFinances(asA, a, id, { ...ZERO, staff: 99000, grandTotal: 99000 });
  expect(await costs(asA, id)).toBe(60000 + 6000);

  // The client pays for the 10 hours that were quoted, though they cost £260
  const cost = await receive(asA, quotedOrder, [], worked(quoted.key, "12", "cost"));
  expect(entry(quoted.id)).toMatchObject({ crewAssignments_quantity: "10.00", crewAssignments_actualQuantity: "12.00" });
  await expectFinances(asA, a, id, { ...ZERO, staff: 99000, grandTotal: 99000 });
  expect(await costs(asA, id)).toBe(60000 + 12000);

  // And this only says what the vendor's bill should be
  await receive(asA, aloneOrder, [], worked(alone.key, "9"));
  expect(entry(alone.id)).toMatchObject({ crewAssignments_quantity: "10.00", crewAssignments_actualQuantity: null });
  expect(await costs(asA, id)).toBe(60000 + 12000);
  expect(await page(asA, aloneOrder)).toContain("£180.00");

  // None of them differs from its purchase order because of it. The ordered and actual costs are both there
  for (const order of [estimateOrder, quotedOrder, aloneOrder]) expect(await page(asA, order)).not.toContain('id="poDiffers"');
  const body = await page(asA, quotedOrder);
  expect(body).toContain("Stagehand - Overtime (1.5x)");
  expect(body).toContain("£260.00");
  const tab = (await asA.page(`/project/?id=${id}`)).body;
  expect(tab).toMatch(/10 hours quoted\s*\/\s*12 hours actual/);
  expect(tab).not.toContain("Differs from PO");
  await refused(asA, "purchaseOrders/receive", receipt(quotedOrder, [], worked(quoted.key, "1")), /already been received/);

  // A later change does make it differ, and what the client gets never says what was really worked
  await ok(asA, "projects/crew/edit", { crewAssignments_id: alone.id, crewAssignments_cost: "25" });
  expect(await page(asA, aloneOrder)).toContain('id="poDiffers"');
  // (The crew list has 10 hours for them too, as the crew entry does)
  for (const type of ["invoice", "quote"]) {
    const document = (await asA.page(`/project/projectInvoice.php?id=${id}&type=${type}&finance=1&prices=1&staff=1&groupCrew=on`)).body.replace(/\\u([0-9A-F]{4})/gi, (_, code) => String.fromCharCode(parseInt(code, 16)));
    expect(document).toContain("10 hours");
    expect(document).not.toContain("£260.00");
    expect(document.match(/12 hours/g), "only the estimate, which the client pays actuals for").toHaveLength(1);
    expect(document).not.toMatch(/crewAssignments_actual/);
  }

  // Bringing the purchase order up to date orders the overtime that came without being ordered, so nothing is left to receive
  await ok(asA, "projects/crew/edit", { crewAssignments_id: estimate.id, crewAssignments_cost: "25" });
  await ok(asA, "purchaseOrders/updateFromLines", { purchaseOrders_id: estimateOrder });
  expect(lines(estimateOrder).map((line) => [Number(line.purchaseOrderLines_timeQuantity), line.purchaseOrderLines_rate, Number(line.purchaseOrderLines_receivedQuantity)])).toEqual([[10, 2500, 1], [2, 3750, 1]]);
  expect(statusOf(estimateOrder)).toBe("received");
  const updated = await page(asA, estimateOrder);
  expect(updated).not.toContain("Not ordered");
  expect(updated).not.toContain('id="poDiffers"');

  // Reversing puts the times back
  for (const { purchaseOrderReceipts_id: receiptId } of [priced, cost]) expect((await reverse(asA, receiptId)).warnings).toEqual([]);
  expect(entry(estimate.id).crewAssignments_quantity).toBe("10.00");
  expect(entry(quoted.id).crewAssignments_actualQuantity).toBeNull();
  await expectFinances(asA, a, id, { ...ZERO, staff: 90000, grandTotal: 90000 });
});

test("weekly overtime follows the hours really worked, on the project and on the receipts", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const rules = JSON.stringify({ weeklyAfter: "15", weeklyMultiplier: "2" });
  const shift = (date: string) => crew(asA, id, "Receiving Weekly", { crewAssignments_quantity: "8", crewAssignments_start: `${date}T08:00`, crewAssignments_overtimeOverride: rules });
  const monday = await shift("2036-11-03"), tuesday = await shift("2036-11-04");
  const order = await crewOrder(asA, id, [monday.key, tuesday.key]);
  expect(lines(order).map((line) => [line.purchaseOrderLines_sourcePart, Number(line.purchaseOrderLines_timeQuantity)])).toEqual([["regular", 8], ["regular", 7], ["weeklyovertime", 1]]);
  expect(await costs(asA, id)).toBe(16 * 2000 + 2000);

  const second = await receive(asA, order, [], worked(tuesday.key, "8", "cost"));
  expect(second.status).toBe("partReceived");
  expect(parts(second.purchaseOrderReceipts_id)).toEqual([[null, 7], [null, 1]]);
  // Monday ran to 10 hours, so 3 of Tuesday's are weekly overtime now, though they were received first
  await receive(asA, order, [], worked(monday.key, "10", "cost"));
  expect(parts(second.purchaseOrderReceipts_id)).toEqual([[null, 5], [null, 3]]);
  expect(await costs(asA, id)).toBe(18 * 2000 + 3 * 2000);
  await expectFinances(asA, a, id, { ...ZERO, staff: 16 * 3000, grandTotal: 16 * 3000 });
  const body = await page(asA, order);
  expect(body).not.toContain('id="poDiffers"');
  expect(body).toContain("£420.00");
});

test("goods can be added to the assets as they come", async ({ asA, tenants: { a, b } }) => {
  const id = await issued(asA, "goods", [{ description: "Receiving lamp", quantity: "5", rate: "120" }, { description: "Receiving cable", quantity: "20", rate: "8" }]);
  const [lamp, cable] = lines(id).map((line) => line.purchaseOrderLines_id as number);
  const add = (line: number, quantity: string, assets: Params) => [{ line, quantity, assets }];
  await refused(asA, "purchaseOrders/receive", receipt(id, add(lamp, "2", { type: a.assetTypeId, count: 3 })), /more to the assets than you're receiving/);
  for (const assets of [{ count: 2 }, { type: b.assetTypeId, count: 2 }]) await refused(asA, "purchaseOrders/receive", receipt(id, add(lamp, "2", assets)), /Choose what type/);
  await refused(asA, "purchaseOrders/receive", receipt(id, add(lamp, "2", { new: { name: "Lamp", manufacturer: b.manufacturerId }, count: 2 })), /manufacturer/);
  expect(Number(lines(id)[0].purchaseOrderLines_receivedQuantity)).toBe(0);

  const { assets, purchaseOrderReceipts_id: receiptId } = await receive(asA, id, add(lamp, "3", { type: a.assetTypeId, count: 2 }));
  const rows = (ids: number[]) => dbQuery<Line>(`SELECT assets.*, assetTypes_name, assetTypes_value FROM assets JOIN assetTypes USING (assetTypes_id) WHERE assets_id IN (${ids.join(",")})`);
  expect(rows(assets)).toHaveLength(2);
  for (const row of rows(assets)) expect(row).toMatchObject({ instances_id: a.instanceId, assetTypes_id: a.assetTypeId, assets_purchaseCost: 12000, assets_purchaseDate: TODAY });
  // Of a new type, as one asset with a quantity
  const together = await receive(asA, id, add(cable, "20", { new: { name: "Receiving cable type", manufacturer: a.manufacturerId, category: a.categoryId }, count: 20, together: true }));
  expect(rows(together.assets)).toMatchObject([{ assets_unserialized: 1, assets_quantity: 20, assetTypes_name: "Receiving cable type", assetTypes_value: 800 }]);
  expect(dbQuery("SELECT assetsPurchaseBatches_quantity quantity, assetsPurchaseBatches_unitCost cost FROM assetsPurchaseBatches WHERE assets_id = ?", [together.assets[0]])).toMatchObject([{ quantity: 20, cost: 800 }]);

  const asset = (await asA.page(`/asset.php?id=${a.assetTypeId}&asset=${assets[0]}`)).body;
  expect(asset).toContain('id="assetPurchaseOrder"');
  expect(asset).toContain(`/purchaseOrder.php?id=${id}"`);
  expect(await page(asA, id)).toContain(`&asset=${assets[1]}"`);
  // Reversing says which there are, and leaves them
  expect((await reverse(asA, receiptId)).assets.map((row: Line) => row.assets_id)).toEqual(assets);
  expect(rows(assets).map((row) => row.assets_deleted)).toEqual([0, 0]);
});

test("goods added to the assets can be assigned to the purchase order's project", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  const order = (projectId?: number) => issued(asA, "goods", [{ description: "Receiving lamp", quantity: "9", rate: "120" }], projectId ? { projects_id: projectId } : {});
  const goods = await order(id);
  const add = (orderId: number, count: number, assets: Params) => [{ line: lines(orderId)[0].purchaseOrderLines_id, quantity: String(count), assets: { type: a.assetTypeId, count, ...assets } }];
  const assignments = (projectId: number) => dbQuery<Line>("SELECT * FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assetsAssignments_id", [projectId]);
  const added = () => dbQuery<Line>("SELECT COUNT(*) n FROM assets WHERE instances_id = ? AND purchaseOrderReceiptLines_id IS NOT NULL", [a.instanceId])[0].n;
  // Two days at £10.00 for each, worth £100.00 and weighing 1kg
  const finances = (units: number): Finances => ({ ...ZERO, subTotal: units * 2000, total: units * 2000, grandTotal: units * 2000, value: units * 10000, mass: units });

  // Not unless it's asked for
  expect(await receive(asA, goods, add(goods, 1, {}))).toMatchObject({ assigned: [], notAssigned: [], warnings: [] });
  await expectFinances(asA, a, id, ZERO);

  const each = await receive(asA, goods, add(goods, 2, { assign: id }));
  expect(each).toMatchObject({ assigned: each.assets, notAssigned: [], warnings: [] });
  expect(assignments(id).map((row) => row.assets_id)).toEqual(each.assets);
  await expectFinances(asA, a, id, finances(2));
  // The same as assigning one from the project
  expect(succeeded(await assign(asA, a, id, await newAsset(asA, a)))).toBe(true);
  await expectFinances(asA, a, id, finances(3));
  const [received, , manual] = assignments(id).map(({ assetsAssignments_id, assetsAssignments_timestamp, assets_id, ...row }) => row);
  expect(received).toEqual(manual);
  // One asset with a quantity is one assignment of all of it
  const together = await receive(asA, goods, add(goods, 5, { assign: id, together: true }));
  expect(assignments(id)[3]).toMatchObject({ assets_id: together.assets[0], assetsAssignments_quantity: 5 });
  await expectFinances(asA, a, id, finances(8));
  // Reversing the receipt leaves them on the project
  await reverse(asA, each.purchaseOrderReceipts_id);
  await expectFinances(asA, a, id, finances(8));
  expect(await page(asA, goods)).toContain('class="custom-control-input poAssign"');

  // Without dates none can be assigned, but the receipt and the assets are saved
  const { projects_id: undated } = await ok(asA, "projects/new", { projects_name: "Receiving undated", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId });
  const undatedOrder = await order(undated);
  const kept = await receive(asA, undatedOrder, add(undatedOrder, 2, { assign: undated }));
  expect(kept).toMatchObject({ status: "partReceived", assigned: [], notAssigned: kept.assets.map((asset: number) => ({ assets_id: asset, message: expect.stringMatching(/set the dates/) })) });
  expect(kept.assets).toHaveLength(2);
  expect(kept.warnings).toEqual([expect.stringMatching(/not assigned to Receiving undated: .+, .+ \(Please set the dates/)]);
  expect(assignments(undated)).toEqual([]);

  // Refused, with nothing saved
  const before = added();
  const none = await order();
  await refused(asA, "purchaseOrders/receive", receipt(none, add(none, 1, { assign: id })), /isn't for a project/);
  expect(await page(asA, none)).toContain("poToAssets");
  expect(await page(asA, none)).not.toContain('class="custom-control-input poAssign"');
  for (const other of [undated, b.projectId]) await refused(asA, "purchaseOrders/receive", receipt(goods, add(goods, 1, { assign: other })), /project has changed/);
  dbQuery("UPDATE projects SET projects_archived = 1 WHERE projects_id = ?", [undated]);
  await refused(asA, "purchaseOrders/receive", receipt(undatedOrder, add(undatedOrder, 1, { assign: undated })), /is archived/);
  expect(await page(asA, undatedOrder)).not.toContain('class="custom-control-input poAssign"');
  // Another business's project, even if the purchase order were for it
  dbQuery("UPDATE purchaseOrders SET projects_id = ? WHERE purchaseOrders_id = ?", [b.projectId, none]);
  const theirs = assignments(b.projectId);
  await refused(asA, "purchaseOrders/receive", receipt(none, add(none, 1, { assign: b.projectId })), /project wasn't found/);
  expect(assignments(b.projectId)).toEqual(theirs);

  // Someone who can receive and add assets, but not assign them to projects
  const actions = dbQuery<Line>("SELECT instancePositions_actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].instancePositions_actions;
  const allow = (more: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions + more, a.positions.limited]);
  try {
    allow(",PURCHASE_ORDERS:VIEW,PURCHASE_ORDERS:RECEIVE,ASSETS:CREATE");
    await refused(asLimitedA, "purchaseOrders/receive", receipt(goods, add(goods, 1, { assign: id })), /permission to assign assets/);
    const body = await page(asLimitedA, goods);
    expect(body).toContain("poToAssets");
    expect(body).not.toContain('class="custom-control-input poAssign"');
    expect(added()).toBe(before);
    allow(",PURCHASE_ORDERS:VIEW,PURCHASE_ORDERS:RECEIVE,ASSETS:CREATE,PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
    expect((await receive(asLimitedA, goods, add(goods, 1, { assign: id }))).assigned).toHaveLength(1);
  } finally {
    allow("");
  }
});

test("rented gear is out until it's returned to the vendor", async ({ asA, tenants: { a } }) => {
  const id = await issued(asA, "subrental", [{ description: "Moving head", quantity: "6", rate: "50", start: `${day(-9)}T09:00`, end: `${day(-1)}T17:00` }], { vendors_id: a.vendorId });
  const [{ purchaseOrderLines_id: line }] = lines(id);
  const listed = async (show: string) => (await asA.page(`/purchaseOrders.php?vendor=${a.vendorId}&show=${show}`)).body.includes(`/purchaseOrder.php?id=${id}"`);
  const back = (quantity: string) => receipt(id, [{ line, quantity }]);
  await refused(asA, "purchaseOrders/returnToVendor", back("1"), /None of Moving head is out/);
  expect(await listed("overdue")).toBe(false);
  const came = await receive(asA, id, [{ line, quantity: "6" }]);
  for (const show of ["toReturn", "overdue"]) expect(await listed(show)).toBe(true);
  expect((await asA.page(`/purchaseOrders.php?vendor=${a.vendorId}`)).body).toContain("Overdue back");
  expect((await asA.page(`/vendor.php?id=${a.vendorId}`)).body).toMatch(/1 with rented gear to return/);

  await ok(asA, "purchaseOrders/returnToVendor", back("4"));
  await refused(asA, "purchaseOrders/returnToVendor", back("3"), /Only 2 of Moving head are out/);
  await refused(asA, "purchaseOrders/reverseReceipt", { purchaseOrderReceipts_id: came.purchaseOrderReceipts_id, reason: "No" }, /Reverse the return first/);
  const last = await ok(asA, "purchaseOrders/returnToVendor", back("2"));
  expect(await listed("toReturn")).toBe(false);
  expect(statusOf(id)).toBe("received");
  await reverse(asA, last.purchaseOrderReceipts_id);
  expect(await listed("overdue")).toBe(true);
  // One that isn't due back yet isn't overdue, and only a subrental is returned
  expect((await asA.page("/purchaseOrders.php?show=overdue")).body).not.toContain(`/purchaseOrder.php?id=${a.subrentalOrderId}"`);
  const goods = await issued(asA, "goods", [{ description: "Tape", quantity: "1", rate: "1" }]);
  await refused(asA, "purchaseOrders/returnToVendor", receipt(goods, [{ line: lines(goods)[0].purchaseOrderLines_id, quantity: "1" }]), /Only a subrental/);
});

test("packing slips and vendors' bills are kept private", async ({ asA, asLimitedA, tenants: { a } }) => {
  const folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-po-receiving-"));
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled'), ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
  try {
    const id = await issued(asA, "goods", [{ description: "Tape", quantity: "10", rate: "10" }], { vendors_id: a.vendorId });
    const file = { name: "slip.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF-1.4 slip") };
    const came = await asA.upload("/api/purchaseOrders/receive.php", { purchaseOrders_id: id, date: TODAY, lines: JSON.stringify([{ line: lines(id)[0].purchaseOrderLines_id, quantity: "8" }]), file });
    expect(came.json, came.body.slice(0, 300)).toMatchObject({ result: true, response: { warnings: [] } });
    const bill = await asA.upload("/api/vendorBills/save.php", { vendors_id: a.vendorId, number: `INV-${id}`, date: TODAY, amount: "80", lines: JSON.stringify([{ purchaseOrder: id }]), file });
    expect(bill.json, bill.body.slice(0, 300)).toMatchObject({ result: true, response: { warnings: [], status: "draft" } });
    const billId = bill.json.response.vendorBills_id;

    const files = dbQuery<Line>("SELECT * FROM s3files WHERE instances_id = ? AND s3files_meta_type IN (25, 26) ORDER BY s3files_id DESC LIMIT 2", [a.instanceId]);
    expect(files.map((row) => [row.s3files_meta_type, row.s3files_meta_subType])).toEqual([[26, billId], [25, came.json.response.purchaseOrderReceipts_id]]);
    const opens = async (session: Session, fileId: number) => succeeded(await session.api("/api/file/index.php", { f: fileId }));
    for (const row of files) {
      expect(await opens(asA, row.s3files_id)).toBe(true);
      expect(await opens(asLimitedA, row.s3files_id)).toBe(false);
      for (const endpoint of ["share", "rename", "delete"]) await asA.api(`/api/file/${endpoint}.php`, { s3files_id: row.s3files_id, s3files_name: "Renamed" });
      expect(dbQuery("SELECT * FROM s3files WHERE s3files_id = ?", [row.s3files_id])).toEqual([row]);
      // Not even with a key, as a shared file could be opened with
      dbQuery("UPDATE s3files SET s3files_shareKey = 'e2e-share-key' WHERE s3files_id = ?", [row.s3files_id]);
      expect(succeeded(await asLimitedA.api("/api/file/index.php", { f: row.s3files_id, key: "e2e-share-key" }))).toBe(false);
    }
    // Someone who can see purchase orders but not bills can open the packing slip only
    const actions = dbQuery<Line>("SELECT instancePositions_actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].instancePositions_actions;
    dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PURCHASE_ORDERS:VIEW') WHERE instancePositions_id = ?", [a.positions.limited]);
    expect(await opens(asLimitedA, files[1].s3files_id)).toBe(true);
    expect(await opens(asLimitedA, files[0].s3files_id)).toBe(false);
    expect(await page(asLimitedA, id)).not.toContain('id="poInvoices"');
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);

    expect((await asA.upload("/api/vendorBills/addFile.php", { vendorBills_id: billId, file })).json).toMatchObject({ result: true });
    await ok(asA, "vendorBills/deleteFile", { vendorBills_id: billId, s3files_id: files[0].s3files_id });
    expect(await opens(asA, files[0].s3files_id)).toBe(false);
    expect((await asA.page(`/vendorBill.php?id=${billId}`)).body.match(/class="[^"]*billFileDelete/g)).toHaveLength(1);
  } finally {
    dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
    dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
    dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE instances_id = ? AND vendorBills_id NOT IN (?, ?)", [a.instanceId, a.vendorBillId, a.approvedBillId]);
    fs.rmSync(folder, { recursive: true, force: true });
  }
});

test("receiving through the page", async ({ asA, browser, tenants: { a } }) => {
  const id = await project(asA, a);
  const person = await crew(asA, id, "Receiving Page");
  const order = await crewOrder(asA, id, [person.key]);
  const goods = await issued(asA, "goods", [{ description: "Clamp", quantity: "3", rate: "10" }]);
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    await cacheCdn(page);
    await login(page, a.users.full.email, a.password);
    await page.goto(`/purchaseOrder.php?id=${order}`);
    await page.click("#poReceive");
    await page.getByLabel("Actual hours", { exact: true }).fill("11.5");
    await page.getByText("Update the crew entry to actual hours").click();
    await expect(page.locator(".poUpdateMode")).toHaveValue("cost");
    await page.locator("#poReceiveForm [type=submit]").click();
    await expect(page.locator("#poReceivingTable")).toContainText("11.5 hours");
    expect(entry(person.id)).toMatchObject({ crewAssignments_quantity: "10.00", crewAssignments_actualQuantity: "11.50" });

    await page.goto(`/purchaseOrder.php?id=${goods}`);
    await page.click("#poReceive");
    await page.click("#poReceiveAll");
    await expect(page.locator(".poNow")).toHaveValue("3");
    await page.locator(".poNow").fill("4");
    await expect(page.locator(".poOver")).toBeVisible();
    await page.locator("#poReceiveForm [type=submit]").click();
    await page.locator(".bootbox-accept").click();
    await page.locator(".bootbox", { hasText: "Saved." }).locator(".bootbox-accept").click();
    await expect(page.locator("#poReceipts")).toContainText("1 more than ordered");
    await page.locator(".poReverse").click();
    await page.locator(".bootbox-input-text").fill("Counted wrong");
    await page.locator(".bootbox-accept").click();
    await expect(page.locator("#poReceipts")).toContainText("Counted wrong");
  } finally {
    await context.close();
  }
});
