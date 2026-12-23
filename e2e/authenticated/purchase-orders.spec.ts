import fs from "fs";
import os from "os";
import path from "path";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, mentions, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * Purchase orders (purchaseOrders.php, src/common/libs/bCMS/purchaseOrders.php): what they are for and what they come
 * to, their numbers, statuses and revisions, and their PDFs. Nearly all through the API; the last tests open the pages.
 */

const PAYEE = "PO spec";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
let folder: string;
test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-purchase-orders-"));
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled'), ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
});
test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
});
/** The ones these tests make are put away afterwards, so the first page of the list stays the seeded one */
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

const api = (session: Session, endpoint: string, params: Params) => session.api(`/api/purchaseOrders/${endpoint}.php`, params);
async function ok(session: Session, endpoint: string, params: Params) {
  const response = await api(session, endpoint, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
async function refused(session: Session, endpoint: string, params: Params, message: string | RegExp) {
  const response = await api(session, endpoint, params);
  expect(succeeded(response), response.body.slice(0, 300)).toBe(false);
  expect(response.json.error.message).toMatch(message);
}
type Line = Record<string, unknown> & { subrows?: { id?: number; description: string }[] };
const LINE: Line = { quantity: "1", description: "Something", rate: "100" };
async function create(session: Session, values: Params = {}, lines: Line[] = [LINE]) {
  const made = await ok(session, "new", { purchaseOrders_type: "labor", purchaseOrders_payeeName: PAYEE, ...values, lines: JSON.stringify(lines) });
  return made as { purchaseOrders_id: number; number: string };
}
const status = (session: Session, id: number, to: string, note = "") => ok(session, "status", { purchaseOrders_id: id, status: to, note });
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0];
const lines = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0 ORDER BY purchaseOrderLines_parent IS NOT NULL, purchaseOrderLines_order", [id]);
const history = (id: number) => dbQuery<{ text: string }>("SELECT auditLog_actionData text FROM auditLog WHERE auditLog_actionTable = 'purchaseOrders' AND auditLog_targetID = ? ORDER BY auditLog_id", [id]).map((event) => event.text);
const documents = (id: number) => dbQuery<{ id: number; number: number; revision: number; file: number | null; prefix: string }>("SELECT documents_id id, documents_number number, documents_revision revision, s3files_id file, documents_prefix prefix FROM documents WHERE purchaseOrders_id = ? ORDER BY documents_revision", [id]);
const counter = (t: Tenant) => dbQuery<{ n: number }>("SELECT instances_documentCounter n FROM instances WHERE instances_id = ?", [t.instanceId])[0].n;
async function totals(session: Session, id: number) {
  const listed = (await ok(session, "list", {})).purchaseOrders.find((purchaseOrder: any) => purchaseOrder.purchaseOrders_id === id);
  return listed.totals;
}
async function store(session: Session, id: number, documentId: number) {
  const response = await session.request.post("/api/purchaseOrders/storePdf.php", {
    multipart: { file: { name: "document.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF-e2e") }, purchaseOrders_id: String(id), documents_id: String(documentId) },
  });
  const body = await response.text();
  return body.startsWith("{") ? JSON.parse(body) : { result: false }; // "404" if it isn't theirs
}

