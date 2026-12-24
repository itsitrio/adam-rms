import { cacheCdn } from "../cdn";
import { generate, make, printed, printedPage, store, storeFiles } from "../documents";
import { login } from "../fixtures";
import { assign, documentSummary, expectFinances, newAsset, newProject, pipelineStatus } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Params, type Session, succeeded, type Tenant, test } from "../tenants";

/**
 * What invoices bill, deposits, and what has been paid on them (src/common/libs/Documents/invoices.php). The seeded asset
 * type costs £10.00 a day; the projects here are three days, so an asset is £30.00. Amounts are in pence.
 */

let restore: () => void;
test.beforeAll(() => { restore = storeFiles(); });
test.afterAll(() => restore());
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

let day = 0;
/** A project with `count` assets on it, each £30.00 */
async function project(session: Session, a: Tenant, count = 1, year = 2036) {
  const start = `${year}-${String(1 + Math.floor(day / 7)).padStart(2, "0")}-${String(1 + (day++ % 7) * 4).padStart(2, "0")}`;
  const id = await newProject(session, a, a.users.full.id, { start: `${start} 09:00:00`, end: `${start.slice(0, 8)}${String(Number(start.slice(8)) + 2).padStart(2, "0")} 18:00:00` });
  const assignments: number[] = [];
  for (let i = 0; i < count; i++) assignments.push(await addAsset(session, a, id));
  return { id, assignments };
}
async function addAsset(session: Session, a: Tenant, id: number) {
  const asset = await newAsset(session, a);
  expect((await assign(session, a, id, asset)).json).toMatchObject({ result: true });
  return dbQuery<{ id: number }>("SELECT MAX(assetsAssignments_id) id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ?", [id, asset])[0].id;
}
const ok = async (session: Session, endpoint: string, params: Params) => expect((await session.api(endpoint, params)).json, endpoint).toMatchObject({ result: true });
const newPayment = (session: Session, id: number, more: Params) =>
  session.api("/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_quantity: 1, payments_supplier: "", payments_date: "2037-01-01", payments_comment: "", ...more }) });
/** Adds a sales line. Returns its key in an invoice */
async function sale(session: Session, id: number, comment: string, amount: string, quantity = 1) {
  expect((await newPayment(session, id, { payments_type: 2, payments_amount: amount, payments_quantity: quantity, payments_comment: comment })).json).toMatchObject({ result: true });
  return `payment:${lastPayment(id)}`;
}
const lastPayment = (id: number) => dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [id])[0].id;
async function pay(session: Session, id: number, amount: string, invoice: number | "" = "") {
  expect((await newPayment(session, id, { payments_type: 1, payments_amount: amount, documents_id: invoice })).json).toMatchObject({ result: true });
  return lastPayment(id);
}
const setStatus = async (session: Session, id: number, status: string, reason = "Made by mistake") => (await session.api("/api/projects/documents/setInvoiceStatus.php", { documents_id: id, status, reason })).json;
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM documents WHERE documents_id = ?", [id])[0];
const number = (id: number) => { const d = row(id); return `${d.documents_prefix}${d.documents_number}${d.documents_revision > 1 ? ` R${d.documents_revision}` : ""}`; };
const billed = (id: number) => JSON.parse(row(id).documents_snapshot).invoice.billed as { key: string; amount: number; quantity: number | null; line: any }[];
const amounts = (id: number) => billed(id).map((bill) => bill.amount);
const problem = async (session: Session, id: number, options: string) => (await session.page(`/project/projectInvoice.php?id=${id}&type=invoice&upload=true${options}`)).body.match(/id="pdfProblem">([^<]*)</)?.[1];
const choices = async (session: Session, projects_id: number, more: Params = {}) => {
  const { json } = await session.api("/api/projects/documents/invoiceChoices.php", { projects_id, ...more });
  expect(json).toMatchObject({ result: true });
  return json.response as { remaining: number; problem: string | null; lines: any[]; invoice: { total: number; credit: number; available: number; dueDate: string } | null };
};
/** What the project's page says of its invoices, by number: "Partial|Paid|£30.00", and the account's figures */
async function shown(session: Session, id: number) {
  const { body } = await session.page(`/project/?id=${id}`);
  const text = (html: string) => html.replace(/<[^>]*>/g, " ").replace(/&middot;/g, ".").replace(/\s+/g, " ").trim();
  const list = body.slice(body.indexOf('id="projectInvoices"'), body.indexOf('id="projectQuotes"'));
  const invoices = Object.fromEntries([...list.matchAll(/<li data-invoice="(\d+)"([\s\S]*?)<\/li>/g)].map(([, invoice, html]) => [Number(invoice), {
    state: html.match(/invoiceState">([^<]*)</)?.[1], balance: html.match(/Balance ([^<]*)</)?.[1], text: text(html),
  }]));
  const account = Object.fromEntries([...list.matchAll(/id="invoiceAccount_(\w+)">([^<]*)</g)].map(([, name, value]) => [name, value]));
  return { invoices, account, text: text(list) };
}
/** Every invoice in force, less deposits, comes to what the project does */
async function expectAllInvoiced(session: Session, id: number, total: number) {
  const invoiced = dbQuery<{ total: string }>("SELECT SUM(documents_total) total FROM documents d WHERE projects_id = ? AND documents_type = 'invoice' AND documents_reserved = 0 AND documents_status <> 'void' AND documents_kind <> 'deposit' AND documents_revision = (SELECT MAX(documents_revision) FROM documents newer WHERE newer.documents_number = d.documents_number AND newer.instances_id = d.instances_id AND newer.documents_type = 'invoice' AND newer.documents_reserved = 0)", [id])[0];
  expect(Number(invoiced.total)).toBe(total);
  expect((await shown(session, id)).account.remaining).toBe("£0.00");
  const { FINANCIALS } = (await session.api("/api/projects/data.php", { id })).json.response;
  expect(Number(FINANCIALS.payments.subTotal.amount)).toBe(total);
}
const finances = (assets: number, sales: number, received: number) => ({ subTotal: assets, discounts: 0, total: assets, received, sales, subHire: 0, staff: 0, grandTotal: assets + sales - received });

test("one invoice for everything is made as it always was", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  await sale(asA, id, "Gaffer tape", "5.00", 2);
  await pay(asA, id, "15.00");
  const options = "&finance=1&prices=on&assets=on&sales=on";
  const first = await generate(asA, id, "invoice", options);
  expect(row(first.id)).toMatchObject({ documents_kind: "full", documents_status: "draft", documents_total: 4000, documents_revision: 1, documents_credit: 1500 });
  const { text } = printedPage(first.body);
  for (const said of ["Equipment SubTotal", "Payments Received to Date", "-£15.00", "Grand Total Outstanding £25.00"]) expect(text).toContain(said);
  for (const said of ["This Invoice", "Balance Due", "Project Account", "Not Yet Invoiced", "Previously Invoiced"]) expect(text).not.toContain(said);
  expect((await shown(asA, id)).invoices[first.id]).toMatchObject({ state: "Part paid", balance: "£25.00" });

  // Made again it is the next revision, for as long as it is a draft
  const second = await generate(asA, id, "invoice", options);
  expect(number(second.id)).toBe(`${number(first.id)} R2`);
  expect(await setStatus(asA, first.id, "sent"), "not the newest revision").toMatchObject({ result: false });
  expect(await setStatus(asA, second.id, "sent")).toMatchObject({ result: true });
  // Then it is another copy of the same one, until something changes
  await pay(asA, id, "25.00");
  const copy = await generate(asA, id, "invoice", options);
  expect(copy.id).toBe(second.id);
  expect(row(copy.id).s3files_id).toBe(copy.file);
  expect(await documentSummary(asA, id, "invoice")).toMatchObject({ "Grand Total Outstanding": "£0.00" });
  expect((await shown(asA, id)).invoices[second.id]).toMatchObject({ state: "Paid", balance: "£0.00" });
  await sale(asA, id, "Batteries", "4.00");
  const extra = await generate(asA, id, "invoice", options);
  expect(row(extra.id)).toMatchObject({ documents_kind: "partial", documents_total: 400, documents_revision: 1 });
  expect(row(extra.id).documents_number).toBeGreaterThan(row(second.id).documents_number);
  await expectAllInvoiced(asA, id, 4400);
});

