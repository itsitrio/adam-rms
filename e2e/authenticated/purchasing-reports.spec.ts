import { cacheCdn } from "../cdn";
import { generate, storeFiles } from "../documents";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { assign, expectFinances, newAsset, newProject, pipelineStatus } from "../projects";
import { dbQuery, expect, formData, newSession, type Params, type Session, seedTenants, succeeded, test, type Tenant } from "../tenants";

/**
 * What purchasing says of itself: budget vs actual (src/common/libs/bCMS/projectBudget.php), vendor spend and 1099 candidates
 * (reports/purchasing.php), the accounting export (reports/accounting.php), the dashboard's widgets, and duplicating and
 * making templates of purchase orders (bCMS/purchaseOrderTemplates.php). Amounts are in pence unless they're in a file.
 */

type Row = Record<string, any>;
const TODAY = new Date().toISOString().slice(0, 10);

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 400)}`).toMatchObject({ result: true });
  return response.json.response;
}
async function refused(session: Session, endpoint: string, params: Params, message: RegExp) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(succeeded(response), response.body.slice(0, 300)).toBe(false);
  expect(response.json?.error.message, response.body.slice(0, 300)).toMatch(message);
}
function parseCsv(body: string) {
  return body.replace(/^\uFEFF/, "").trim().split(/\r?\n/).map((line) => [...line.matchAll(/(?:^|,)(?:"((?:[^"]|"")*)"|([^,]*))/g)].map((m) => (m[1] ?? m[2]).replace(/""/g, '"')));
}
/** A report's file as tables: the rows under the header that starts with `first`, by column */
async function report(session: Session, query: string, first: string): Promise<Record<string, string>[]> {
  const response = await session.page(`/reports/report.php?report=${query}&format=csv`);
  const rows = parseCsv(response.body);
  const start = rows.findIndex((cells) => cells[0] === first);
  expect(start, `${first} in ${response.body.slice(0, 600)}`).toBeGreaterThan(-1);
  const end = rows.findIndex((cells, i) => i > start && cells.every((cell) => cell === ""));
  return rows.slice(start + 1, end === -1 ? undefined : end).map((cells) => Object.fromEntries(rows[start].map((name, i) => [name, cells[i]])));
}
const lines = (id: number) => dbQuery<Row>("SELECT * FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL ORDER BY purchaseOrderLines_order", [id]);
const purchaseOrder = (id: number) => dbQuery<Row>("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0];
/** An issued purchase order with one line, all of it received unless `came` says how many */
async function order(session: Session, type: string, payee: Params, quantity: number, rate: number, fields: Params = {}, came = quantity) {
  const { purchaseOrders_id: id } = await ok(session, "purchaseOrders/new", { purchaseOrders_type: type, ...payee, ...fields });
  await ok(session, "purchaseOrders/lines", { purchaseOrders_id: id, lines: JSON.stringify([{ description: `${type} line`, quantity: String(quantity), timeQuantity: "1", rate: String(rate) }]) });
  await ok(session, "purchaseOrders/status", { purchaseOrders_id: id, status: "issued" });
  if (came) await ok(session, "purchaseOrders/receive", { purchaseOrders_id: id, date: TODAY, lines: JSON.stringify([{ line: lines(id)[0].purchaseOrderLines_id, quantity: String(came), timeQuantity: "1" }]) });
  return id as number;
}
let serial = 0;
async function bill(session: Session, payee: Params, date: string, amount: number, billLines: Params[], fields: Params = {}) {
  const { vendorBills_id: id } = await ok(session, "vendorBills/save", { ...payee, number: `PR-${Date.now()}-${++serial}`, date, amount: String(amount), lines: JSON.stringify(billLines), submit: "1", ...fields });
  await ok(session, "vendorBills/status", { vendorBills_id: id, action: "approve", reason: "" });
  return id as number;
}
const pay = (session: Session, date: string, amount: number, bills: Params[], more: Params = {}) => ok(session, "vendorBills/pay", { date, amount: String(amount), method: "Check", reference: "1001", bills: JSON.stringify(bills), ...more });
const billNumber = (id: number) => dbQuery<Row>("SELECT vendorBills_number n FROM vendorBills WHERE vendorBills_id = ?", [id])[0].n;
const payment = (session: Session, id: number, fields: Params) => ok(session, "projects/newPayment", { formData: formData({ projects_id: id, payments_quantity: 1, payments_supplier: "", payments_date: "2035-03-05", payments_comment: "", ...fields }) });

let made: number[] = []; // The projects
let restore: () => void;
test.beforeAll(() => { restore = storeFiles(); });
test.afterAll(() => restore());
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE instances_id = ? AND vendorBills_id NOT IN (?, ?)", [a.instanceId, a.vendorBillId, a.approvedBillId]);
  dbQuery("UPDATE vendorPayments SET vendorPayments_deleted = 1 WHERE instances_id = ? AND vendorPayments_id != ?", [a.instanceId, a.vendorCreditId]);
  for (const id of made) dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [id]);
  made = [];
  dbQuery("UPDATE purchaseOrderTemplates SET purchaseOrderTemplates_deleted = 1 WHERE instances_id = ? AND purchaseOrderTemplates_id != ?", [a.instanceId, a.purchaseOrderTemplateId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL, instances_config_financialYearStart = 1 WHERE instances_id = ?", [a.instanceId]);
});

const VENDOR = { payeeName: "Report Person" };
const ORDER_VENDOR = { purchaseOrders_payeeName: "Report Person" };

/**
 * A project for March 2035 that is quoted, accepted, bought for and part invoiced:
 *   An asset £30, 10 hours of crew £300 (cost £200), a sale £50 (cost £20) and a subrental £100 (cost £60) = £480, costing £280
 *   After the quote was accepted: a sale £25 (cost £10), 12 hours worked (£240), a £15 expense
 */
async function scenario(asA: Session, a: Tenant) {
  const id = await newProject(asA, a, a.users.full.id, { start: "2035-03-01 09:00:00", end: "2035-03-03 18:00:00" });
  made.push(id);
  await ok(asA, "projects/changeClient", { projects_id: id, clients_id: a.clientId });
  await ok(asA, "projects/changeStatus", { projects_id: id, projectsStatuses_id: pipelineStatus(a, "WON") });
  expect((await assign(asA, a, id, await newAsset(asA, a))).json).toMatchObject({ result: true });
  const [crew] = (await ok(asA, "projects/crew/assign", {
    formData: formData({ projects_id: id, crewAssignments_role: "Stagehand", crewAssignments_comment: "", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_cost: "20", crewAssignments_price: "30" }), users: ["Report Person"],
  })).crewAssignments;
  await payment(asA, id, { payments_type: 2, payments_amount: "50", payments_cost: "20", payments_comment: "Tape" });
  await payment(asA, id, { payments_type: 3, payments_amount: "100", payments_cost: "60", payments_comment: "Lift" });
  const lift = dbQuery<Row>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [id])[0].id;
  const quote = await generate(asA, id, "quote");
  await ok(asA, "projects/documents/setStatus", { documents_id: quote.id, status: "accepted", date: "2035-01-02", name: "Client Person" });
  await payment(asA, id, { payments_type: 2, payments_amount: "25", payments_cost: "10", payments_comment: "Gels" });

  const from = async (source: string) => {
    const { purchaseOrders } = await ok(asA, "purchaseOrders/createFromLines", { projects_id: id, sources: JSON.stringify([source]), payee: "Report Person" });
    await ok(asA, "purchaseOrders/status", { purchaseOrders_id: purchaseOrders[0].purchaseOrders_id, status: "issued" });
    return purchaseOrders[0].purchaseOrders_id as number;
  };
  const labor = await from(`crew:${crew}`);
  await from(`payment:${lift}`);
  await ok(asA, "purchaseOrders/receive", { purchaseOrders_id: labor, date: TODAY, lines: "[]", crew: JSON.stringify([{ source: `crew:${crew}`, time: "12", update: "cost" }]) });
  await order(asA, "goods", ORDER_VENDOR, 10, 3, { projects_id: id }, 4);
  return { id, quote, labor };
}

test("budget vs actual says what was planned, ordered, received, billed, paid and spent, each once", async ({ asA, asLimitedA, tenants: { a } }) => {
  test.slow();
  const { id, quote, labor } = await scenario(asA, a);
  const laborBill = await bill(asA, VENDOR, TODAY, 240, [{ purchaseOrder: labor }]);
  await pay(asA, TODAY, 100, [{ bill: laborBill, amount: "100" }]);
  const expense = await bill(asA, VENDOR, TODAY, 15, [{ description: "Parking", amount: "15", project: id, addsCost: "1" }]);
  const invoice = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=50");
  await payment(asA, id, { payments_type: 1, payments_amount: "100", documents_id: invoice.id });

  const body = (await asA.page(`/project/?id=${id}`)).body;
  const card = body.slice(body.indexOf('id="projectBudget"'), body.indexOf('id="budgetNotes"') + 600);
  const area = (key: string) => {
    const html = card.split(`data-area="${key}"`)[1].split("</tr>")[0];
    return Object.fromEntries([...html.matchAll(/data-figure="(\w+)" data-amount="(-?\d+)"/g)].map(([, figure, amount]) => [figure, Number(amount)]));
  };
  expect(area("labor")).toEqual({ planned: 20000, committed: 20000, received: 24000, billed: 24000, paid: 10000, actual: 24000, variance: 4000 });
  expect(area("subrental")).toEqual({ planned: 6000, committed: 6000, received: 0, billed: 0, paid: 0, actual: 6000, variance: 0 });
  // The project's own sales lines cost £30. The £12 of goods that came for the project may be the same ones, so aren't added
  expect(area("sales")).toEqual({ planned: 2000, committed: 3000, received: 1200, billed: 0, paid: 0, actual: 3000, variance: 1000 });
  expect(area("other")).toEqual({ planned: 0, committed: 0, received: 0, billed: 1500, paid: 0, actual: 1500, variance: 1500 });
  const total = { planned: 28000, committed: 29000, received: 25200, billed: 25500, paid: 10000, actual: 34500, variance: 6500 };
  expect(area("total")).toEqual(total);
  const revenue = Object.fromEntries([...card.split('id="budgetRevenue"')[1].matchAll(/data-figure="(\w+)" data-amount="(-?\d+)"/g)].map(([, figure, amount]) => [figure, Number(amount)]));
  expect(revenue).toEqual({ contract: 48000, now: 50500, invoiced: 25250, received: 10000, plannedMargin: 20000, actualMargin: 16000 });
  expect(card).toContain('id="budgetOver"');
  expect(card).toMatch(/expected to be when [^<]*Q[^<]* was made/);

  // The project's own totals say the same
  await expectFinances(asA, a, id, { subTotal: 3000, discounts: 0, total: 3000, received: 10000, sales: 7500, subHire: 10000, staff: 30000, grandTotal: 40500, value: expect.any(Number) as never, mass: expect.any(Number) as never });
  expect(Number((await ok(asA, "projects/data", { id })).FINANCIALS.costs.amount)).toBe(total.actual);
  const billed = dbQuery<Row>("SELECT CAST(SUM(vendorBillLines_total) AS SIGNED) n FROM vendorBillLines WHERE vendorBills_id IN (?, ?)", [laborBill, expense])[0].n;
  expect(Number(billed)).toBe(total.billed);

  // The report has the same, alone and among others, and only for those it is asked for
  const [project] = await report(asA, `budget-vs-actual&project=${id}`, "Project");
  expect(project).toMatchObject({ Planned: "280.00", Committed: "290.00", Received: "252.00", Billed: "255.00", Paid: "100.00", Actual: "345.00", Variance: "65.00", Flag: "Over plan" });
  const month = "budget-vs-actual&period=custom&start=2035-03-01&end=2035-03-31";
  const count = async (query: string) => (await asA.page(`/reports/report.php?report=${query}`)).body.split("Costs by project")[1].split(`/project/?id=${id}"`).length - 1;
  for (const [query, shown] of [[month, 2], [`${month}&client=${a.clientId}&manager=${a.users.full.id}`, 2], [`${month}&status=${a.projectStatusIds.first}`, 0], [`${month}&status=all`, 2], [month.replace("end=2035-03-31", "end=2035-03-02"), 0]] as [string, number][])
    expect(await count(query), query).toBe(shown);

  // A higher threshold takes the flag away
  await ok(asA, "instances/editInstanceDocuments", { budgetAlertPercent: "60" });
  const [relaxed] = await report(asA, `budget-vs-actual&project=${id}`, "Project");
  expect(relaxed.Flag).toBe("");

  // A project's plan stays as it was accepted, and a quote from before plans were kept says so
  dbQuery("UPDATE documents SET documents_costs = NULL WHERE documents_id = ?", [quote.id]);
  const [old] = await report(asA, `budget-vs-actual&project=${id}`, "Project");
  expect(old).toMatchObject({ Planned: "290.00", Actual: "345.00" });
  expect((await asLimitedA.page(`/project/?id=${id}`)).body).not.toContain('id="projectBudget"');
});