test("lines, sales tax and shipping add up, each step rounded to a penny", async ({ asA }) => {
  const { purchaseOrders_id: id } = await create(asA, { purchaseOrders_taxRate: "8.875", purchaseOrders_shipping: "12.34" }, [
    { quantity: "2", timeQuantity: "7.25", rate: "45.55", description: "Stagehand", subrows: [{ description: "1 Hr. walkaway meal" }] }, // 330.2375 → 330.24, x2
    { quantity: "0.333", rate: "10.01", description: "A third" }, // 3.33333
    { quantity: "", timeQuantity: "0", rate: "99", description: "No time" },
    { description: "No rate" },
  ]);
  // 660.48 + 3.33, then 8.875% of it is 58.9131
  expect(await totals(asA, id)).toEqual({
    lines: [{ cost: 33024, extended: 66048 }, { cost: 1001, extended: 333 }, { cost: 0, extended: 0 }, { cost: 0, extended: 0 }],
    subtotal: 66381, tax: 5891, shipping: 1234, total: 73506,
  });

  // An amount takes the place of the percentage, and the other way round
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_taxAmount: "20", purchaseOrders_taxRate: "" });
  expect(await totals(asA, id)).toMatchObject({ tax: 2000, total: 66381 + 2000 + 1234 });
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_taxRate: "10" });
  expect(await totals(asA, id)).toMatchObject({ tax: 6638 });
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_taxRate: "", purchaseOrders_taxAmount: "", purchaseOrders_shipping: "" });
  expect(await totals(asA, id)).toMatchObject({ tax: 0, shipping: 0, total: 66381 });

  await refused(asA, "edit", { purchaseOrders_id: id, purchaseOrders_taxRate: "5", purchaseOrders_taxAmount: "5" }, /not both/);
  await refused(asA, "edit", { purchaseOrders_id: id, purchaseOrders_taxRate: "101" }, /0 to 100/);
  await refused(asA, "edit", { purchaseOrders_id: id, purchaseOrders_shipping: "-1" }, /isn't an amount/);
  await refused(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([{ ...LINE, rate: "lots" }]) }, /rate on line 1/);
  await refused(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([LINE, { ...LINE, start: "2030-01-02T10:00", end: "2030-01-02T09:00" }]) }, /line 2 is before its start/);
  await refused(asA, "lines", { purchaseOrders_id: id, lines: "nonsense" }, /aren't valid/);
  expect(await totals(asA, id)).toMatchObject({ total: 66381 });
});

test("lines and the rows under them can be added, changed, moved and deleted", async ({ asA, tenants: { a, b } }) => {
  const { purchaseOrders_id: id } = await create(asA, {}, [
    { ...LINE, description: "First", unit: "hour", start: "2030-01-02T08:00", end: "2030-01-02T18:00", subrows: [{ description: "Meal" }, { description: "" }, { description: "Parking" }] },
    { ...LINE, description: "Second", partNumber: "P-1" },
  ]);
  const [first, second, meal, parking] = lines(id);
  expect([first, second, meal, parking].map((line) => line.purchaseOrderLines_description)).toEqual(["First", "Second", "Meal", "Parking"]);
  expect(meal).toMatchObject({ purchaseOrderLines_parent: first.purchaseOrderLines_id, purchaseOrderLines_rate: null });

  const kept = { id: first.purchaseOrderLines_id, quantity: "1", rate: "100", description: "First", unit: "hour", start: "2030-01-02T08:00", end: "2030-01-02T18:00" };
  await ok(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([
    { ...LINE, description: "New" }, { ...kept, subrows: [{ id: parking.purchaseOrderLines_id, description: "Free parking" }] },
  ]) });
  const after = lines(id);
  expect(after.map((line) => line.purchaseOrderLines_description)).toEqual(["New", "First", "Free parking"]);
  expect(after[1].purchaseOrderLines_id).toBe(first.purchaseOrderLines_id);
  expect(after[2].purchaseOrderLines_id).toBe(parking.purchaseOrderLines_id);

  // Lines that aren't this purchase order's: one it no longer has, one of its rows as a line, and another business's
  for (const other of [second.purchaseOrderLines_id, parking.purchaseOrderLines_id, b.purchaseOrderLineId, a.purchaseOrderLineId]) {
    await refused(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([{ ...LINE, id: other }]) }, /has been removed/);
  }
  expect(lines(id)).toEqual(after);

  // Goods have no time to multiply the rate by, so a change of type drops it
  await ok(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([{ ...LINE, timeQuantity: "3" }]) });
  expect((await totals(asA, id)).total).toBe(30000);
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_type: "goods" });
  expect((await totals(asA, id)).total).toBe(10000);
});