test("a discounted line is billed at its discounted price, in part and in full", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  const tape = await sale(asA, id, "Gaffer tape", "10.00", 4);
  await ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: tape.slice(8), payments_amount: "10.00", payments_quantity: 4, payments_comment: "Gaffer tape", payments_discount: "15" }) });
  // £40.00 less 15% is £34.00: half of them, then the other half with the £30.00 asset
  const part = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=${tape}=q2`);
  expect(row(part.id)).toMatchObject({ documents_kind: "partial", documents_total: 1700 });
  expect(billed(part.id)[0].line).toMatchObject({ discount: 15, total: 3400 });
  const rest = await generate(asA, id, "invoice", "&finance=1&prices=on&assets=on&sales=on&discounts=on");
  expect(row(rest.id)).toMatchObject({ documents_total: 4700 });
  await expectAllInvoiced(asA, id, 6400);

  const { id: whole } = await project(asA, a);
  await sale(asA, whole, "Gaffer tape", "10.00", 4);
  await ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: lastPayment(whole), payments_amount: "10.00", payments_quantity: 4, payments_comment: "Gaffer tape", payments_discount: "15" }) });
  const full = await generate(asA, whole, "invoice", "&finance=1&prices=on&assets=on&sales=on&discounts=on");
  expect(row(full.id)).toMatchObject({ documents_kind: "full", documents_total: 6400 });
  expect(printedPage(full.body).text).toMatch(/Sales \(less £6.00\) £34.00/);
  await expectFinances(asA, a, whole, { ...finances(3000, 3400, 0), value: 10000, mass: 1 });
});

test("partial invoices and a final one add up to the project, to the penny", async ({ asA, tenants: { a } }) => {
  const { id, assignments } = await project(asA, a, 3);
  const tape = await sale(asA, id, "Gaffer tape", "3.33", 3);
  const cable = await sale(asA, id, "Cable", "0.01");
  const awkward = await sale(asA, id, "Consumables", "33.33");
  // 9000 + 999 + 1 + 3333 = 13333
  const third = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=33.33");
  expect(row(third.id)).toMatchObject({ documents_kind: "partial", documents_total: 4444 });
  expect(amounts(third.id).reduce((sum, amount) => sum + amount, 0)).toBe(4444);

  // Two of the three assets are one line to choose from; a line can be for a quantity or an amount
  const { lines } = await choices(asA, id);
  expect(lines.find((line) => line.key === `asset:${assignments[0]}`)).toMatchObject({ quantity: 3, total: 9000, remaining: 9000 - billed(third.id).filter((bill) => bill.key.startsWith("asset")).reduce((sum, bill) => sum + bill.amount, 0) });
  const chosen = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=asset:${assignments[0]}=q1,${tape}=a2.50,${awkward}`);
  const part = Object.fromEntries(billed(chosen.id).map((bill) => [bill.key, bill.amount]));
  expect(part[tape]).toBe(250);
  expect(part[awkward]).toBe(3333 - (billed(third.id).find((bill) => bill.key === awkward)?.amount ?? 0));
  expect(part[`asset:${assignments[0]}`]).toBe(3000 - billed(third.id).find((bill) => bill.key === `asset:${assignments[0]}`)!.amount);
  expect(part[cable]).toBeUndefined();

  const fixed = await generate(asA, id, "invoice", "&invoiceKind=amount&invoiceAmount=7.77");
  expect(row(fixed.id).documents_total).toBe(777);
  const left = (await choices(asA, id)).remaining;
  expect(left).toBe(13333 - 4444 - 777 - row(chosen.id).documents_total);

  // More than is left is refused, however it is asked for
  for (const [options, said] of [
    ["&invoiceKind=amount&invoiceAmount=" + ((left + 1) / 100).toFixed(2), "more than is left"], ["&invoiceKind=percent&invoicePercent=101", "between 0 and 100"], ["&invoiceKind=percent&invoicePercent=0", "between 0 and 100"],
    [`&invoiceKind=lines&invoiceLines=${awkward}`, "already been invoiced in full"], [`&invoiceKind=lines&invoiceLines=${tape}=a9.99`, "more than is left"], [`&invoiceKind=lines&invoiceLines=asset:${assignments[0]}=q3`, "left to invoice"],
    [`&invoiceKind=lines&invoiceLines=${tape},${tape}`, "chosen twice"], ["&invoiceKind=lines&invoiceLines=payment:1", "on the project any more"], ["&invoiceKind=lines", "at least one line"], ["&invoiceKind=amount&invoiceAmount=-5", "Enter an amount"], ["&invoiceKind=nonsense", "Choose what"], ["&invoiceKind=amount&invoiceAmount=1&invoiceDue=2036-02-30", "date it is due"],
  ]) expect(await problem(asA, id, options), options).toContain(said);

  const last = await generate(asA, id, "invoice", "&invoiceKind=final");
  expect(row(last.id)).toMatchObject({ documents_kind: "final", documents_total: left });
  await expectAllInvoiced(asA, id, 13333);
  expect(await problem(asA, id, "&invoiceKind=final")).toContain("invoiced already");
  expect(await problem(asA, id, "")).toContain("invoiced already");
  expect((await shown(asA, id)).account).toEqual({ total: "£133.33", invoiced: "£133.33", remaining: "£0.00", received: "£0.00", credit: "£0.00", outstanding: "£133.33" });
});