/** A won project for the client that ends on March 3, 2033 */
async function won(asA: Session, a: Tenant) {
  const id = await newProject(asA, a, a.users.full.id, { start: "2033-03-01 09:00:00", end: "2033-03-03 18:00:00" });
  made.push(id);
  await ok(asA, "projects/changeStatus", { projects_id: id, projectsStatuses_id: pipelineStatus(a, "WON") });
  return id;
}
const MARCH = "period=custom&start=2033-03-01&end=2033-03-31";
/** Each line of the profit and loss account for that month */
const profitAndLoss = async (session: Session) => Object.fromEntries(parseCsv((await session.page(`/reports/report.php?report=profit-and-loss&${MARCH}&format=csv`)).body).map(([line, amount]) => [line, amount]));

test("a vendor's credit lowers what the projects on its bill cost, everywhere", async ({ asA, tenants: { a } }) => {
  test.slow();
  const [one, two] = [await won(asA, a), await won(asA, a)];
  await payment(asA, one, { payments_type: 3, payments_amount: "100", payments_cost: "60", payments_comment: "Lift" });
  const lift = dbQuery<Row>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [one])[0].id;
  const { purchaseOrders } = await ok(asA, "purchaseOrders/createFromLines", { projects_id: one, sources: JSON.stringify([`payment:${lift}`]), payee: "Report Person" });
  const hire = purchaseOrders[0].purchaseOrders_id;
  await ok(asA, "purchaseOrders/status", { purchaseOrders_id: hire, status: "issued" });
  const shared = await bill(asA, VENDOR, TODAY, 100, [{ purchaseOrder: hire, amount: "60" }, { description: "Fuel", amount: "40", project: two }]);
  const credit = async (amount: number, on: number) => {
    const { vendorPayments_id: id } = await ok(asA, "vendorBills/credit", { ...VENDOR, date: TODAY, amount: String(amount), reference: `CR-${on}` });
    await ok(asA, "vendorBills/applyCredit", { vendorPayments_id: id, date: TODAY, bills: JSON.stringify([{ bill: on, amount: String(amount) }]) });
    return id as number;
  };
  /** What each project cost, from its budget by area, its report, its Finance tab and the profitability report, and both from the profit and loss */
  const costs = async () => {
    const found: Record<string, unknown> = {};
    for (const [name, id] of [["one", one], ["two", two]] as const) {
      const card = (await asA.page(`/project/?id=${id}`)).body.split('id="budgetCosts"')[1];
      const [subrental, other, total] = ["subrental", "other", "total"].map((area) => Number(card.split(`data-area="${area}"`)[1].match(/data-figure="actual" data-amount="(-?\d+)"/)![1]));
      const [{ Actual }] = await report(asA, `budget-vs-actual&project=${id}`, "Project");
      expect(Math.round(Number(Actual) * 100)).toBe(total);
      found[name] = { subrental, other, lines: Number((await ok(asA, "projects/data", { id })).FINANCIALS.costs.amount) };
    }
    const profits = await report(asA, `project-profitability&${MARCH}`, "Project");
    found.profitability = profits.find((row) => row.Project === "Total")!["Direct cost"];
    const pnl = await profitAndLoss(asA);
    found.pnl = pnl["Total direct costs"];
    found.credits = pnl["Less credits from vendors"];
    return found;
  };
  // A credit that hasn't been used on a bill isn't for any project
  await ok(asA, "vendorBills/credit", { ...VENDOR, date: TODAY, amount: "9", reference: "CR-unused" });
  const before = { one: { subrental: 6000, other: 0, lines: 6000 }, two: { subrental: 0, other: 4000, lines: 4000 }, profitability: "100.00", pnl: "100.00", credits: undefined };
  expect(await costs()).toEqual(before);

  // £25.01 off £100.00 is shared out 60:40, to the last penny
  const used = await credit(25.01, shared);
  expect(await costs()).toEqual({ one: { subrental: 4499, other: 0, lines: 4499 }, two: { subrental: 0, other: 3000, lines: 3000 }, profitability: "74.99", pnl: "74.99", credits: "-25.01" });
  const names = Object.fromEntries(dbQuery<Row>("SELECT projects_id id, projects_name name FROM projects WHERE projects_id IN (?, ?)", [one, two]).map((project) => [project.id, project.name]));
  const file = parseCsv((await asA.page(`/reports/accounting.php?format=csv&period=custom&start=${TODAY}&end=${TODAY}&kind=vendorCredits`)).body);
  const exported = file.filter((cells) => cells[file[0].indexOf("Reference")] === `CR-${shared}`).map((cells) => [cells[file[0].indexOf("Project")], cells[file[0].indexOf("Applies to")], cells[file[0].indexOf("Amount")]]);
  expect(exported).toEqual([[names[one], billNumber(shared), "15.01"], [names[two], billNumber(shared), "10.00"]]);

  // Charged £20 too much and credited for it: the line never had that, so only the budget had gone up
  const extra = await bill(asA, VENDOR, TODAY, 20, [{ purchaseOrder: hire }]);
  expect((await costs()).one).toEqual({ subrental: 6499, other: 0, lines: 6000 });
  await credit(20, extra);
  expect((await costs()).one).toEqual({ subrental: 4499, other: 0, lines: 4499 });

  // What is on one of the project's lines already is credited all the same, and the area goes below nothing
  await credit(7, await bill(asA, VENDOR, TODAY, 30, [{ description: "On the lift line", amount: "30", project: one, addsCost: "0" }]));
  expect((await costs()).one).toEqual({ subrental: 4499, other: -700, lines: 3799 });

  // Voiding it puts the cost back
  await ok(asA, "vendorBills/voidPayment", { vendorPayments_id: used, reason: "Entered twice" });
  expect((await costs()).two).toEqual(before.two);
});