test("it is for a vendor, a team member or a name, whose details are kept as they were", async ({ asA, tenants: { a, b } }) => {
  const vendor = (await asA.api("/api/vendors/new.php", { vendors_name: `${PAYEE} vendor`, vendors_contactName: "Sam", vendors_address: "1 Dock Road", vendors_email: "sam@example.com", vendors_terms: "Net 45" })).json.response.vendors_id;
  const forVendor = (await create(asA, { purchaseOrders_payeeName: "", vendors_id: vendor })).purchaseOrders_id;
  const copied = { vendors_id: vendor, purchaseOrders_payeeUser: null, purchaseOrders_payeeName: `${PAYEE} vendor`, purchaseOrders_payeeContact: "Sam", purchaseOrders_payeeAddress: "1 Dock Road", purchaseOrders_payeeEmail: "sam@example.com", purchaseOrders_terms: "Net 45" };
  expect(row(forVendor)).toMatchObject(copied);
  dbQuery("UPDATE vendors SET vendors_name = 'Renamed since', vendors_address = 'Moved since', vendors_deleted = 1 WHERE vendors_id = ?", [vendor]);
  await ok(asA, "edit", { purchaseOrders_id: forVendor, vendors_id: vendor, purchaseOrders_internalNotes: "Still for them" });
  expect(row(forVendor)).toMatchObject(copied);

  // What is typed is used instead of the vendor's
  const typed = (await create(asA, { purchaseOrders_payeeName: "", vendors_id: a.vendorId, purchaseOrders_payeeContact: "Alex", purchaseOrders_terms: "COD" })).purchaseOrders_id;
  expect(row(typed)).toMatchObject({ purchaseOrders_payeeContact: "Alex", purchaseOrders_terms: "COD" });

  const forUser = (await create(asA, { purchaseOrders_payeeName: "", purchaseOrders_payeeUser: a.users.limited.id })).purchaseOrders_id;
  expect(row(forUser)).toMatchObject({ vendors_id: null, purchaseOrders_payeeUser: a.users.limited.id, purchaseOrders_payeeEmail: a.users.limited.email });
  await ok(asA, "edit", { purchaseOrders_id: forUser, vendors_id: "", purchaseOrders_payeeUser: "", purchaseOrders_payeeName: `${PAYEE} freelancer` });
  expect(row(forUser)).toMatchObject({ vendors_id: null, purchaseOrders_payeeUser: null, purchaseOrders_payeeName: `${PAYEE} freelancer` });

  const before = counter(a);
  await refused(asA, "new", { purchaseOrders_type: "labor", purchaseOrders_payeeName: "" }, /who the purchase order is for/);
  await refused(asA, "new", { purchaseOrders_type: "labor", vendors_id: a.vendorId, purchaseOrders_payeeUser: a.users.limited.id }, /Choose one/);
  await refused(asA, "new", { purchaseOrders_type: "labor", vendors_id: b.vendorId }, /Vendor not found/);
  await refused(asA, "new", { purchaseOrders_type: "labor", purchaseOrders_payeeUser: b.users.full.id }, /User not found/);
  await refused(asA, "new", { purchaseOrders_type: "favor", purchaseOrders_payeeName: PAYEE }, /what type/);
  expect(counter(a), "none of those used up a number").toBe(before);
});