test("a line that changes after it was invoiced is put right on the next invoice", async ({ asA, tenants: { a } }) => {
  const { id, assignments } = await project(asA, a, 2);
  const tape = await sale(asA, id, "Gaffer tape", "10.00", 2);
  const first = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=asset:${assignments[0]},${tape}`);
  expect(row(first.id).documents_total).toBe(8000);
  const { value, mass } = (await asA.api("/api/projects/data.php", { id })).json.response.FINANCIALS;
  const rest = (assets: number) => ({ value: Number(value.amount) / 2 * assets, mass: Number(mass) / 2 * assets });
  const edit = (amount: string, quantity: number) => ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: tape.slice(8), payments_amount: amount, payments_quantity: quantity }) });

  // Up: the difference is billed
  await edit("12.00", 2);
  expect((await choices(asA, id)).remaining).toBe(400);
  const second = await generate(asA, id, "invoice", "&notYetInvoiced=on");
  expect(amounts(second.id)).toEqual([400]);
  expect(printedPage(second.body).text).toContain("Adjustment to an earlier invoice");
  await expectFinances(asA, a, id, { ...finances(6000, 2400, 0), ...rest(2) });
  await expectAllInvoiced(asA, id, 8400);

  // Down, a line removed and one added: together they still come to the project's total
  await edit("5.00", 1);
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignments[1]] });
  const lamp = await sale(asA, id, "Lamp", "100.00");
  expect((await choices(asA, id, { numbering: "new" })).remaining).toBe(500 - 2400 - 3000 + 10000);
  // What was billed too much comes off whichever lines are chosen
  const third = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=${lamp}=a60.00`);
  expect(Object.fromEntries(billed(third.id).map((bill) => [bill.key, bill.amount]))).toEqual({ [`asset:${assignments[1]}`]: -3000, [tape]: -1900, [lamp]: 6000 });
  expect(row(third.id).documents_total).toBe(1100);
  await expectFinances(asA, a, id, { ...finances(3000, 10500, 0), ...rest(1) });
  await generate(asA, id, "invoice", "&invoiceKind=final");
  await expectAllInvoiced(asA, id, 13500);

  // One asset swapped for another at the same price changes nothing
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignments[0]] });
  const swapped = await addAsset(asA, a, id);
  expect(await choices(asA, id)).toMatchObject({ remaining: 0 });
  // Taken off for good, it is given back
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [swapped] });
  const credit = await generate(asA, id, "invoice");
  expect(row(credit.id).documents_total).toBe(-3000);
  await expectAllInvoiced(asA, id, 10500);
  // Which pays for some of the others
  expect((await shown(asA, id)).account).toMatchObject({ invoiced: "£105.00", outstanding: "£105.00" });

  // Voiding one gives back what it billed
  expect(await setStatus(asA, third.id, "void", " ")).toMatchObject({ result: false });
  expect(await setStatus(asA, third.id, "void", "Wrong client")).toMatchObject({ result: true });
  expect(row(third.id)).toMatchObject({ documents_status: "void", documents_voidReason: "Wrong client", documents_deleted: 0 });
  expect(await setStatus(asA, third.id, "sent"), "it can't be undone").toMatchObject({ result: false });
  expect((await choices(asA, id, { numbering: "new" })).remaining).toBe(1100);
  expect((await shown(asA, id)).invoices[third.id].text).toContain("Wrong client");
  await generate(asA, id, "invoice");
  await expectAllInvoiced(asA, id, 10500);
  expect(dbQuery("SELECT auditLog_actionData said FROM auditLog WHERE projects_id = ? AND auditLog_actionType = 'DOCUMENT-STATUS'", [id]).map((log: any) => log.said)).toContain(`Voided ${number(third.id)}: Wrong client`);
});