test("what was bought without a project is overheads, apart from what projects cost", async ({ asA, asLimitedA, playwright, tenants: { a } }) => {
  test.slow();
  const id = await won(asA, a);
  await payment(asA, id, { payments_type: 2, payments_amount: "100", payments_cost: "40", payments_comment: "Tape" });
  /** The figures of each row of the costs by area, and then by project */
  const budgets = async (more = "") => {
    const tables = [];
    for (const first of ["Cost area", "Project"]) tables.push(Object.fromEntries((await report(asA, `budget-vs-actual&${MARCH}${more}`, first)).map((row) => [row[first], [row.Planned, row.Committed, row.Received, row.Billed, row.Paid, row.Actual, row.Variance].join(" ")])));
    return tables;
  };
  await ok(asA, "projects/data", { id }); // Works out its figures, which the reports go by
  // With nothing to add, the report is as it was
  const [plain] = await budgets();
  expect(plain.Total).toBe("40.00 0.00 0.00 0.00 0.00 40.00 0.00");
  expect(Object.keys(plain)).not.toContain("Overheads (no project)");
  const before = await profitAndLoss(asA);
  expect(before["Total overheads"]).toBe("0.00");

  // £50 of paper is ordered in March, of which £30 has come and £35 is billed, with £5 of that credited. The bill is from April
  const paper = await order(asA, "goods", ORDER_VENDOR, 10, 5, { purchaseOrders_orderDate: "2033-03-10" }, 6);
  const paperBill = await bill(asA, VENDOR, "2033-04-02", 35, [{ purchaseOrder: paper }]);
  const { vendorPayments_id: credit } = await ok(asA, "vendorBills/credit", { ...VENDOR, date: TODAY, amount: "5", reference: "CR-paper" });
  await ok(asA, "vendorBills/applyCredit", { vendorPayments_id: credit, date: TODAY, bills: JSON.stringify([{ bill: paperBill, amount: "5" }]) });
  // An expense in March, one on a bill that's also for the project, one in April, and an order that was never issued
  await bill(asA, VENDOR, "2033-03-31", 30, [{ description: "Coffee", amount: "12" }, { description: "Fuel", amount: "18", project: id }]);
  await bill(asA, VENDOR, "2033-04-01", 99, [{ description: "Next month", amount: "99" }]);
  await ok(asA, "purchaseOrders/new", { purchaseOrders_type: "goods", ...ORDER_VENDOR, purchaseOrders_orderDate: "2033-03-10" });
  // Two cases at £200 that became assets: they're depreciated, so aren't an overhead of the profit and loss as well
  const cases = await order(asA, "goods", ORDER_VENDOR, 2, 200, { purchaseOrders_orderDate: "2033-03-11" }, 0);
  await ok(asA, "purchaseOrders/receive", { purchaseOrders_id: cases, date: TODAY, lines: JSON.stringify([{ line: lines(cases)[0].purchaseOrderLines_id, quantity: "2", timeQuantity: "1", assets: { type: a.assetTypeId, count: 1, together: false } }]) });

  const totals = { "Project costs": "40.00 0.00 0.00 18.00 0.00 58.00 18.00", "Overheads (no project)": " 450.00 430.00 47.00 5.00 442.00 ", Total: " 450.00 430.00 65.00 5.00 500.00 " };
  for (const table of await budgets()) expect(table).toMatchObject(totals);
  expect((await asA.page(`/reports/report.php?report=budget-vs-actual&${MARCH}`)).body).toContain("Overheads (no project)");
  // Some of the projects have only their own costs
  for (const table of await budgets(`&manager=${a.users.full.id}`)) expect(table.Total).toBe(totals["Project costs"]);

  const after = await profitAndLoss(asA);
  expect(after).toMatchObject({ "Total direct costs": "58.00", "Purchases with no project": "242.00", "Total overheads": "242.00" });
  const net = (figures: Record<string, string>) => Math.round((Number(figures["Net profit"]) + Number(figures.Depreciation)) * 100);
  expect(net(after)).toBe(net(before) - 1800 - 24200);
  const [category] = await report(asA, `expenses&${MARCH}`, "Category");
  expect(category).toMatchObject({ Category: "Purchases with no project", Expenses: "3", Amount: "242.00" });
  expect((await asLimitedA.page(`/reports/report.php?report=expenses&${MARCH}&format=csv`)).body).not.toContain("Report Person");
  const seeded = seedTenants();
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(context, seeded.b.users.full.email, seeded.password);
  for (const name of ["expenses", "budget-vs-actual", "profit-and-loss"]) expect((await asB.page(`/reports/report.php?report=${name}&${MARCH}&format=csv`)).body).not.toMatch(/^"?(Purchases with no project|Overheads \(no project\))"?,/m);
  await context.dispose();
});