test("each has a number of its own from the business's counter, with its type's prefix", async ({ asA, tenants: { a } }) => {
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { prefix_poGoods: "BUY-" })).json).toMatchObject({ result: true });
  const start = counter(a);
  const made: string[] = [];
  for (const type of ["labor", "subrental", "service", "goods"]) made.push((await create(asA, { purchaseOrders_type: type, projects_id: a.projectId })).number);
  expect(made).toEqual([`LPO-${start + 1}`, `SPO-${start + 2}`, `SVPO-${start + 3}`, `BUY-${start + 4}`]);

  // A change of type changes the prefix, until it has been issued
  const { purchaseOrders_id: id } = await create(asA);
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_type: "service" });
  expect(documents(id)).toMatchObject([{ prefix: "SVPO-", number: start + 5, revision: 1 }]);
  await status(asA, id, "issued");
  await refused(asA, "edit", { purchaseOrders_id: id, purchaseOrders_type: "labor" }, /type can't be changed/);

  // Looking at one, or making its PDF, takes no number
  for (const options of ["&preview=1", ""]) expect((await asA.page(`/purchaseOrderPdf.php?id=${id}${options}`)).body).toContain(`SVPO-${start + 5}`);
  expect(counter(a)).toBe(start + 5);
});

test("a purchase order moves only between the statuses it can", async ({ asA, tenants: { a } }) => {
  const { purchaseOrders_id: id } = await create(asA, {}, []);
  const move = (to: string, message = /can't be changed to/) => refused(asA, "status", { purchaseOrders_id: id, status: to }, message);
  for (const to of ["confirmed", "partReceived", "received", "closed", "draft"]) await move(to);
  await move("nonsense", /not recognized/);
  await status(asA, id, "quoteRequested");
  await status(asA, id, "tentative");
  await move("issued", /Add a line/);
  await ok(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([LINE]) });
  expect(row(id).purchaseOrders_orderDate).toBeNull();
  await status(asA, id, "issued");
  expect(row(id).purchaseOrders_orderDate, "issuing fills in the order date").not.toBeNull();
  for (const to of ["draft", "quoteRequested", "tentative"]) await move(to);
  await refused(asA, "delete", { purchaseOrders_id: id }, /Cancel it first/);
  await status(asA, id, "confirmed", "By phone");
  await status(asA, id, "partReceived");
  await move("cancelled");
  await status(asA, id, "received");
  await status(asA, id, "closed");

  // Closed is the end, except going back to where it was
  for (const to of ["issued", "confirmed", "cancelled"]) await move(to);
  await refused(asA, "edit", { purchaseOrders_id: id, purchaseOrders_internalNotes: "No" }, /Reopen it/);
  await refused(asA, "lines", { purchaseOrders_id: id, lines: "[]" }, /Reopen it/);
  await status(asA, id, "received");
  expect(history(id)).toEqual(expect.arrayContaining(["Draft to Quote requested", "Issued to Confirmed: By phone", "Received to Closed", "Closed to Received"]));
  expect(mentions(await asA.page(`/purchaseOrder.php?id=${id}`), "Issued to Confirmed: By phone")).toBe(true);

  // A cancelled one can be reopened or deleted
  const other = (await create(asA)).purchaseOrders_id;
  await status(asA, other, "tentative");
  await status(asA, other, "cancelled");
  await refused(asA, "status", { purchaseOrders_id: other, status: "draft" }, /can't be changed to/);
  await status(asA, other, "tentative");
  await status(asA, other, "cancelled");
  await ok(asA, "delete", { purchaseOrders_id: other });
  expect(succeeded(await api(asA, "edit", { purchaseOrders_id: other, purchaseOrders_terms: "Net 1" }))).toBe(false);
  expect(dbQuery("SELECT documents_id FROM documents WHERE purchaseOrders_id = ? AND documents_deleted = 0", [other])).toHaveLength(0);
  expect(row(a.purchaseOrderId).purchaseOrders_status, "another purchase order").toBe("draft");
});

test("changing what an issued one says makes a new revision, and the PDFs before are kept", async ({ asA }) => {
  const { purchaseOrders_id: id, number } = await create(asA);
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_terms: "Net 30" });
  await status(asA, id, "issued");
  expect(documents(id)).toHaveLength(1);
  expect(await store(asA, id, documents(id)[0].id)).toMatchObject({ result: true });

  // Not what the vendor sees, or no change at all
  const line = lines(id)[0];
  const same = { ...LINE, id: line.purchaseOrderLines_id };
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_internalNotes: "Ask about parking", purchaseOrders_terms: "Net 30", lines: JSON.stringify([same]) });
  expect(row(id)).toMatchObject({ purchaseOrders_revision: 1, purchaseOrders_internalNotes: "Ask about parking" });

  expect(await ok(asA, "lines", { purchaseOrders_id: id, lines: JSON.stringify([{ ...same, rate: "150" }]) })).toMatchObject({ revised: true, revision: 2 });
  expect(row(id)).toMatchObject({ purchaseOrders_revision: 2, purchaseOrders_status: "issued" });
  expect(history(id).at(-1)).toBe("Revision 2: changed lines. Total was £100.00, now £150.00");
  let [first, second] = documents(id);
  expect(second).toMatchObject({ number: first.number, revision: 2, file: null });
  expect(first.file).not.toBeNull();
  expect(await store(asA, id, second.id)).toMatchObject({ result: true });
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_shipping: "5" });
  expect(documents(id).map((document) => document.revision)).toEqual([1, 2, 3]);

  // Each PDF is still there, under the number and revision it was made for
  [first, second] = documents(id);
  const names = dbQuery<{ name: string; type: number }>("SELECT s3files_name name, s3files_meta_type type FROM s3files WHERE s3files_id IN (?, ?) ORDER BY s3files_id", [first.file, second.file]);
  expect(names).toEqual([{ name: number, type: 23 }, { name: `${number} R2`, type: 23 }]);
  for (const file of [first.file, second.file]) expect(succeeded(await asA.api("/api/file/index.php", { f: file }))).toBe(true);
  const page = (await asA.page(`/purchaseOrder.php?id=${id}`)).body;
  expect(page).toContain(`${number} R3`);
  expect(page).toContain(`There is no PDF of ${number} R3 yet`);
});