test("a deposit is credit once it is paid, and the invoices after it use it", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a, 2);
  const lamp = await sale(asA, id, "Lamp", "140.00");
  for (const [options, said] of [["&invoiceKind=deposit&invoiceAmount=200.01", "more than is left to ask for"], ["&invoiceKind=deposit", "Enter an amount"]]) expect(await problem(asA, id, options)).toContain(said);
  const deposit = await generate(asA, id, "invoice", "&invoiceKind=deposit&invoicePercent=40");
  expect(row(deposit.id)).toMatchObject({ documents_kind: "deposit", documents_total: 8000 });
  expect(billed(deposit.id)).toEqual([]);
  expect(printedPage(deposit.body).text).toContain("(40% of £200.00)");
  expect(await problem(asA, id, "&invoiceKind=deposit&invoiceAmount=120.01"), "with the first").toContain("more than is left to ask for");
  // Asked for, but not credit until it is paid
  expect((await choices(asA, id)).invoice).toMatchObject({ total: 20000, credit: 0, available: 0 });
  await pay(asA, id, "80.00", deposit.id);
  expect((await shown(asA, id)).invoices[deposit.id]).toMatchObject({ state: "Paid", balance: "£0.00" });
  expect((await choices(asA, id, { invoiceKind: "amount", invoiceAmount: "50" })).invoice).toMatchObject({ total: 5000, credit: 5000, available: 8000 });

  // Some of it on the first, which is the user's choice, then all it can on the next, and what is left on the final
  expect(await problem(asA, id, "&invoiceKind=amount&invoiceAmount=50.00&invoiceCredit=50.01")).toContain("Only £50.00 of credit");
  const first = await generate(asA, id, "invoice", "&invoiceKind=amount&invoiceAmount=50.00&invoiceCredit=20.00&projectAccount=on");
  const text = printedPage(first.body).text;
  for (const said of ["Partial Invoice", "Invoice Total £50.00", "Deposits and Credit Applied -£20.00", "Balance Due £30.00", "Credit Remaining £60.00", "Not Yet Invoiced £150.00"]) expect(text).toContain(said);
  const second = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=${lamp}=a30.00&invoiceCredit=10.00`);
  const last = await generate(asA, id, "invoice", "&invoiceKind=final&projectAccount=on");
  expect(row(last.id)).toMatchObject({ documents_total: 12000, documents_credit: 5000 });
  expect(printedPage(last.body).text).toContain("Balance Due £70.00");
  await expectAllInvoiced(asA, id, 20000);
  let page = await shown(asA, id);
  expect([first, second, last].map((invoice) => page.invoices[invoice.id].balance)).toEqual(["£30.00", "£20.00", "£70.00"]);
  expect(page.account).toMatchObject({ received: "£80.00", credit: "£0.00", outstanding: "£120.00" });
  // The project's own balance is the same money, counted once
  const { FINANCIALS } = (await asA.api("/api/projects/data.php", { id })).json.response;
  await expectFinances(asA, a, id, { ...finances(6000, 14000, 8000), value: Number(FINANCIALS.value.amount), mass: Number(FINANCIALS.mass) });

  // A payment for an invoice pays that one; one for the project pays the oldest that owes something
  const payment = await pay(asA, id, "20.00", second.id);
  await pay(asA, id, "35.00");
  page = await shown(asA, id);
  expect([first, second, last].map((invoice) => page.invoices[invoice.id])).toMatchObject([{ state: "Paid" }, { state: "Paid" }, { state: "Part paid", balance: "£65.00" }]);
  // Moved to another invoice, and more than that one needs
  await ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: payment, payments_amount: "70.00", documents_id: last.id }) });
  page = await shown(asA, id);
  expect([first, second, last].map((invoice) => page.invoices[invoice.id].balance)).toEqual(["£0.00", "£15.00", "£0.00"]);
  // An invoice that is voided gives its payments back
  expect(await setStatus(asA, last.id, "void")).toMatchObject({ result: true });
  expect((await shown(asA, id)).account).toMatchObject({ invoiced: "£80.00", received: "£185.00", credit: "£105.00", outstanding: "£0.00" });
  expect((await newPayment(asA, id, { payments_type: 1, payments_amount: "1.00", documents_id: last.id })).json, "a void invoice can't be paid").toMatchObject({ result: false });
});

test("deposits can be kept for the final invoice", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a, 1);
  await sale(asA, id, "Lamp", "170.00");
  const deposit = await generate(asA, id, "invoice", "&invoiceKind=deposit&invoiceAmount=60.00");
  // Kept, though it is only paid later, and by every invoice until the final
  const first = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=25&invoiceHold=1");
  await pay(asA, id, "60.00", deposit.id);
  const second = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=50");
  expect([first, second].map((invoice) => row(invoice.id).documents_credit)).toEqual([0, 0]);
  let page = await shown(asA, id);
  expect([first, second].map((invoice) => page.invoices[invoice.id].balance)).toEqual(["£50.00", "£75.00"]);
  expect(page.text).toContain("£60.00 of the credit is being kept");
  // Money that isn't the deposit still pays them
  await pay(asA, id, "50.00");
  page = await shown(asA, id);
  expect([first, second].map((invoice) => page.invoices[invoice.id].balance)).toEqual(["£0.00", "£75.00"]);
  const last = await generate(asA, id, "invoice", "&invoiceKind=final");
  expect(row(last.id)).toMatchObject({ documents_total: 7500, documents_credit: 6000 });
  expect((await shown(asA, id)).account).toMatchObject({ received: "£110.00", credit: "£0.00", outstanding: "£90.00" });

  // Using less than there is doesn't keep the rest from the invoice after it
  const { id: other } = await project(asA, a, 1);
  await sale(asA, other, "Lamp", "170.00");
  await pay(asA, other, "60.00", (await generate(asA, other, "invoice", "&invoiceKind=deposit&invoiceAmount=60.00")).id);
  const credits = [];
  for (const options of ["&invoiceCredit=10.00", ""]) credits.push(row((await generate(asA, other, "invoice", `&invoiceKind=percent&invoicePercent=50${options}`)).id).documents_credit);
  expect(credits).toEqual([1000, 5000]);
});

test("an invoice prints the sections that are ticked, in every layout", async ({ asA, tenants: { a } }) => {
  const { id, assignments } = await project(asA, a, 3);
  const lamp = await sale(asA, id, "Lamp", "10.00");
  await ok(asA, "/api/projects/assets/setHidden.php", { assetsAssignments: [assignments[2]], assetsAssignments_hidden: 1 });
  const quote = await generate(asA, id, "quote");
  await ok(asA, "/api/projects/documents/setStatus.php", { documents_id: quote.id, status: "accepted", date: "2037-01-02", name: "Client Person" });
  await sale(asA, id, "Haze fluid", "7.00");
  const first = await generate(asA, id, "invoice", `&invoiceKind=lines&invoiceLines=${lamp},asset:${assignments[0]}=q1`);
  const partial = "&preview=1&invoiceKind=percent&invoicePercent=50";
  const all = "&projectAccount=on&previouslyInvoiced=on&previouslyInvoicedLines=on&notYetInvoiced=on";
  for (const layout of ["current", "ruled", "accent", "soft"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout, label_notYetInvoiced: layout === "soft" ? "Still to come" : "" });
    const without = await printed(asA, id, "invoice", partial);
    for (const said of ["Partial Invoice", "Invoice Total £33.50", "Balance Due £33.50"]) expect(without.text, layout).toContain(said);
    for (const said of ["Project Account", number(first.id), "not part of this invoice", "Haze fluid | £7.00 | £3.50 |"]) expect(without.text, layout).not.toContain(said);
    const rows = (await printed(asA, id, "invoice", partial + all)).rows;
    const later = layout === "soft" ? "Still to come" : "Not Yet Invoiced";
    expect(rows, layout).toEqual(expect.arrayContaining([
      "Haze fluid | £7.00 | £0.00 | £3.50", // What it bills
      "Other Items | £30.00 | £0.00 | £15.00", // The hidden asset, which the client is charged for but not told of
      `Contract Total (${number(quote.id)}) | £100.00`, "Changes Since | +£7.00", "Invoiced to Date | £73.50", "This Invoice | £33.50", `${later} | £33.50`,
      expect.stringMatching(new RegExp(`^${number(first.id)} \\| .+ \\| £40.00$`)),
    ]));
    // What is left to invoice of it
    expect(rows, layout).toContain("Haze fluid | £3.50");
  }
  // The project's only invoice, with a section ticked
  const { id: other } = await project(asA, a);
  const only = await printed(asA, other, "invoice", "&preview=1&finance=1&projectAccount=on");
  for (const said of ["Grand Total Outstanding", "Project Total £30.00", "Still to come £0.00"]) expect(only.text).toContain(said);
  expect(only.text).not.toContain("Deposits Received");
});

test("invoices from before this count for nothing until they are replaced, and two can't bill the same", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a, 2);
  const old = await generate(asA, id, "invoice");
  dbQuery("UPDATE documents SET documents_snapshot = NULL, documents_kind = NULL, documents_status = NULL, documents_total = NULL, documents_billsProjects = NULL, documents_dueDate = NULL WHERE documents_id = ?", [old.id]);
  expect((await shown(asA, id)).text).toContain("from before invoices kept what they bill");
  expect(await problem(asA, id, "&invoiceKind=percent&invoicePercent=50")).toContain("Tick that you understand");
  // The same invoice for everything replaces it
  const again = await make(asA, id, "invoice");
  expect(number(Number(again.fields.documents_id))).toBe(`${number(old.id)} R2`);
  const half = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=50&legacyOk=1");
  // Worked out before the half was made
  expect(await store(asA, again)).toMatchObject({ result: false, error: { message: expect.stringContaining("Another invoice has been made") } });
  expect((await shown(asA, id)).invoices[half.id]).toMatchObject({ state: "Draft", balance: "£30.00" });

  // A draft can be revised, for something else; one that was sent can't
  const revised = await generate(asA, id, "invoice", `&invoiceKind=percent&invoicePercent=10&numbering=revise:${row(half.id).documents_number}`);
  expect(number(revised.id)).toBe(`${number(half.id)} R2`);
  expect(row(revised.id).documents_total).toBe(600);
  const waiting = await make(asA, id, "invoice", `&invoiceKind=percent&invoicePercent=20&numbering=revise:${row(half.id).documents_number}`);
  expect(await setStatus(asA, revised.id, "sent")).toMatchObject({ result: true });
  expect(await store(asA, waiting)).toMatchObject({ result: false });
  expect(await problem(asA, id, `&numbering=revise:${row(half.id).documents_number}`)).toContain("marked as sent");
  // Printed again it says the same, with what has been paid
  await pay(asA, id, "2.00", half.id); // An earlier revision's payment is for the invoice, whichever it is now
  const copy = await generate(asA, id, "invoice", `&numbering=same:${row(half.id).documents_number}`);
  expect(copy.id).toBe(revised.id);
  expect(printedPage(copy.body).text).toContain("Payments Received -£2.00 Balance Due £4.00");
  // The old one can be voided, so that it isn't mentioned any more
  expect(await setStatus(asA, old.id, "sent")).toMatchObject({ result: false });
  expect(await setStatus(asA, old.id, "void")).toMatchObject({ result: true });
  expect((await shown(asA, id)).text).not.toContain("from before invoices");
});

test("a project's invoice can have its sub-projects on it, which then have nothing left to invoice", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  const { id: child } = await project(asA, a, 2);
  await ok(asA, "/api/projects/changeSubProject.php", { projects_id: child, projects_parent_project_id: id });
  await pay(asA, child, "10.00");
  const first = await generate(asA, id, "invoice", "&subProjects=on&invoiceKind=percent&invoicePercent=50");
  expect(row(first.id)).toMatchObject({ documents_total: 4500, documents_credit: 1000 });
  expect((await choices(asA, child)).remaining).toBe(3000);
  expect((await shown(asA, child)).text).toContain(`also billed on ${number(first.id)}`);
  const childs = await generate(asA, child, "invoice");
  expect(row(childs.id).documents_total).toBe(3000);
  // Left to the project itself, whether or not the others are included
  expect((await choices(asA, id)).remaining).toBe(1500);
  expect((await choices(asA, id, { subProjects: 1 })).remaining).toBe(1500);
});

test("invoices with something owing are under their project on the receivables page", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a, 1, 2020);
  await ok(asA, "/api/projects/changeStatus.php", { projects_id: id, projectsStatuses_id: pipelineStatus(a, "WON") });
  const half = await generate(asA, id, "invoice", "&invoiceKind=percent&invoicePercent=50&invoiceDue=2020-02-01");
  const rest = await generate(asA, id, "invoice", "&invoiceKind=final");
  await pay(asA, id, "15.00", rest.id);
  await asA.page(`/project/?id=${id}`);
  const { body } = await asA.page("/receivables.php");
  const listed = [...body.matchAll(/<tr class="receivablesInvoice[\s\S]*?<\/tr>/g)].map(([html]) => html.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ")).filter((text) => text.includes(number(half.id)) || text.includes(number(rest.id)));
  expect(listed).toHaveLength(1);
  expect(listed[0]).toContain(`${number(half.id)} Partial`);
  expect(listed[0]).toContain("£15.00 £0.00 £15.00");
});

test("choosing what an invoice bills needs its own permission, and money is only for those who can see it", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const { id } = await project(asA, a);
  const { id: other } = await project(asA, a);
  // The invoice for everything only needs the project, as ever
  const whole = await generate(asLimitedA, id, "invoice");
  for (const options of ["&invoiceKind=deposit&invoiceAmount=1", "&invoiceKind=final", "&invoiceCredit=0", "&invoiceDue=2036-01-01", "&numbering=new"]) expect(await problem(asLimitedA, id, options), options).toContain("You need permission");
  await setStatus(asA, whole.id, "sent");
  await sale(asA, id, "Lamp", "12.34");
  expect(await problem(asLimitedA, id, ""), "it would say what else has been invoiced").toContain("You need permission");
  const page = await shown(asLimitedA, id);
  expect(page.account).toEqual({});
  expect(page.text).toContain(number(whole.id));
  for (const hidden of ["£", "Void", "Mark as", "Paid"]) expect(page.text).not.toContain(hidden);
  expect(succeeded(await asLimitedA.api("/api/projects/documents/invoiceChoices.php", { projects_id: id }))).toBe(false);

  // A payment can only be for one of its own project's invoices
  const fields = { payments_type: 1, payments_amount: "1.00" };
  for (const invoice of [b.invoiceDocumentId, a.quoteDocumentId, whole.id, "x"]) expect((await newPayment(asA, other, { ...fields, documents_id: invoice })).json, String(invoice)).toMatchObject({ result: false });
  const payment = await pay(asA, other, "1.00");
  expect((await asA.api("/api/projects/editPayment.php", { formData: formData({ payments_id: payment, payments_amount: "1.00", documents_id: whole.id }) })).json).toMatchObject({ result: false });
  // Nor is a sales line for one, whatever is sent
  expect((await newPayment(asA, id, { payments_type: 2, payments_amount: "1.00", documents_id: whole.id })).json).toMatchObject({ result: true });
  expect(dbQuery("SELECT documents_id FROM payments WHERE payments_id = ?", [lastPayment(id)])).toEqual([{ documents_id: null }]);
  // Another project's invoice can't be stored or printed through this one
  const made = await make(asA, other, "invoice");
  expect(await store(asA, { ...made, fields: { ...made.fields, id: String(id) } })).toMatchObject({ result: false });
  expect(await problem(asA, other, `&numbering=same:${row(whole.id).documents_number}`)).toBe("Invoice not found.");
});

test("the generate dialog bills everything unless its choices are opened", async ({ page, asA, tenants: { a, password } }) => {
  const { id } = await project(asA, a, 3);
  await sale(asA, id, "Lamp", "10.00");
  const deposit = await generate(asA, id, "invoice", "&invoiceKind=deposit&invoiceAmount=20.00");
  await pay(asA, id, "20.00", deposit.id);
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${id}`);
  await openTab(page, "#file-view");
  await page.locator("#projectInvoices .card-footer button").click();
  const dialog = page.locator("#pdfGenerateModal");
  await expect(dialog.locator("#pdfInvoiceMore")).toBeVisible();
  const sent = () => page.evaluate(() => (window as any).$("#pdfGenerate").serialize() as string);
  expect(await sent()).not.toMatch(/invoiceKind|numbering|invoiceLines/);
  await dialog.locator("#pdfInvoiceMore").click();
  await dialog.getByLabel("What to invoice").selectOption("lines");
  const assets = dialog.locator("#pdfInvoiceLines tbody tr").first();
  await assets.getByRole("combobox").selectOption("q");
  await assets.getByRole("textbox").fill("2");
  await expect(dialog.locator("#pdfInvoiceResult")).toContainText("This invoice: £60.00, less £20.00 credit");
  await expect(dialog.locator("#pdfInvoiceLines").getByRole("textbox"), "only for the line that isn't for all that is left").toHaveCount(1);
  await expect(dialog.locator("#pdfInvoiceAvailable")).toHaveText("£20.00");
  await expect(dialog.locator('input[name="previouslyInvoiced"]')).toBeChecked();
  await dialog.getByLabel("Keep all deposits").check();
  await expect(dialog.locator("#pdfInvoiceResult")).toContainText("This invoice: £60.00. Left");
  expect(decodeURIComponent(await sent())).toMatch(/invoiceLines=asset:\d+=q2/);
  await dialog.getByRole("button", { name: "Close" }).click();

  // Recording a payment from an invoice, and voiding one
  const invoice = page.locator(`#projectInvoices li[data-invoice="${(await generate(asA, id, "invoice", "&invoiceKind=final")).id}"]`);
  await page.reload();
  await openTab(page, "#file-view");
  await invoice.getByRole("button", { name: "Record payment" }).click();
  await expect(page.locator('#newPaymentModal-form [name="payments_amount"]')).toHaveValue("80.00");
  await page.locator("#newPaymentModal-button").click();
  await expect(invoice.locator(".invoiceState")).toHaveText("Paid");
  await openTab(page, "#file-view");
  await invoice.getByRole("button", { name: "Void" }).click();
  await page.locator("#invoiceVoidReason").fill("Sent twice");
  await page.locator("#invoiceVoidForm button[type=submit]").click();
  await expect(invoice.locator(".invoiceState")).toHaveText("Void");
});