test("vendor spend goes by the day of each payment, and 1099 candidates by what was paid for labor and services", async ({ asA, asLimitedA, playwright, seeded, tenants: { a } }) => {
  test.slow();
  const vendorId = (await ok(asA, "vendors/new", { vendors_name: `Spend vendor ${Date.now()}`, vendors_address: "1 Stage Way" })).vendors_id;
  const vendorName = dbQuery<Row>("SELECT vendors_name n FROM vendors WHERE vendors_id = ?", [vendorId])[0].n;
  const [vendor, typed, member] = [{ vendors_id: String(vendorId) }, { payeeName: "Typed Rigger" }, { payeeUser: String(a.users.full.id) }];
  const purchase = (payee: Params) => ("payeeName" in payee ? { purchaseOrders_payeeName: payee.payeeName } : "payeeUser" in payee ? { purchaseOrders_payeeUser: payee.payeeUser } : payee);

  // Labor and goods on one bill, paid in two parts either side of midnight on New Year's Eve
  const labor = await order(asA, "labor", purchase(vendor), 1, 600, { purchaseOrders_orderDate: "2019-06-01" });
  const goods = await order(asA, "goods", purchase(vendor), 1, 200, { purchaseOrders_orderDate: "2020-02-01" });
  const shared = await bill(asA, vendor, "2019-12-01", 800, [{ purchaseOrder: labor, amount: "600" }, { purchaseOrder: goods, amount: "200" }]);
  await pay(asA, "2019-12-31", 400, [{ bill: shared, amount: "400" }]);
  await pay(asA, "2020-01-01", 400, [{ bill: shared, amount: "400" }]);
  // Exactly the threshold, for a service and an expense, to a name; and a penny under, to a team member
  const service = await order(asA, "service", purchase(typed), 1, 500, { purchaseOrders_orderDate: "2020-03-01" });
  const typedBill = await bill(asA, typed, "2020-03-02", 600, [{ purchaseOrder: service, amount: "500" }, { description: "Mileage", amount: "100" }]);
  await pay(asA, "2020-03-03", 600, [{ bill: typedBill, amount: "600" }], { method: "Card" });
  const memberBill = await bill(asA, member, "2020-04-01", 599.99, [{ purchaseOrder: await order(asA, "labor", purchase(member), 1, 599.99, { purchaseOrders_orderDate: "2020-04-01" }) }]);
  await pay(asA, "2020-04-02", 599.99, [{ bill: memberBill, amount: "599.99" }]);

  const spend = async (year: string, name = vendorName) => (await report(asA, `vendor-spend&year=${year}`, "Paid to")).find((row) => row["Paid to"] === name);
  expect(await spend("2019")).toMatchObject({ "Total paid": "400.00", Labor: "300.00", Goods: "100.00", "Total billed": "800.00", "Purchase orders": "1", Kind: "Vendor" });
  expect(await spend("2020")).toMatchObject({ "Total paid": "400.00", Labor: "300.00", Goods: "100.00", "Total billed": "0.00", "Purchase orders": "1" });
  expect(await spend("2020", "Typed Rigger")).toMatchObject({ "Total paid": "600.00", Services: "500.00", "Not on a purchase order": "100.00", "Total billed": "600.00", Kind: "Name only" });
  expect(await spend("2021")).toBeUndefined();
  // A financial year that starts in April has only what was paid from then
  dbQuery("UPDATE instances SET instances_config_financialYearStart = 4 WHERE instances_id = ?", [a.instanceId]);
  expect(await spend("fy2019", "Typed Rigger")).toMatchObject({ "Total paid": "600.00" });
  expect(await spend("fy2020", "Typed Rigger")).toBeUndefined();
  expect(await spend("2020", "Typed Rigger")).toMatchObject({ "Total paid": "600.00" });

  const candidates = async (query: string) => report(asA, `1099-candidates&${query}`, "Paid to");
  const named = (rows: Row[]) => rows.map((row) => row["Paid to"]).filter((name) => name !== "Total");
  expect(named(await candidates("year=2020"))).toEqual(["Typed Rigger"]);
  expect(named(await candidates("year=2020&threshold=599.99"))).toHaveLength(2);
  expect(named(await candidates("year=2019&threshold=300.01"))).toEqual([]);
  // Without paperwork nothing is said of a W-9
  expect((await candidates("year=2020"))[0]).toMatchObject({ "Paid by card": "600.00", "Address on file": "No", Note: "Check what it was for" });
  expect(Object.keys((await candidates("year=2020"))[0])).not.toContain("W-9");
  await ok(asA, "instances/editInstanceDocuments", { vendorPaperwork: "1" });
  const w9 = async () => (await candidates("year=2019&threshold=300"))[0];
  expect(await w9()).toMatchObject({ "Paid to": vendorName, "Address on file": "Yes", "W-9": "Missing", "Tax ID": "Not on file" });
  const paperwork = (expires: string | null) => dbQuery("INSERT INTO vendorPaperwork (vendors_id, vendorPaperwork_type, vendorPaperwork_expires, vendorPaperwork_notes, vendorPaperwork_created) VALUES (?, 'w9', ?, 'TIN 12-3456789', NOW())", [vendorId, expires]);
  paperwork("2021-01-01");
  expect(await w9()).toMatchObject({ "W-9": "Expired" });
  paperwork(null);
  expect(await w9()).toMatchObject({ "W-9": "On file", "Tax ID": "On the W-9" });
  for (const format of ["", "&format=csv", "&format=print"]) expect((await asA.page(`/reports/report.php?report=1099-candidates&year=2019&threshold=300${format}`)).body).not.toContain("12-3456789");
  // Someone with the report but not paperwork isn't told
  const [{ actions }] = dbQuery<Row>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  try {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},FINANCE:REPORTS:VIEW`, a.positions.limited]);
    const [row] = await report(asLimitedA, "1099-candidates&year=2019&threshold=300", "Paid to");
    expect(row).toMatchObject({ "Paid to": vendorName });
    expect(row).not.toHaveProperty("W-9");
    // Nor does the report alone give the accounting export
    expect((await asLimitedA.page("/reports/accounting.php")).body).toContain("Page not found");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(context, seeded.b.users.full.email, seeded.password);
  for (const query of ["report=vendor-spend&year=2019", "report=1099-candidates&year=2019&threshold=1"]) expect((await asB.page(`/reports/report.php?${query}`)).body).not.toContain(vendorName);
  await context.dispose();
});

test("the report of who may need a 1099 follows the business's own settings", async ({ asA, asLimitedA, playwright, seeded, tenants: { a, b } }) => {
  const save = (session: Session, fields: Record<string, string>) => session.api("/api/instances/editInstance.php", { formData: formData(fields) });
  const set = async (session: Session, fields: Record<string, string>) => expect((await save(session, fields)).json, JSON.stringify(fields)).toMatchObject({ result: true });
  const stored = (id: number) => dbQuery<Row>("SELECT instances_config_vendorReportName name, instances_config_vendorReportThreshold threshold, instances_config_vendorReportTypes types, instances_config_vendorReportYearStart yearStart FROM instances WHERE instances_id = ?", [id])[0];
  const unset = { name: null, threshold: null, types: null, yearStart: 1 };
  const names = async (query: string) => (await report(asA, `1099-candidates&${query}`, "Paid to")).map((row) => row["Paid to"]).filter((name) => name !== "Total").sort();
  const title = async () => (await asA.page("/reports/report.php?report=1099-candidates&year=2017&format=csv")).body.replace(/^\uFEFF/, "").split(/\r?\n/)[0].replace(/"/g, "");
  const [{ region }] = dbQuery<Row>("SELECT instances_config_region region FROM instances WHERE instances_id = ?", [a.instanceId]);
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    // One payee for each type of purchase order, and one paid in February 2018, which is in the year from April 2017
    for (const [type, amount, date] of [["labor", 700, "2017-06-01"], ["service", 650, "2017-06-01"], ["subrental", 800, "2017-06-01"], ["goods", 900, "2017-06-01"], ["labor", 1000, "2018-02-01"]] as [string, number, string][]) {
      const name = date.startsWith("2018") ? "Later labor" : `Only ${type}`;
      const id = await order(asA, type, { purchaseOrders_payeeName: name }, 1, amount, { purchaseOrders_orderDate: date });
      await pay(asA, date, amount, [{ bill: await bill(asA, { payeeName: name }, date, amount, [{ purchaseOrder: id }]), amount: String(amount) }]);
    }

    // B's settings are its own
    const asB = await newSession(context, seeded.b.users.full.email, seeded.password);
    await set(asB, { instances_config_vendorReportName: "B's own report", instances_config_vendorReportThreshold: "1", instances_config_vendorReportTypes: "goods", instances_config_vendorReportYearStart: "4" });
    expect(stored(b.instanceId)).toEqual({ name: "B's own report", threshold: 100, types: "goods", yearStart: 4 });
    expect((await asB.page("/reports/report.php?report=1099-candidates")).body).toContain("B&#039;s own report");
    expect(stored(a.instanceId)).toEqual(unset);

    // Without any, it is as it was: at least 600 for labor and services in a calendar year
    const page = (await asA.page("/reports/report.php?report=1099-candidates&year=2017")).body;
    expect(page).toContain('id="reportThreshold" class="form-control form-control-sm mr-3 mb-2" style="width: 100px;" value="600.00"');
    expect(page).toMatch(/<option value="2017" selected>2017<\/option>/);
    expect(await names("year=2017")).toEqual(["Only labor", "Only service"]);
    expect(Object.keys((await report(asA, "1099-candidates&year=2017", "Paid to"))[0])).toEqual(["Paid to", "Kind", "Paid, to look at", "Address on file", "Labor", "Services", "Not on a purchase order", "Note", "Paid by card", "Subrentals (not counted)"]);
    for (const [key, name] of [["US", "1099 candidates"], ["DE", "Vendor payments report"]]) {
      dbQuery("UPDATE instances SET instances_config_region = ? WHERE instances_id = ?", [key, a.instanceId]);
      expect(await title(), key).toBe(name);
    }

    // The amount, which whoever runs it can still change
    await set(asA, { instances_config_vendorReportThreshold: "700" });
    expect(await names("year=2017")).toEqual(["Only labor"]);
    expect(await names("year=2017&threshold=650")).toEqual(["Only labor", "Only service"]);
    // The types that count
    await set(asA, { instances_config_vendorReportTypes: "goods,subrental" });
    expect(await names("year=2017")).toEqual(["Only goods", "Only subrental"]);
    expect((await report(asA, "1099-candidates&year=2017", "Paid to")).find((row) => row["Paid to"] === "Only goods")).toMatchObject({ "Paid, to look at": "900.00", Goods: "900.00", Subrentals: "0.00", "Labor (not counted)": "0.00", Note: "" });
    // The month its years start in
    await set(asA, { instances_config_vendorReportTypes: "labor", instances_config_vendorReportYearStart: "4" });
    expect(await names("year=2017")).toEqual(["Later labor", "Only labor"]);
    expect(await names("year=2018")).toEqual([]);
    expect((await asA.page("/reports/report.php?report=1099-candidates&year=2017")).body).toMatch(/<option value="2017" selected>Apr 2017 – Mar 2018<\/option>/);
    // The year that today is in is the one it opens on
    const now = new Date();
    const current = now.getUTCFullYear() - (now.getUTCMonth() < 3 ? 1 : 0);
    expect((await asA.page("/reports/report.php?report=1099-candidates")).body).toContain(`<option value="${current}" selected>`);
    // Its name, in the list of reports too
    await set(asA, { instances_config_vendorReportName: "  T4A <b>list</b> " });
    expect(await title()).toBe("T4A <b>list</b>");
    for (const url of ["/reports/", "/reports/report.php?report=1099-candidates", "/instances/configuration/finance.php"]) {
      const { body } = await asA.page(url);
      expect(body, url).toContain("T4A &lt;b&gt;list&lt;/b&gt;");
      expect(body, url).not.toContain("T4A <b>");
    }

    // What isn't valid, or isn't theirs to change, isn't saved
    const before = stored(a.instanceId);
    for (const bad of [{ instances_config_vendorReportName: "x".repeat(101) }, { instances_config_vendorReportThreshold: "lots" }, { instances_config_vendorReportThreshold: "-1" }, { instances_config_vendorReportTypes: "labor,rent" }, { instances_config_vendorReportTypes: "" }, { instances_config_vendorReportYearStart: "13" }, { instances_config_vendorReportYearStart: "" }] as Record<string, string>[])
      expect((await save(asA, bad)).json, JSON.stringify(bad)).toMatchObject({ result: false });
    expect(succeeded(await save(asLimitedA, { instances_config_vendorReportName: "Not allowed", instances_config_vendorReportThreshold: "5", instances_config_vendorReportTypes: "goods", instances_config_vendorReportYearStart: "7" }))).toBe(false);
    expect(stored(a.instanceId)).toEqual(before);
    // Left empty, the name and amount are the usual ones again
    await set(asA, { instances_config_vendorReportName: "", instances_config_vendorReportThreshold: "" });
    expect(stored(a.instanceId)).toMatchObject({ name: null, threshold: null });
  } finally {
    dbQuery("UPDATE instances SET instances_config_vendorReportName = NULL, instances_config_vendorReportThreshold = NULL, instances_config_vendorReportTypes = NULL, instances_config_vendorReportYearStart = 1 WHERE instances_id IN (?, ?)", [a.instanceId, b.instanceId]);
    dbQuery("UPDATE instances SET instances_config_region = ? WHERE instances_id = ?", [region, a.instanceId]);
    await context.dispose();
  }
});

test("the accounting export has a row for each line, that add up to each document", async ({ asA, asLimitedA, playwright, seeded, tenants: { a } }) => {
  test.slow();
  const { id, labor } = await scenario(asA, a);
  await ok(asA, "instances/editInstanceDocuments", { account_laborCost: "5010", account_equipmentRevenue: "4000", account_vendorDiscounts: "=1+1" });
  const billId = await bill(asA, VENDOR, TODAY, 260, [{ purchaseOrder: labor, amount: "240" }], { tax: "12", shipping: "8" });
  await pay(asA, TODAY, 105, [{ bill: billId, amount: "100", discount: "5" }], { note: "Part" });
  await ok(asA, "vendorBills/credit", { ...VENDOR, date: TODAY, amount: "7", reference: "CR-1" });
  const deposit = await generate(asA, id, "invoice", "&invoiceKind=deposit&invoiceAmount=60.00");
  await payment(asA, id, { payments_type: 1, payments_amount: "60", documents_id: deposit.id, payments_date: TODAY, payments_method: "Wire", payments_reference: `W-${id}` });
  const invoice = await generate(asA, id, "invoice", "&invoiceKind=full");

  const query = `/reports/accounting.php?format=csv&period=custom&start=${TODAY}&end=${TODAY}`;
  const file = parseCsv((await asA.page(query)).body);
  expect(file[0]).toEqual(["Type", "Document ID", "Document number", "Date", "Due date", "Name", "Description", "Category", "Account code", "Project", "Purchase order", "Method", "Reference", "Applies to", "Amount", "Currency"]);
  const rows = file.slice(1).map((cells) => Object.fromEntries(file[0].map((name, i) => [name, cells[i]])));
  const of = (type: string, more: Row = {}) => rows.filter((row) => row.Type === type && Object.entries(more).every(([key, value]) => row[key] === value));
  const sum = (some: Row[]) => some.reduce((total, row) => total + Math.round(Number(row.Amount) * 100), 0);
  for (const row of rows) {
    expect(row.Date).toBe(TODAY);
    expect(row.Amount).toMatch(/^-?\d+\.\d\d$/);
    expect(row.Currency).toBe("GBP");
  }
  const number = (documentId: number) => dbQuery<Row>("SELECT CONCAT(documents_prefix, documents_number) n FROM documents WHERE documents_id = ?", [documentId])[0].n;
  const client = `${a.marker} client`;
  expect(of("Invoice", { "Document number": number(deposit.id) })).toMatchObject([{ Category: "Client deposits", Amount: "60.00", Name: client }]);
  const invoiced = of("Invoice", { "Document number": number(invoice.id) });
  expect(sum(invoiced)).toBe(50500);
  expect(new Set(invoiced.map((row) => row["Document ID"])).size).toBe(1);
  expect(invoiced.find((row) => row["Account code"] === "4000")).toMatchObject({ Amount: "30.00" });
  expect(invoiced.map((row) => row.Category)).toEqual(expect.arrayContaining(["Labor revenue", "Sales revenue"]));
  expect(of("Client credit used", { "Applies to": number(invoice.id) })).toMatchObject([{ Amount: "60.00" }]);
  expect(of("Payment received", { Reference: `W-${id}` })).toMatchObject([{ Amount: "60.00", Method: "Wire", "Applies to": number(deposit.id), Name: client }]);
  const bills = of("Vendor bill", { "Document number": billNumber(billId) });
  expect(bills.map((row) => row.Amount)).toEqual(["240.00", "12.00", "8.00"]);
  expect(bills[0]).toMatchObject({ "Account code": "5010", "Purchase order": expect.stringMatching(/^LPO-/), Name: "Report Person" });
  expect(of("Vendor payment")).toMatchObject([{ Amount: "100.00", "Applies to": billNumber(billId), Reference: "1001" }, { Amount: "5.00", "Applies to": "" }]);
  // A spreadsheet doesn't work out what was typed
  expect(of("Vendor discount")).toMatchObject([{ Amount: "5.00", "Account code": expect.stringMatching(/^'=1\+1$/) }]);
  expect(of("Vendor credit")).toMatchObject([{ Amount: "7.00", Reference: "CR-1" }]);

  // One kind alone, and other businesses' and users'
  const only = parseCsv((await asA.page(`${query}&kind=vendorPayments`)).body).slice(1).map((cells) => cells[0]);
  expect(new Set(only)).toEqual(new Set(["Vendor payment", "Vendor discount"]));
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(context, seeded.b.users.full.email, seeded.password);
  expect(parseCsv((await asB.page(query)).body).slice(1).filter((cells) => cells.join().includes("Report Person") || cells.join().includes(client))).toEqual([]);
  await context.dispose();
  const [{ actions }] = dbQuery<Row>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  try {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},FINANCE:REPORTS:VIEW,VENDOR_BILLS:VIEW`, a.positions.limited]);
    for (const kind of ["", "&kind=invoices"]) for (const [type] of parseCsv((await asLimitedA.page(query + kind)).body).slice(1)) expect(type).toMatch(/^Vendor /);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
});

