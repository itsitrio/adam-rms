import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, type Params, type Session, succeeded, test, type Tenant } from "../tenants";

/**
 * Vendor bills (src/common/libs/bCMS/vendorBills.php) and payments (vendorPayments.php): what a bill is for, how it compares
 * with what was ordered and received, approving it, paying it, and what expenses on it do to a project's costs.
 */

const day = (days: number, from = new Date()) => {
  const date = new Date(from);
  date.setDate(date.getDate() + days);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
};
const TODAY = day(0);
type Row = Record<string, any>;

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

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE instances_id = ? AND vendorBills_id NOT IN (?, ?)", [a.instanceId, a.vendorBillId, a.approvedBillId]);
  dbQuery("UPDATE vendorPayments SET vendorPayments_deleted = 1 WHERE instances_id = ? AND vendorPayments_id != ?", [a.instanceId, a.vendorCreditId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

const VENDOR = "Billing Vendor";
let serial = 0;
/** An issued purchase order for goods: how many were ordered and came, at a rate */
async function order(session: Session, ordered: number, came: number, rate: number, fields: Params = {}) {
  const { purchaseOrders_id: id } = await ok(session, "purchaseOrders/new", { purchaseOrders_type: "goods", purchaseOrders_payeeName: VENDOR, purchaseOrders_terms: "Net 30", ...fields });
  await ok(session, "purchaseOrders/lines", { purchaseOrders_id: id, lines: JSON.stringify([{ description: "Tape", quantity: String(ordered), rate: String(rate) }]) });
  await ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: "issued" });
  if (came) await receive(session, id, came);
  return id as number;
}
async function receive(session: Session, id: number, came: number) {
  const [line] = dbQuery<Row>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0", [id]);
  await ok(session, "purchaseOrders/receive", { purchaseOrders_id: id, date: TODAY, lines: JSON.stringify([{ line: line.purchaseOrderLines_id, quantity: String(came) }]) });
}
const bill = (amount: string, lines: Params[], fields: Params = {}): Params => ({ payeeName: VENDOR, number: `VB-${Date.now()}-${++serial}`, date: TODAY, amount, lines: JSON.stringify(lines), submit: "1", ...fields });
const enter = (session: Session, amount: string, lines: Params[], fields: Params = {}) => ok(session, "vendorBills/save", bill(amount, lines, fields)) as Promise<{ vendorBills_id: number; status: string; warnings: string[] }>;
const act = (session: Session, id: number, action: string, reason = "") => ok(session, "vendorBills/status", { vendorBills_id: id, action, reason });
async function approved(session: Session, amount: string, lines: Params[], fields: Params = {}) {
  const { vendorBills_id: id } = await enter(session, amount, lines, fields);
  await act(session, id, "approve");
  return id;
}
const row = (id: number) => dbQuery<Row>("SELECT * FROM vendorBills WHERE vendorBills_id = ?", [id])[0];
const statusOf = (id: number) => row(id).vendorBills_status;
const orderStatus = (id: number) => dbQuery<Row>("SELECT purchaseOrders_status s FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0].s;
const pay = (session: Session, amount: string, bills: Params[], more: Params = {}) => ok(session, "vendorBills/pay", { date: TODAY, amount, method: "Check", reference: "1001", bills: JSON.stringify(bills), ...more });
const settings = (session: Session, values: Params) => ok(session, "instances/editInstanceDocuments", values);
/** The text of an element of a page, without its tags */
const text = (body: string, id: string) => (body.split(`id="${id}"`)[1] ?? "").split(/<\/(?:p|ul|h3)>/)[0].replace(/^[^>]*>/, "").replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
const card = async (session: Session, orderId: number) => text((await session.page(`/purchaseOrder.php?id=${orderId}`)).body, "poInvoiceMatch");
/** Rows of an exported file, by the names of its columns */
async function exported(session: Session, query: string) {
  const response = await session.page(`/vendorBillsExport.php?${query}`);
  const cells = response.body.replace(/^\uFEFF/, "").trim().split("\n").map((line) => [...line.matchAll(/(?:^|,)(?:"((?:[^"]|"")*)"|([^,]*))/g)].map((m) => (m[1] ?? m[2]).replace(/""/g, '"')));
  return cells.slice(1).map((cell) => Object.fromEntries(cells[0].map((name, i) => [name, cell[i]])));
}

test("a bill for one purchase order, or shared between two, is matched with what was ordered and received", async ({ asA, tenants: { a } }) => {
  const one = await order(asA, 10, 8, 10);
  await ok(asA, "purchaseOrders/edit", { purchaseOrders_id: one, purchaseOrders_taxRate: "10", purchaseOrders_shipping: "5" });
  // 8 x £10, 10% and £5. The one line takes the rest of the bill, and the terms are the purchase order's
  const first = await enter(asA, "93", [{ purchaseOrder: one }], { tax: "8", shipping: "5", date: "2026-01-31" });
  expect(first).toMatchObject({ status: "awaiting", warnings: [] });
  expect(row(first.vendorBills_id)).toMatchObject({ vendorBills_terms: "Net 30", vendorBills_dueDate: "2026-03-02", vendorBills_payeeName: VENDOR });
  expect(dbQuery("SELECT vendorBillLines_amount, vendorBillLines_total FROM vendorBillLines WHERE vendorBills_id = ?", [first.vendorBills_id])).toEqual([{ vendorBillLines_amount: 8000, vendorBillLines_total: 9300 }]);
  expect(await card(asA, one)).toBe("Matches Billed £93.00 of £93.00 received.");

  // The rest comes, and is on one bill with another purchase order, which has had nothing
  await receive(asA, one, 2);
  const two = await order(asA, 5, 0, 20);
  expect(await card(asA, one)).toContain("£22.00 not billed");
  const unbilled = (await asA.page("/vendorBills.php?view=unbilled")).body;
  expect(unbilled).toContain(`data-purchase-order-id="${one}"`);
  expect(unbilled).not.toContain(`data-purchase-order-id="${two}"`);
  const both = await enter(asA, "132", [{ purchaseOrder: one, amount: "20" }, { purchaseOrder: two, amount: "100" }], { tax: "12" });
  // The £12 of tax wasn't on the second purchase order
  expect(both.warnings).toEqual([expect.stringContaining("nothing has been received yet"), expect.stringContaining("billed £10.00 more than was ordered")]);
  // Shared in proportion to £20 and £100
  expect(dbQuery<Row>("SELECT vendorBillLines_total t FROM vendorBillLines WHERE vendorBills_id = ? ORDER BY vendorBillLines_id", [both.vendorBills_id]).map((line) => line.t)).toEqual([2200, 11000]);
  expect(await card(asA, one)).toBe("Matches Billed £115.00 of £115.00 received.");
  expect(await card(asA, two)).toBe("Nothing received Billed £110.00 of £0.00 received.");
  const page = (await asA.page(`/vendorBill.php?id=${both.vendorBills_id}`)).body;
  expect(page).toContain('data-problem="notReceived"');
  expect(page).toContain('data-problem="overOrdered"');

  // What can't be billed
  await refused(asA, "vendorBills/save", bill("5", [{ purchaseOrder: a.subrentalOrderId }]), /is for .* rental house, not who the bill is from/);
  const { purchaseOrders_id: draft } = await ok(asA, "purchaseOrders/new", { purchaseOrders_type: "goods", purchaseOrders_payeeName: VENDOR });
  await refused(asA, "vendorBills/save", bill("5", [{ purchaseOrder: draft }]), /Issue .* before/);
  await refused(asA, "vendorBills/save", bill("50", [{ purchaseOrder: one, amount: "20" }, { purchaseOrder: two, amount: "20" }]), /bill is for £50.00, but its lines, tax and shipping come to £40.00/);
  for (const [change, message] of [[{ number: "" }, /bill's number/], [{ date: "x" }, /bill's date/], [{ amount: "-1" }, /bill's total/], [{ amount: "0" }, /bill's total/], [{ lines: "[]" }, /what the bill is for/], [{ lines: "[{}]" }, /say what the expense is/], [{ payeeName: "" }, /who it's from/]] as [Params, RegExp][])
    await refused(asA, "vendorBills/save", { ...bill("5", [{ purchaseOrder: one }]), ...change }, message);
  await refused(asA, "purchaseOrders/status", { purchaseOrders_id: two, status: "cancelled" }, /vendor's bill/);
});

test("differences over the tolerance are pointed out, and the same number twice is refused", async ({ asA }) => {
  const id = await order(asA, 10, 10, 10);
  const [{ line }] = dbQuery<Row>("SELECT purchaseOrderReceiptLines_id line FROM purchaseOrderReceiptLines JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id) WHERE purchaseOrders_id = ?", [id]);
  const { vendorBills_id: first } = await enter(asA, "104", [{ purchaseOrder: id }], { number: "INV-0077", date: "2026-01-02" });
  const problems = async (bill = first) => [...(await asA.page(`/vendorBill.php?id=${bill}`)).body.matchAll(/data-problem="(\w+)"/g)].map((m) => m[1]);
  expect(await problems()).toEqual(["overReceived", "overOrdered"]);
  await settings(asA, { billToleranceAmount: "3.99" });
  expect(await problems()).toEqual(["overReceived", "overOrdered"]);
  await settings(asA, { billTolerancePercent: "4" }); // Whichever is more
  expect(await problems()).toEqual([]);
  await refused(asA, "instances/editInstanceDocuments", { billTolerancePercent: "101" }, /between 0 and 100/);

  // The vendor's numbers
  await refused(asA, "vendorBills/save", bill("5", [{ purchaseOrder: id }], { number: " inv-0077 " }), /INV-0077 from Billing Vendor is already entered/);
  expect((await enter(asA, "5", [{ description: "Fee" }], { number: "INV 77" })).warnings).toEqual([expect.stringContaining("looks like bill INV-0077")]);
  expect((await enter(asA, "104", [{ description: "Fee" }], { number: "Other", date: "2026-01-02" })).warnings).toEqual([expect.stringContaining("looks like bill INV-0077")]);
  expect((await enter(asA, "5", [{ description: "Fee" }], { number: "INV-0077", payeeName: "Someone else" })).warnings).toEqual([]);
  await act(asA, first, "void", "Entered wrong");
  expect(await card(asA, id)).toContain("£100.00 not billed");

  // One line of a receipt: 4 at £10 are £40
  const { vendorBills_id: part } = await enter(asA, "60", [{ purchaseOrder: id, receiptLine: line, quantity: "4", amount: "60" }], { number: "INV-0077" });
  expect(await problems(part)).toEqual(["price", "duplicate"]);
  await ok(asA, "vendorBills/save", { vendorBills_id: part, amount: "110", lines: JSON.stringify([{ purchaseOrder: id, receiptLine: line, quantity: "11" }]) });
  expect(await problems(part)).toEqual(["overReceived", "overOrdered", "quantity", "duplicate"]);
});

test("approving, disputing and voiding bills", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await order(asA, 10, 10, 10);
  // A draft can be unfinished, but not submitted
  const draft = await enter(asA, "100", [], { submit: "" });
  expect(draft.status).toBe("draft");
  await refused(asA, "vendorBills/status", { vendorBills_id: draft.vendorBills_id, action: "submit" }, /what the bill is for/);
  await refused(asA, "vendorBills/status", { vendorBills_id: draft.vendorBills_id, action: "approve" }, /bill that is draft/);
  await ok(asA, "vendorBills/save", { vendorBills_id: draft.vendorBills_id, lines: JSON.stringify([{ purchaseOrder: id }]), submit: "1" });
  await act(asA, draft.vendorBills_id, "sendBack");
  await act(asA, draft.vendorBills_id, "submit");
  await act(asA, draft.vendorBills_id, "approve");
  expect(row(draft.vendorBills_id)).toMatchObject({ vendorBills_status: "approved", vendorBills_approvedBy: a.users.full.id });
  await refused(asA, "vendorBills/save", { vendorBills_id: draft.vendorBills_id, amount: "90" }, /approved, so what it says can't be changed. Take back its approval/);
  await ok(asA, "vendorBills/save", { vendorBills_id: draft.vendorBills_id, note: "Pay on Friday", dueDate: "2036-01-04" });

  await refused(asA, "vendorBills/status", { vendorBills_id: draft.vendorBills_id, action: "dispute" }, /Say why/);
  await act(asA, draft.vendorBills_id, "dispute", "Two were broken");
  await refused(asA, "vendorBills/pay", { date: TODAY, amount: "100", bills: JSON.stringify([{ bill: draft.vendorBills_id, amount: "100" }]) }, /is disputed. Only approved bills/);
  await act(asA, draft.vendorBills_id, "resolve");
  expect(statusOf(draft.vendorBills_id)).toBe("approved");
  await act(asA, draft.vendorBills_id, "unapprove");
  await act(asA, draft.vendorBills_id, "void", "Wrong vendor");
  await refused(asA, "vendorBills/status", { vendorBills_id: draft.vendorBills_id, action: "submit" }, /bill that is void/);
  await refused(asA, "vendorBills/save", { vendorBills_id: draft.vendorBills_id, note: "No" }, /void/);
  const history = (await asA.page(`/vendorBill.php?id=${draft.vendorBills_id}`)).body.split('id="billHistory"')[1];
  for (const entry of ["Entered bill", "Changed lines", "Submitted for approval", "Went back to draft", "Approved", "Changed due date, note", "Disputed: Two were broken", "Dispute resolved", "Approval taken back", "Voided: Wrong vendor"]) expect(history).toContain(entry);

  // Not by who entered it, or by who last changed what it's for
  await settings(asA, { billsNotOwnApproval: "true" });
  const own = (await enter(asA, "100", [{ purchaseOrder: id }])).vendorBills_id;
  await refused(asA, "vendorBills/status", { vendorBills_id: own, action: "approve" }, /someone else has to approve it/);
  const actions = dbQuery<Row>("SELECT instancePositions_actions x FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].x;
  try {
    const may = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[actions, ...permissions].join(","), a.positions.limited]);
    may("VENDOR_BILLS:VIEW", "VENDOR_BILLS:EDIT");
    await refused(asLimitedA, "vendorBills/status", { vendorBills_id: own, action: "approve" }, /permission/);
    expect(succeeded(await asLimitedA.api("/api/vendorBills/pay.php", { date: TODAY, amount: "1", bills: "[]", payeeName: VENDOR }))).toBe(false);
    may("VENDOR_BILLS:VIEW", "VENDOR_BILLS:EDIT", "VENDOR_BILLS:APPROVE");
    await ok(asLimitedA, "vendorBills/save", { vendorBills_id: own, tax: "1", lines: JSON.stringify([{ purchaseOrder: id, amount: "99" }]) });
    await refused(asLimitedA, "vendorBills/status", { vendorBills_id: own, action: "approve" }, /someone else has to approve it/);
    const other = (await enter(asA, "1", [{ description: "Fee" }])).vendorBills_id;
    await act(asLimitedA, other, "approve");
    // Voiding what has been approved takes the permission to approve
    may("VENDOR_BILLS:VIEW", "VENDOR_BILLS:EDIT");
    await refused(asLimitedA, "vendorBills/status", { vendorBills_id: other, action: "void", reason: "No" }, /permission/);
    await act(asLimitedA, own, "void", "Mine");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }

  // Automatically, only if it is all for purchase orders and matches
  await settings(asA, { billsNotOwnApproval: "false", billsAutoApprove: "true" });
  expect((await enter(asA, "101", [{ purchaseOrder: id }])).status).toBe("awaiting");
  expect((await enter(asA, "1", [{ description: "Fee" }])).status).toBe("awaiting");
  dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE vendorBills_payeeName = ?", [VENDOR]);
  expect((await enter(asA, "60", [{ purchaseOrder: id }])).status).toBe("approved");
});

test("payments, credits and voiding them", async ({ asA, tenants: { a } }) => {
  const vendor = (await ok(asA, "vendors/new", { vendors_name: `Paid Vendor ${Date.now()}`, vendors_terms: "2/10 Net 30" })).vendors_id;
  const from = { vendors_id: vendor, payeeName: "" };
  const one = await approved(asA, "100", [{ description: "Trucking" }], from);
  const two = await approved(asA, "50", [{ description: "Fuel" }], from);
  const waiting = (await enter(asA, "10", [{ description: "Tolls" }], from)).vendorBills_id;
  const other = await approved(asA, "10", [{ description: "Other" }]);
  expect(row(one)).toMatchObject({ vendorBills_terms: "2/10 Net 30", vendorBills_dueDate: day(30) });
  expect(text((await asA.page(`/vendorBill.php?id=${one}`)).body, "billDiscount")).toContain("£2.00 off if it's paid by");

  const attempt = (amount: string, bills: Params[]) => ({ date: TODAY, amount, bills: JSON.stringify(bills) });
  await refused(asA, "vendorBills/pay", attempt("101", [{ bill: one, amount: "101" }]), /Only £100.00 is owed/);
  await refused(asA, "vendorBills/pay", attempt("99", [{ bill: one, amount: "99", discount: "1.01" }]), /Only £100.00 is owed/);
  await refused(asA, "vendorBills/pay", attempt("20", [{ bill: one, amount: "30" }]), /£30.00, which is more than the payment/);
  await refused(asA, "vendorBills/pay", attempt("20", [{ bill: one, amount: "10" }, { bill: other, amount: "10" }]), /only be to one vendor/);
  await refused(asA, "vendorBills/pay", attempt("10", [{ bill: waiting, amount: "10" }]), /awaiting approval. Only approved/);

  // Part of one, then the rest of it with the other, less a discount for paying early, and £5 too much
  await pay(asA, "40", [{ bill: one, amount: "40" }]);
  expect(statusOf(one)).toBe("partPaid");
  await refused(asA, "vendorBills/status", { vendorBills_id: one, action: "void", reason: "No" }, /Void what has been paid/);
  const run = await pay(asA, "113", [{ bill: one, amount: "58", discount: "2" }, { bill: two, amount: "50" }], { method: "Zelle" });
  expect(run).toMatchObject({ unapplied: 500, warnings: [] });
  expect([statusOf(one), statusOf(two)]).toEqual(["paid", "paid"]);
  const page = async () => (await asA.page(`/vendor.php?id=${vendor}`)).body;
  expect(text(await page(), "vendorBalance")).toBe("£10.00 owed. £5.00 of credit to use");
  expect(await page()).toContain('<option value="Zelle">');

  // What was paid too much is used on another bill, with a credit note
  await act(asA, waiting, "approve");
  await refused(asA, "vendorBills/applyCredit", { vendorPayments_id: run.vendorPayments_id, bills: JSON.stringify([{ bill: waiting, amount: "6" }]) }, /Only £5.00 of the credit is left/);
  expect(await ok(asA, "vendorBills/applyCredit", { vendorPayments_id: run.vendorPayments_id, bills: JSON.stringify([{ bill: waiting, amount: "5" }]) })).toEqual({ unapplied: 0 });
  const credit = await ok(asA, "vendorBills/credit", { vendors_id: vendor, date: TODAY, amount: "7", reference: "CN-1" });
  await refused(asA, "vendorBills/applyCredit", { vendorPayments_id: credit.vendorPayments_id, bills: JSON.stringify([{ bill: other, amount: "5" }]) }, /someone else/);
  await ok(asA, "vendorBills/applyCredit", { vendorPayments_id: credit.vendorPayments_id, bills: JSON.stringify([{ bill: waiting, amount: "5" }]) });
  expect(statusOf(waiting)).toBe("paid");

  // Voiding the payment run puts back what was owed on everything it paid
  await refused(asA, "vendorBills/voidPayment", { vendorPayments_id: run.vendorPayments_id, reason: "" }, /Say why/);
  await ok(asA, "vendorBills/voidPayment", { vendorPayments_id: run.vendorPayments_id, reason: "Check was lost" });
  await refused(asA, "vendorBills/voidPayment", { vendorPayments_id: run.vendorPayments_id, reason: "Again" }, /already been voided/);
  expect([statusOf(one), statusOf(two), statusOf(waiting)]).toEqual(["partPaid", "approved", "partPaid"]);
  expect(text(await page(), "vendorBalance")).toBe("£115.00 owed. £2.00 of credit to use");

  const payments = await exported(asA, `type=payments&vendor=${vendor}`);
  expect(payments.map((payment) => [payment.Type, payment.Amount, payment["Not used yet"], payment.Method, payment["Why it was voided"]])).toEqual([["Credit", "7.00", "2.00", "", ""], ["Payment", "113.00", "0.00", "Zelle", "Check was lost"], ["Payment", "40.00", "0.00", "Check", ""]]);
  const bills = await exported(asA, `type=bills&vendor=${vendor}&status=open`);
  expect(bills.map((bill) => [bill.Expenses, bill.Status, bill.Total, bill.Paid, bill.Owed])).toEqual([["Tolls", "Part paid", "10.00", "5.00", "5.00"], ["Fuel", "Approved", "50.00", "0.00", "50.00"], ["Trucking", "Part paid", "100.00", "40.00", "60.00"]]);
  // Nothing in it can run as a formula
  dbQuery("UPDATE vendorBills SET vendorBills_note = '=1+1' WHERE vendorBills_id = ?", [two]);
  expect((await exported(asA, `type=bills&vendor=${vendor}&q=${encodeURIComponent(row(two).vendorBills_number)}`)).map((bill) => bill.Note)).toEqual(["'=1+1"]);

  // Paperwork that's missing is a warning, unless the business stops payments for it
  await settings(asA, { vendorPaperwork: "true", vendorPaperworkRequired: "w9" });
  expect((await pay(asA, "1", [{ bill: two, amount: "1" }])).warnings).toEqual(["W-9 missing"]);
  const last = (await enter(asA, "9", [{ description: "Tips" }], from)).vendorBills_id;
  expect((await act(asA, last, "approve")).warnings).toEqual(["W-9 missing"]);
  await settings(asA, { billsBlockPaperwork: "true" });
  await refused(asA, "vendorBills/pay", attempt("1", [{ bill: two, amount: "1" }]), /can't be paid until .*W-9 missing/);
  dbQuery("UPDATE vendors SET vendors_deleted = 1 WHERE vendors_id = ?", [vendor]);
});

test("expenses on approved bills are project costs, and purchase orders aren't counted twice", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-05-01 09:00:00", end: "2036-05-02 18:00:00" });
  const costs = async () => {
    const { costs } = (await ok(asA, "projects/data", { id: project })).FINANCIALS;
    return Number(costs.amount);
  };
  // A line on the project that costs £40, bought on a purchase order
  await ok(asA, "projects/newPayment", { formData: Object.entries({ projects_id: project, payments_type: 3, payments_amount: "60", payments_cost: "40", payments_quantity: 1, payments_date: "2036-05-01", payments_supplier: VENDOR, payments_comment: "Rented lights" }).map(([name, value]) => ({ name, value: String(value) })) });
  const [{ payment }] = dbQuery<Row>("SELECT payments_id payment FROM payments WHERE projects_id = ?", [project]);
  expect(await costs()).toBe(4000);
  const { purchaseOrders } = await ok(asA, "purchaseOrders/createFromLines", { projects_id: project, sources: JSON.stringify([`payment:${payment}`]) });
  const id = purchaseOrders[0].purchaseOrders_id as number;
  await ok(asA, "purchaseOrders/status", { purchaseOrders_id: id, status: "issued" });
  await receive(asA, id, 1);

  // With £12 of tax over £120: the purchase order's £44 is on the project already, and so is what's marked as being
  const lines = [{ purchaseOrder: id, amount: "40" }, { description: "Truck repair", project, amount: "50" }, { description: "Fuel", project, addsCost: false, amount: "20" }, { description: "Office", amount: "10" }];
  const bill = (await enter(asA, "132", lines, { tax: "12", payeeName: VENDOR })).vendorBills_id;
  expect(await costs()).toBe(4000); // Not until it's approved
  await act(asA, bill, "approve");
  expect(await costs()).toBe(9500);
  await pay(asA, "66", [{ bill, amount: "66" }]);
  const finance = (await asA.page(`/project/?id=${project}`)).body;
  expect(finance).toMatch(/id="purchaseBillCosts">£55.00</);
  expect(finance.split('id="purchaseBilled"')[1].split("</div>")[0].replace(/<[^>]+>/g, "")).toContain("Purchase orders come to £40.00. Vendors have billed £121.00 and been paid £60.50.");
  expect((await asA.page(`/vendorBills.php?project=${project}`)).body).toContain(`data-bill="${bill}"`);
  // Disputing it doesn't take it off, as it was approved, but voiding it does
  await act(asA, bill, "dispute", "Late");
  expect(await costs()).toBe(9500);
  await act(asA, bill, "resolve");
  expect(statusOf(bill)).toBe("partPaid");
  const [{ paid }] = dbQuery<Row>("SELECT vendorPayments_id paid FROM vendorPaymentAllocations WHERE vendorBills_id = ?", [bill]);
  await ok(asA, "vendorBills/voidPayment", { vendorPayments_id: paid, reason: "Wrong" });
  await act(asA, bill, "void", "Wrong");
  expect(await costs()).toBe(4000);
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [project]);
});

test("payables are aged by due date", async ({ asA }) => {
  const page = async () => (await asA.page("/payables.php")).body;
  const amount = (body: string, id: string) => Math.round(Number(text(body, id).replace(/[^\d.-]/g, "")) * 100);
  const before = await page();
  const payeeName = "Aged Vendor";
  const due = (days: number, value: string) => enter(asA, value, [{ description: `Due ${days}` }], { payeeName, date: "2026-01-02", dueDate: day(days) });
  for (const [days, value] of [[20, "1"], [5, "2"], [0, "4"], [-1, "8"], [-30, "16"], [-31, "32"], [-60, "64"], [-61, "128"], [-90, "256"], [-91, "512"]] as [number, string][]) await due(days, value);
  const { vendorBills_id: disputed } = await due(1, "1024");
  await act(asA, disputed, "dispute", "Not ours");
  await enter(asA, "2048", [], { payeeName, submit: "" }); // Nothing is owed on a draft
  const after = await page();
  const cells = after.split(`data-payee="name:${payeeName.toLowerCase()}"`)[1].split("</tr>")[0];
  expect([...cells.matchAll(/data-label="([^"]+)">(?:<b>)?£?([\d,.]*)/g)].map((m) => [m[1], m[2]])).toEqual([["Current", "1,031.00"], ["1–30 days", "24.00"], ["31–60 days", "96.00"], ["61–90 days", "384.00"], ["Over 90 days", "512.00"], ["Total", "2,047.00"], ["Credit", ""]]);
  const added = (id: string) => amount(after, id) - amount(before, id);
  expect([added("payables_total"), added("payables_older"), added("payables_week"), added("payables_month")]).toEqual([204700, 101600, 102200, 102300]);
  const listed = async (due: string) => [...(await asA.page(`/vendorBills.php?due=${due}&q=Aged`)).body.matchAll(/data-bill="(\d+)"/g)].length;
  expect([await listed("overdue"), await listed("week"), await listed("later")]).toEqual([7, 3, 1]);
});

test("a purchase order can close by itself when it's received, billed and paid", async ({ asA }) => {
  const paid = async (id: number) => pay(asA, "50", [{ bill: await approved(asA, "50", [{ purchaseOrder: id }]), amount: "50" }]);
  const manual = await order(asA, 5, 5, 10);
  await paid(manual);
  expect(orderStatus(manual)).toBe("received");
  expect((await asA.page(`/purchaseOrder.php?id=${manual}`)).body).toContain('id="poOfferClose"');

  await settings(asA, { poAutoClose: "true" });
  const unfinished = await order(asA, 10, 5, 10);
  await paid(unfinished);
  expect(orderStatus(unfinished)).toBe("partReceived"); // Billed and paid, but not all here
  const id = await order(asA, 5, 5, 10);
  await pay(asA, "30", [{ bill: await approved(asA, "30", [{ purchaseOrder: id }]), amount: "30" }]);
  expect(orderStatus(id)).toBe("received"); // £20 still to be billed
  await pay(asA, "20", [{ bill: await approved(asA, "20", [{ purchaseOrder: id }]), amount: "20" }]);
  expect(orderStatus(id)).toBe("closed");
  // One that was paid before it came closes when it does
  const early = await order(asA, 5, 0, 10);
  await paid(early);
  expect(orderStatus(early)).toBe("issued");
  await receive(asA, early, 5);
  expect(orderStatus(early)).toBe("closed");
});

test("an invoice noted before there were bills keeps its place on its purchase order", async ({ asA, tenants: { a } }) => {
  // As the migration leaves it: awaiting approval, with one line for the whole of it
  expect(await card(asA, a.subrentalOrderId)).toBe("Matches Billed £20.00 of £20.00 received.");
  const page = (await asA.page(`/vendorBill.php?id=${a.vendorBillId}`)).body;
  expect(page).toContain("Awaiting approval");
  expect(page).toContain(`${a.marker} invoice note`);
});

test("entering, approving and paying bills through the pages", async ({ asA, browser, tenants: { a } }) => {
  const vendor = `Page Vendor ${Date.now()}`;
  const id = await order(asA, 8, 8, 10, { purchaseOrders_payeeName: vendor });
  await ok(asA, "purchaseOrders/edit", { purchaseOrders_id: id, purchaseOrders_taxRate: "10", purchaseOrders_shipping: "5" });
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    await cacheCdn(page);
    await login(page, a.users.full.email, a.password);
    await page.goto(`/purchaseOrder.php?id=${id}`);
    await page.locator("#poAddBill").click();
    // Filled in from what came
    await expect(page.locator("#billAmount")).toHaveValue("93.00");
    await expect(page.locator("#billTax")).toHaveValue("8.00");
    await page.locator("#billNumberInput").fill("PAGE-1");
    await page.locator("#billSubmit").click();
    await expect(page.locator("#billStatus")).toHaveText("Awaiting approval");
    await expect(page.locator("#billMatch")).toContainText("Matches");
    await page.locator("[data-action=approve]").click();
    await expect(page.locator("#billStatus")).toHaveText("Approved");

    // A second, that isn't for a purchase order, on more than one line
    await page.goto("/vendorBill.php");
    await page.locator("#billPayeeKind").selectOption("name");
    await page.locator("#billName").fill(vendor);
    await page.locator("#billNumberInput").fill("PAGE-2");
    await page.locator("#billAmount").fill("30");
    await expect(page.locator("#billLines .billLine")).toHaveCount(1);
    await page.locator("#billLines .billRemove").click();
    for (const [description, amount] of [["Delivery", "10"], ["Setup", "15"]]) {
      await page.locator("#billAddExpense").click();
      await page.locator("#billLines .billLine").last().locator("[data-field=description]").fill(description);
      await page.locator("#billLines .billLine").last().locator("[data-field=amount]").fill(amount);
    }
    await expect(page.locator("#billLeft")).toHaveText("£5.00 of the bill isn't on a line yet.");
    await page.locator("#billShipping").fill("5");
    await expect(page.locator("#billLeft")).toHaveText("");
    await page.locator("#billSubmit").click();
    await page.locator("[data-action=approve]").click();
    await expect(page.locator("#billStatus")).toHaveText("Approved");

    // Both on one payment
    await page.goto(`/vendorBills.php?q=${encodeURIComponent(vendor)}`);
    for (const tick of await page.locator(".vendorBillTick").all()) await tick.check();
    await page.locator("#payTicked").click();
    await expect(page.locator("#vendorPayAmount")).toHaveValue("123.00");
    await page.locator("#vendorPayAmount").fill("125");
    await expect(page.locator("#vendorPayLeft")).toContainText("£2.00 isn't for any of these bills");
    await page.locator("#vendorPayMethod").fill("ACH");
    await Promise.all([page.waitForEvent("load"), page.locator("#vendorPayForm [type=submit]").click()]);
    await expect(page.locator("#vendorBillsTable")).toContainText("Paid");
    await expect(page.locator(".vendorBillTick")).toHaveCount(0);

    // And voided
    await page.goto("/vendorBills.php?view=payments");
    await page.locator("tr", { hasText: vendor }).getByRole("button", { name: /Void/ }).click();
    await page.locator(".bootbox-input-text").fill("Wrong account");
    await Promise.all([page.waitForEvent("load"), page.locator(".bootbox-accept").click()]);
    await expect(page.locator("tr", { hasText: vendor })).toContainText("Wrong account");
  } finally {
    await context.close();
  }
});