test("someone who can edit but not issue can't issue one, or change what an issued one says", async ({ asA, asLimitedA, tenants: { a } }) => {
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},PURCHASE_ORDERS:VIEW,PURCHASE_ORDERS:EDIT`, a.positions.limited]);
  try {
    const { purchaseOrders_id: id } = await create(asA);
    await ok(asLimitedA, "edit", { purchaseOrders_id: id, purchaseOrders_terms: "Net 10" });
    await status(asLimitedA, id, "tentative");
    expect(succeeded(await api(asLimitedA, "status", { purchaseOrders_id: id, status: "issued" }))).toBe(false);
    await status(asA, id, "issued");
    await refused(asLimitedA, "edit", { purchaseOrders_id: id, purchaseOrders_terms: "Net 90" }, /needs permission to issue/);
    await ok(asLimitedA, "edit", { purchaseOrders_id: id, purchaseOrders_internalNotes: "Noted" });
    expect(row(id)).toMatchObject({ purchaseOrders_terms: "Net 10", purchaseOrders_internalNotes: "Noted", purchaseOrders_revision: 1 });
    const page = await asLimitedA.page(`/purchaseOrder.php?id=${id}`);
    expect(mentions(page, "only someone who can issue purchase orders")).toBe(true);

    // Nor can they open a PDF once they can't see purchase orders
    const stored = await store(asA, id, documents(id)[0].id);
    expect(succeeded(await asLimitedA.api("/api/file/index.php", { f: stored.response.id }))).toBe(true);
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
    expect(succeeded(await asLimitedA.api("/api/file/index.php", { f: stored.response.id }))).toBe(false);
    expect((await store(asLimitedA, id, documents(id)[0].id)).result).toBe(false);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
});

test("a PDF is stored only for a purchase order's own revisions", async ({ asA, tenants: { a, b } }) => {
  const { purchaseOrders_id: id } = await create(asA);
  for (const [purchaseOrder, document] of [[id, a.purchaseOrderDocumentId], [a.purchaseOrderId, documents(id)[0].id], [b.purchaseOrderId, b.purchaseOrderDocumentId], [id, b.purchaseOrderDocumentId]]) {
    expect((await store(asA, purchaseOrder, document)).result).toBe(false);
  }
  expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_meta_type = 23 AND s3files_meta_subType IN (?, ?, ?)", [id, a.purchaseOrderId, b.purchaseOrderId])).toHaveLength(0);
});

test("the list can be searched and filtered, and a project and vendor lead to theirs", async ({ asA, tenants: { a } }) => {
  const goods = await create(asA, { purchaseOrders_type: "goods", purchaseOrders_payeeName: `${PAYEE} 100% Cables`, projects_id: a.projectId });
  const forVendor = await create(asA, { purchaseOrders_payeeName: "", vendors_id: a.vendorId });
  await status(asA, goods.purchaseOrders_id, "issued");
  const ids = async (filters: Params) => {
    const found = (await ok(asA, "list", filters)).purchaseOrders.map((purchaseOrder: any) => purchaseOrder.purchaseOrders_id);
    const page = (await asA.page(`/purchaseOrders.php?${new URLSearchParams(filters as Record<string, string>)}`)).body;
    expect([...page.matchAll(/data-purchase-order-id="(\d+)"/g)].map((match) => Number(match[1])), "the page shows the same").toEqual(found);
    return found;
  };
  const [one, two, seeded] = [goods.purchaseOrders_id, forVendor.purchaseOrders_id, a.purchaseOrderId];
  expect(await ids({})).toEqual([two, one, a.subrentalOrderId, seeded]);
  expect(await ids({ status: "issued" })).toEqual([one]);
  expect(await ids({ type: "labor" })).toEqual([two, seeded]);
  expect(await ids({ vendor: String(a.vendorId) })).toEqual([two, seeded]);
  expect(await ids({ project: String(a.projectId) })).toEqual([one, seeded]);
  expect(await ids({ type: "labor", project: String(a.projectId) })).toEqual([seeded]);
  expect(await ids({ q: goods.number })).toEqual([one]);
  expect(await ids({ q: "100% cab" })).toEqual([one]);
  expect(await ids({ q: "1%cables" }), "a % isn't a wildcard").toEqual([]);
  expect(await ids({ status: "nonsense" })).toEqual([]);

  const project = (await asA.page(`/project/?id=${a.projectId}`)).body;
  expect(project).toContain(`/purchaseOrder.php?project=${a.projectId}`);
  expect(project).toContain(goods.number);
  expect(project).not.toContain(forVendor.number);
  expect((await asA.page("/vendors.php")).body).toContain(`/purchaseOrders.php?vendor=${a.vendorId}`);
});

/** Everything printed by the PDF a page makes, in order, with | between pieces */
async function printed(page: Page, address: string) {
  await page.goto(address, { waitUntil: "load" });
  await page.waitForSelector("body[data-preview-bytes]", { state: "attached" });
  return page.evaluate(() => {
    const found: string[] = [];
    const walk = (node: any) => {
      if (typeof node === "string") found.push(node);
      else if (Array.isArray(node)) node.forEach(walk);
      else if (node && typeof node === "object") for (const key of ["text", "stack", "columns", "table", "body"]) if (node[key] !== undefined) walk(node[key]);
    };
    walk(JSON.parse((window as any).pdfContent));
    return found.filter((text) => text !== "").join("|");
  });
}

test("a PDF has the columns of its type, in every layout", async ({ page, asA, tenants: { a, password } }) => {
  const base = { purchaseOrders_payeeContact: "Sam", purchaseOrders_shipToName: "Town Hall", purchaseOrders_terms: "Net 30", purchaseOrders_orderDate: "2030-01-02", projects_id: a.projectId, purchaseOrders_vendorNotes: "Use the back door", purchaseOrders_taxRate: "10", purchaseOrders_shipping: "5" };
  const made: Record<string, { purchaseOrders_id: number; number: string }> = {
    labor: await create(asA, base, [{ quantity: "2", description: "Stagehand", notes: "Blacks", unit: "hour", timeQuantity: "7.5", rate: "20", start: "2030-01-02T08:00", end: "2030-01-02T15:30", subrows: [{ description: "1 Hr. walkaway meal" }] }]),
    goods: await create(asA, { ...base, purchaseOrders_type: "goods" }, [{ quantity: "3", description: "Gaffer tape", notes: "Black", unit: "roll", partNumber: "GT-50", rate: "10" }]),
    subrental: await create(asA, { ...base, purchaseOrders_type: "subrental" }, [{ quantity: "1.5", description: "Line array", notes: "With rigging", unit: "week", rate: "400" }]),
    service: await create(asA, { ...base, purchaseOrders_type: "service" }, [{ quantity: "1", description: "Trucking", unit: "flat", rate: "250" }]),
  };
  await status(asA, made.goods.purchaseOrders_id, "issued");
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.addInitScript(() => {
    let pdfMake: any;
    Object.defineProperty(window, "pdfMake", { configurable: true, get: () => pdfMake, set: (value) => {
      const createPdf = value.createPdf;
      value.createPdf = (definition: any, ...rest: any[]) => {
        (window as any).pdfContent = JSON.stringify(definition.content);
        return createPdf.call(value, definition, ...rest);
      };
      pdfMake = value;
    } });
  });
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("dialog", async (dialog) => { errors.push(dialog.message()); await dialog.dismiss(); });

  const text: Record<string, Record<string, string>> = {};
  for (const layout of ["current", "ruled", "accent", "soft"]) {
    expect((await asA.api("/api/instances/editInstanceDocuments.php", { layout, poTerms: "Send invoices to accounts.\n<b>No</b> substitutions.", poSignature: "Approved by", poVendorSignature: "Accepted by vendor" })).json).toMatchObject({ result: true });
    text[layout] = {};
    for (const [type, { purchaseOrders_id: id }] of Object.entries(made)) text[layout][type] = await printed(page, `/purchaseOrderPdf.php?id=${id}&preview=1`);
  }
  expect(errors).toEqual([]);
  // The layouts only differ in how they look, and Current, which has no boxes, is printed as Ruled
  for (const layout of ["current", "accent", "soft"]) expect(text[layout]).toEqual(text.ruled);

  const { labor, goods, subrental, service } = text.ruled;
  for (const piece of [
    `|Labor Purchase Order|${made.labor.number}|`, `|Vendor|Venue|${PAYEE}|Sam|Town Hall|`, "|Account Manager|Entered By|Status|Terms|", "|Draft|Net 30|", "|Order Date|", "|Notes|Use the back door|",
    "|Qty|Description|Notes|Time Qty|Rate|Cost|Cost Extended|2|Stagehand|Blacks|7.5|£20.00/hour|£150.00|£300.00|", "03:30pm|1 Hr. walkaway meal|",
    "|Subtotal|£300.00|Sales Tax (10%)|£30.00|Shipping|£5.00|Total|£335.00|", "Send invoices to accounts.", "|Approved by|Date|Accepted by vendor|Date",
  ]) expect(labor).toContain(piece);
  for (const piece of [`|Purchase Order|${made.goods.number}|`, `|Vendor|Ship to|${PAYEE}|Sam|Town Hall|`, "|Issued|Net 30|", "|Qty|Part No.|Description|Unit|Unit Cost|Extended|3|GT-50|Gaffer tape|roll|£10.00|£30.00|Black|", "|Total|£38.00|"]) expect(goods).toContain(piece);
  for (const piece of ["|Subrental Purchase Order|", "|Qty|Description|Notes|Unit|Rate|Extended|1.5|Line array|With rigging|week|£400.00|£600.00|"]) expect(subrental).toContain(piece);
  for (const piece of ["|Service Purchase Order|", "|Vendor|Venue|", "|1|Trucking|flat|£250.00|£250.00|"]) expect(service).toContain(piece);
});

test("a labor purchase order can be written, issued and its PDF kept from the page", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto(`/purchaseOrder.php?project=${a.projectId}`, { waitUntil: "load" });
  await expect(page.locator("#projects_id")).toHaveValue(String(a.projectId));
  await page.locator("#poPayeeKind").selectOption("vendor");
  await page.locator('.poPayee[data-kind="vendor"] .select2-selection').click();
  await page.locator(".select2-search__field").fill(`${a.marker} vendor`);
  await page.locator(".select2-results__option", { hasText: `${a.marker} vendor` }).first().click();
  const line = page.locator(".poLine").first();
  await line.locator("[data-field=quantity]").fill("2");
  await line.locator("[data-field=description]").fill("Rigger");
  await line.locator("[data-field=timeQuantity]").fill("7.25");
  await line.locator("[data-field=rate]").fill("45.55");
  await line.getByRole("button", { name: "Add a row under it" }).click();
  await line.locator(".poSubrow input").fill("1 Hr. walkaway meal");
  await expect(line.locator(".poExtended")).toHaveText("£660.48");
  await page.getByRole("button", { name: "Add line" }).click();
  await page.locator(".poLine").nth(1).locator("[data-field=description]").fill("Lead");
  await page.locator(".poLine").nth(1).locator("[data-field=rate]").fill("1,000");
  await page.locator(".poLine").nth(1).getByRole("button", { name: "Move up" }).click();
  await page.locator("#poTax").fill("8.875");
  await page.locator("#purchaseOrders_shipping").fill("12.34");
  await expect(page.locator("#poTotals [data-total=total]")).toHaveText("£1,820.19");
  await page.getByRole("button", { name: "Create", exact: true }).click();
  await page.waitForURL(/purchaseOrder\.php\?id=\d+/);
  const id = Number(new URL(page.url()).searchParams.get("id"));
  expect(row(id)).toMatchObject({ vendors_id: a.vendorId, projects_id: a.projectId, purchaseOrders_status: "draft" });
  expect(lines(id).map((saved) => saved.purchaseOrderLines_description)).toEqual(["Lead", "Rigger", "1 Hr. walkaway meal"]);
  // The page works out the same total as is saved
  expect((await totals(asA, id)).total).toBe(182019);
  await expect(page.locator("#poTotals [data-total=total]")).toHaveText("£1,820.19");

  // Saving again with nothing changed changes nothing
  const events = history(id).length;
  await Promise.all([page.waitForNavigation(), page.locator("#poSave").click()]);
  expect(history(id)).toHaveLength(events);

  await page.getByRole("button", { name: "Issue", exact: true }).click();
  await page.locator("#poStatusNote").fill("Agreed by phone");
  await Promise.all([page.waitForNavigation(), page.locator("#poStatusSave").click()]);
  await expect(page.locator("#poStatus")).toHaveText("Issued");
  await expect(page.locator("#poHistory")).toContainText("Draft to Issued: Agreed by phone");

  // Generating the PDF stores it on the purchase order
  const pdf = await page.context().newPage();
  await pdf.goto(`/purchaseOrderPdf.php?id=${id}`, { waitUntil: "load" });
  await expect.poll(() => documents(id)[0].file).not.toBeNull();
  await pdf.close();
  await page.reload({ waitUntil: "load" });
  await expect(page.locator("#poDocuments")).toContainText(documents(id)[0].prefix + documents(id)[0].number);

  // On a phone, its line in the list opens it
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto("/purchaseOrders.php", { waitUntil: "load" });
  // Its link covers the whole of it, so a tap anywhere there is on the link
  await page.locator(`tr[data-purchase-order-id="${id}"] .badge`).click({ force: true });
  await page.waitForURL(new RegExp(`purchaseOrder\\.php\\?id=${id}$`));
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "the page fits a phone").toBeLessThanOrEqual(0);
  expect(errors).toEqual([]);
});