test("the dashboard counts what there is to do about purchase orders and bills", async ({ asA, asLimitedA, tenants: { a } }) => {
  const show = async (session: Session, widget: string) => {
    await ok(session, "account/widgetLayout", { layout: JSON.stringify([{ widget, width: "third" }]) });
    return (await session.page("/")).body.split(`id="${widget}"`)[1] ?? "";
  };
  const counts = async () => {
    const [orders, bills] = [await show(asA, "purchaseOrdersToDo"), await show(asA, "vendorBillsToDo")];
    const read = (html: string, attribute: string) => Object.fromEntries([...html.matchAll(new RegExp(`data-${attribute}="([^"]+)"([\\s\\S]*?)</a>`, "g"))].map(([, key, row]) => [key, [Number(row.match(/badge[^>]*>(\d+)</)![1]), Number(row.match(/data-amount="(\d+)"/)?.[1] ?? 0)]]));
    return { ...read(orders, "show"), ...read(bills, "query") } as Record<string, [number, number]>;
  };
  try {
    const before = await counts();
    expect(before).toMatchObject({ toReceive: [1, 0], toReturn: [1, 0], overdue: [0, 0], oldDrafts: [1, 0], "status=awaiting": [1, 2000] });
    const day = (days: number) => new Date(Date.now() + days * 86400000).toISOString().slice(0, 10);
    const waiting = await order(asA, "goods", ORDER_VENDOR, 10, 3, {}, 4); // £12 received and not billed
    const late = await order(asA, "subrental", ORDER_VENDOR, 1, 50);
    dbQuery("UPDATE purchaseOrderLines SET purchaseOrderLines_end = '2024-01-01 12:00:00' WHERE purchaseOrders_id = ?", [late]);
    await bill(asA, VENDOR, TODAY, 50, [{ purchaseOrder: late }], { dueDate: day(3) });
    const overdue = await bill(asA, VENDOR, "2024-01-01", 9, [{ description: "Tolls", amount: "9" }], { dueDate: "2024-01-05" });
    await pay(asA, TODAY, 4, [{ bill: overdue, amount: "4" }]);
    const after = await counts();
    const more = Object.fromEntries(Object.keys(before).map((key) => [key, [after[key][0] - before[key][0], after[key][1] - before[key][1]]]));
    expect(more).toEqual({ toReceive: [1, 0], toReturn: [1, 0], overdue: [1, 0], oldDrafts: [0, 0], "status=awaiting": [0, 0], "due=overdue": [1, 500], "due=week": [1, 5000], "view=unbilled": [1, 1200] });
    // The lists they link to have as many
    const list = (await asA.page("/purchaseOrders.php?show=toReceive")).body;
    for (const id of [waiting, a.subrentalOrderId]) expect(list).toContain(`/purchaseOrder.php?id=${id}`);
    expect((await asA.page("/purchaseOrders.php?show=oldDrafts")).body).toContain(`/purchaseOrder.php?id=${a.purchaseOrderId}`);
    await ok(asA, "instances/editInstanceDocuments", { poDraftDays: "365" });
    dbQuery("UPDATE purchaseOrders SET purchaseOrders_created = ? WHERE purchaseOrders_id = ?", [`${day(-100)} 12:00:00`, a.purchaseOrderId]);
    expect((await counts()).oldDrafts).toEqual([0, 0]);
    for (const widget of ["purchaseOrdersToDo", "vendorBillsToDo"]) expect(await show(asLimitedA, widget)).toBe("");
  } finally {
    seedTenants();
    dbQuery("DELETE FROM dashboardLayouts WHERE instances_id = ?", [a.instanceId]);
  }
});

test("a purchase order is duplicated without what became of it", async ({ asA, tenants: { a, b } }) => {
  const { id: project, labor } = await scenario(asA, a);
  await ok(asA, "purchaseOrders/edit", { purchaseOrders_id: labor, purchaseOrders_terms: "Net 15", purchaseOrders_vendorNotes: "Use the dock", purchaseOrders_internalNotes: "Secret", purchaseOrders_requiredDate: "2035-03-04", purchaseOrders_taxRate: "8" });
  await bill(asA, VENDOR, TODAY, 240, [{ purchaseOrder: labor }]);
  dbQuery("UPDATE purchaseOrderLines SET purchaseOrderLines_start = '2035-03-02 08:00:00' WHERE purchaseOrders_id = ? AND purchaseOrderLines_parent IS NULL", [labor]);

  const copy = await ok(asA, "purchaseOrders/duplicate", { purchaseOrders_id: labor });
  const [from, to] = [purchaseOrder(labor), purchaseOrder(copy.purchaseOrders_id)];
  expect(to.documents_id).not.toBe(from.documents_id);
  expect(to).toMatchObject({
    purchaseOrders_status: "draft", purchaseOrders_type: "labor", purchaseOrders_payeeName: from.purchaseOrders_payeeName, purchaseOrders_terms: "Net 15", purchaseOrders_vendorNotes: "Use the dock", purchaseOrders_taxRate: from.purchaseOrders_taxRate,
    purchaseOrders_internalNotes: null, purchaseOrders_requiredDate: null, purchaseOrders_orderDate: null, projects_id: null, purchaseOrders_revision: 1,
  });
  const same = ["purchaseOrderLines_quantity", "purchaseOrderLines_description", "purchaseOrderLines_rate", "purchaseOrderLines_timeQuantity", "purchaseOrderLines_unit"];
  const pick = (rows: Row[]) => rows.map((line) => same.map((field) => line[field]));
  expect(pick(lines(copy.purchaseOrders_id))).toEqual(pick(lines(labor)));
  expect(lines(copy.purchaseOrders_id)[0]).toMatchObject({ purchaseOrderLines_sourceType: null, purchaseOrderLines_sourceId: null, purchaseOrderLines_start: null });
  for (const line of lines(copy.purchaseOrders_id)) expect(Number(line.purchaseOrderLines_receivedQuantity)).toBe(0);
  for (const table of ["purchaseOrderReceipts", "vendorBillLines"]) expect(dbQuery(`SELECT 1 FROM ${table} WHERE purchaseOrders_id = ?`, [copy.purchaseOrders_id])).toEqual([]);

  // For a project, with every date moved by as much
  const moved = await ok(asA, "purchaseOrders/duplicate", { purchaseOrders_id: labor, projects_id: project, firstDate: "2035-04-02" });
  expect(moved.number).not.toBe(copy.number);
  expect(purchaseOrder(moved.purchaseOrders_id)).toMatchObject({ projects_id: project, purchaseOrders_requiredDate: "2035-04-04" });
  expect(lines(moved.purchaseOrders_id)[0].purchaseOrderLines_start).toBe("2035-04-02 08:00:00");
  // The project's line is still on the first one alone
  expect(dbQuery("SELECT purchaseOrders_id FROM purchaseOrderLines WHERE purchaseOrderLines_sourceType = 'crew' AND purchaseOrderLines_sourceId = ? AND purchaseOrderLines_deleted = 0", [lines(labor)[0].purchaseOrderLines_sourceId])).toEqual([{ purchaseOrders_id: labor }]);

  await refused(asA, "purchaseOrders/duplicate", { purchaseOrders_id: labor, projects_id: b.projectId }, /Project not found/);
  await refused(asA, "purchaseOrders/duplicate", { purchaseOrders_id: labor, firstDate: "soon" }, /isn't a date/);
  await refused(asA, "purchaseOrders/duplicate", { purchaseOrders_id: copy.purchaseOrders_id, firstDate: "2035-04-02" }, /no dates to move/);
});

test("a purchase order is saved as a template, used, renamed and deleted", async ({ page, tenants: { a }, seeded }) => {
  await cacheCdn(page);
  await login(page, seeded.a.users.full.email, seeded.password);
  await page.goto(`/purchaseOrder.php?id=${a.purchaseOrderId}`);
  await page.click("#poSaveTemplate");
  const name = `Weekly crew ${Date.now()}`;
  await page.fill("#poTemplateName", name);
  await page.click("#poTemplateForm button[type=submit]");
  await expect(page.locator("#poTemplateModal")).toBeHidden();

  await page.goto("/purchaseOrders.php");
  await page.click("#poTemplatesOpen");
  const item = page.locator(`#poTemplates [data-name="${name}"]`);
  await expect(item).toContainText(`${a.marker} payee`);
  await item.getByRole("button", { name: "Rename" }).click();
  await page.fill(".bootbox-input", `${name} renamed`);
  await Promise.all([page.waitForEvent("load"), page.click(".bootbox-accept")]);
  await page.click("#poTemplatesOpen");
  await page.locator(`#poTemplates [data-name="${name} renamed"]`).getByRole("link", { name: "Use" }).click();
  await expect(page.locator("#poLines [data-field=description]").first()).toHaveValue(`${a.marker} purchase order line`);
  await expect(page.locator("#purchaseOrders_terms")).toHaveValue("Net 30");
  // Nothing is made until it's saved
  await page.click("#poForm button[type=submit]");
  await page.waitForURL(/purchaseOrder\.php\?id=\d+/);
  const madeId = Number(new URL(page.url()).searchParams.get("id"));
  expect(purchaseOrder(madeId)).toMatchObject({ purchaseOrders_status: "draft", vendors_id: a.vendorId, purchaseOrders_terms: "Net 30", projects_id: null });
  expect(lines(madeId)).toMatchObject([{ purchaseOrderLines_description: `${a.marker} purchase order line`, purchaseOrderLines_rate: 4500, purchaseOrderLines_quantity: "2.000" }]);

  await page.goto("/purchaseOrders.php");
  await page.click("#poTemplatesOpen");
  await page.locator(`#poTemplates [data-name="${name} renamed"]`).getByRole("button", { name: "Delete" }).click();
  await Promise.all([page.waitForEvent("load"), page.click(".bootbox-accept")]);
  await expect(page.locator(`#poTemplates [data-name="${name} renamed"]`)).toHaveCount(0);
  expect(purchaseOrder(madeId).purchaseOrders_deleted).toBe(0);
});

test("a template keeps who it is for only if asked, and its name is its own", async ({ asA, tenants: { a } }) => {
  const save = (more: Params) => ok(asA, "purchaseOrders/newTemplate", { purchaseOrders_id: a.purchaseOrderId, ...more });
  const { purchaseOrderTemplates_id: id } = await save({ name: "For anyone" });
  const { body } = await asA.page(`/purchaseOrder.php?template=${id}`);
  expect(body).toContain(`${a.marker} purchase order line`);
  expect(body).not.toContain(`${a.marker} payee`);
  await refused(asA, "purchaseOrders/newTemplate", { purchaseOrders_id: a.purchaseOrderId, name: "for ANYONE" }, /already a template/);
  await refused(asA, "purchaseOrders/newTemplate", { purchaseOrders_id: a.purchaseOrderId, name: " " }, /name/);
  await refused(asA, "purchaseOrders/editTemplate", { purchaseOrderTemplates_id: a.purchaseOrderTemplateId, name: "For anyone" }, /already a template/);
  await ok(asA, "purchaseOrders/deleteTemplate", { purchaseOrderTemplates_id: id });
  expect((await asA.page(`/purchaseOrder.php?template=${id}`)).body).toContain("Page not found");
  await save({ name: "For anyone" });
});
