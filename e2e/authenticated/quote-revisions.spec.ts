import { cacheCdn } from "../cdn";
import { generate, make, printed, printedPage, store, storeFiles } from "../documents";
import { login } from "../fixtures";
import { assign, expectFinances, newAsset, newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Params, type Session, succeeded, type Tenant, test } from "../tenants";

/**
 * Quote revisions, what the client accepted, and change orders (src/common/libs/Documents/contract.php). The seeded asset
 * type costs £10.00 a day; the projects here are three days, so an asset is £30.00. Amounts are in pence.
 */

let restore: () => void;
test.beforeAll(() => { restore = storeFiles(); });
test.afterAll(() => restore());
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

let day = 0;
/** A project with `count` assets on it, and their assignments */
async function project(session: Session, a: Tenant, count = 1) {
  const start = `2037-${String(1 + Math.floor(day / 7)).padStart(2, "0")}-${String(1 + (day++ % 7) * 4).padStart(2, "0")}`;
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
const addSale = (session: Session, id: number, comment: string, amount: string, quantity = 1) =>
  ok(session, "/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: 2, payments_amount: amount, payments_quantity: quantity, payments_supplier: "", payments_date: "2037-01-01", payments_comment: comment }) });
const setStatus = async (session: Session, id: number, status: string, more: Params = {}) =>
  (await session.api("/api/projects/documents/setStatus.php", { documents_id: id, status, ...(status === "accepted" ? { date: "2037-01-02", name: "Client Person" } : {}), ...more })).json;
const accept = async (session: Session, id: number) => expect(await setStatus(session, id, "accepted")).toMatchObject({ result: true });
const compare = async (session: Session, projects_id: number, from: number, to: number | "current") => {
  const { json } = await session.api("/api/projects/documents/compare.php", { projects_id, from, to });
  expect(json).toMatchObject({ result: true });
  return json.response as { delta: number; from: { total: number }; to: { total: number }; dates: unknown[]; changes: { change: string; delta: number; before: any; after: any }[] };
};
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM documents WHERE documents_id = ?", [id])[0];
const number = (id: number) => { const d = row(id); return `${d.documents_prefix}${d.documents_number}${d.documents_revision > 1 ? ` R${d.documents_revision}` : ""}`; };
const problem = (body: string) => body.match(/id="pdfProblem">([^<]*)</)?.[1];
/** What the project comes to before payments, as data.php works it out */
async function total(session: Session, id: number) {
  return Number((await session.api("/api/projects/data.php", { id })).json.response.FINANCIALS.payments.subTotal.amount);
}

test("a quote is made again as a new revision, the same revision, or a new number", async ({ asA, tenants: { a } }) => {
  const { id, assignments } = await project(asA, a);
  const first = await generate(asA, id, "quote");
  const base = number(first.id);
  expect(row(first.id)).toMatchObject({ documents_total: 3000, documents_revision: 1, documents_status: null });

  // The same revision again: a new PDF, but no new row
  const again = await generate(asA, id, "quote", "&numbering=same");
  expect(again.id).toBe(first.id);
  expect(row(first.id).s3files_id).toBe(again.file);
  expect(again.file).not.toBe(first.file);
  // Not once it would say something else, such as other dates or lines
  const stale = await make(asA, id, "quote", "&numbering=same");
  await ok(asA, "/api/projects/assets/setDiscount.php", { assetsAssignments: assignments, assetsAssignments_discount: 10 });
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=quote&numbering=same&upload=true`)).body)).toContain("has changed since");

  // A revision, which is what it gets if nothing is chosen
  const second = await generate(asA, id, "quote", "&revisionNote=on");
  expect(number(second.id)).toBe(`${base} R2`);
  expect(row(second.id).documents_total).toBe(2700);
  expect((await store(asA, stale)).result, "the first revision isn't the newest any more").toBe(false);

  // A new number. One that is never stored is used by the next, and doesn't become the quote to revise
  const abandoned = await make(asA, id, "quote", "&numbering=new");
  const third = await generate(asA, id, "quote", "&numbering=revise");
  expect(number(third.id)).toBe(`${base} R3`);
  const other = await generate(asA, id, "quote", "&numbering=new");
  expect(other.id).toBe(Number(abandoned.fields.documents_id));
  expect(row(other.id).documents_revision).toBe(1);
  expect(row(other.id).documents_number).toBeGreaterThan(row(first.id).documents_number);
  expect(number((await generate(asA, id, "quote")).id)).toBe(`${number(other.id)} R2`);

  // Two tabs: the one opened first can't be stored with what the second one says
  const tab = await make(asA, id, "quote");
  await addSale(asA, id, "Gaffer tape", "5.00");
  const latest = await make(asA, id, "quote");
  expect(latest.fields.documents_id).toBe(tab.fields.documents_id);
  expect((await store(asA, tab)).result).toBe(false);
  expect((await store(asA, latest)).result).toBe(true);
});

test("a revised quote says what it supersedes, in every layout, with the business's own words", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  await generate(asA, id, "quote");
  expect((await printed(asA, id, "quote", "&preview=1")).text).not.toContain("supersedes");
  for (const layout of ["current", "ruled", "accent", "soft"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout, label_supersedes: layout === "soft" ? "R{revision} replaces R{previous}" : "" });
    expect((await printed(asA, id, "quote", "&preview=1&revisionNote=on")).text, layout).toMatch(layout === "soft" ? /R2 replaces R1/ : /Revision 2 - supersedes Revision 1 dated \S+/);
  }
});

test("two revisions can be compared, line by line", async ({ asA, tenants: { a } }) => {
  const { id, assignments } = await project(asA, a, 3);
  await addSale(asA, id, "Gaffer tape", "5.00", 2);
  await addSale(asA, id, "Batteries", "1.00", 4);
  const first = await generate(asA, id, "quote");
  const snapshot = JSON.parse(row(first.id).documents_snapshot);
  expect(snapshot).toMatchObject({ version: 1, type: "quote", currency: "GBP", totals: { equipment: 9000, sales: 1400, total: 10400 } });
  expect(snapshot.lines.map((line: any) => line.key)).toEqual(expect.arrayContaining(assignments.map((assignment) => `asset:${assignment}`)));

  // One asset for another of the same type at the same price changes nothing
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignments[0]] });
  await addAsset(asA, a, id);
  expect(await compare(asA, id, first.id, "current")).toMatchObject({ delta: 0, changes: [], dates: [] });

  const [tape, batteries] = dbQuery<{ id: number }>("SELECT payments_id id FROM payments WHERE projects_id = ? ORDER BY payments_id", [id]).map((payment) => payment.id);
  await ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: tape, payments_amount: "6.00", payments_quantity: 3 }) });
  await ok(asA, "/api/projects/deletePayment.php", { payments_id: batteries });
  await addAsset(asA, a, id);
  await addAsset(asA, a, id);
  const second = await generate(asA, id, "quote");
  const changed = await compare(asA, id, first.id, second.id);
  expect(changed).toMatchObject({ from: { total: 10400 }, to: { total: 16800 }, delta: 6400 });
  // The two assets are one line
  expect(changed.changes).toMatchObject([
    { change: "added", before: null, after: { quantity: 2, unit: "£30.00", total: "£60.00" }, delta: 6000 },
    { change: "removed", before: { description: "Batteries", quantity: 4, total: "£4.00" }, after: null, delta: -400 },
    { change: "changed", before: { quantity: 2, unit: "£5.00", total: "£10.00" }, after: { quantity: 3, unit: "£6.00", total: "£18.00" }, delta: 800 },
  ]);
  expect((await compare(asA, id, second.id, first.id)).delta).toBe(-6400);
});

test("a discount given on a sale after the quote is accepted is a change to it", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  await addSale(asA, id, "Gaffer tape", "5.00", 2);
  const quote = await generate(asA, id, "quote");
  await accept(asA, quote.id);
  const [{ id: tape }] = dbQuery<{ id: number }>("SELECT payments_id id FROM payments WHERE projects_id = ?", [id]);
  await ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: tape, payments_amount: "5.00", payments_quantity: 2, payments_comment: "Gaffer tape", payments_discount: "20" }) });
  expect(await compare(asA, id, quote.id, "current")).toMatchObject({ delta: -200, from: { total: 4000 }, to: { total: 3800 }, changes: [{ change: "changed", before: { total: "£10.00" }, after: { total: "£8.00" }, delta: -200 }] });
  expect((await printed(asA, id, "changeOrder", "&preview=1")).text).toContain("less 20%");
  expect(await total(asA, id)).toBe(3800);
});

test("a quote's acceptance is recorded, and can be taken back", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  const quote = await generate(asA, id, "quote");
  for (const bad of [{ date: "" }, { date: "2037-02-30" }, { name: " " }, { note: "x".repeat(1001) }] as Params[]) expect(await setStatus(asA, quote.id, "accepted", bad), JSON.stringify(bad)).toMatchObject({ result: false });
  for (const status of ["sent", "declined", "nonsense"]) expect(await setStatus(asA, quote.id, status)).toMatchObject({ result: false });
  expect(await setStatus(asA, quote.id, "accepted", { note: "By email" })).toMatchObject({ result: true });
  expect(row(quote.id)).toMatchObject({ documents_status: "accepted", documents_acceptedDate: "2037-01-02", documents_acceptedName: "Client Person", documents_acceptedNote: "By email", documents_acceptedUser: a.users.full.id });
  const page = (await asA.page(`/project/?id=${id}`)).body;
  expect(page).toContain("The project matches the contract.");
  expect(page).toMatch(/id="contractTotal">£30\.00</);
  expect(page).toContain(`Marked ${number(quote.id)} as accepted by Client Person`); // The project's log

  // The PDF the client accepted is kept as it is
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=quote&numbering=same&upload=true`)).body)).toContain("has been accepted");
  // The quote accepted last is the one in force, until that is taken back
  await addSale(asA, id, "Gaffer tape", "5.00");
  const newer = await generate(asA, id, "quote", "&numbering=new");
  await accept(asA, newer.id);
  expect((await asA.page(`/project/?id=${id}`)).body).toMatch(/id="contractTotal">£35\.00</);
  expect(await setStatus(asA, newer.id, "")).toMatchObject({ result: true });
  expect(row(newer.id)).toMatchObject({ documents_status: null, documents_acceptedDate: null, documents_acceptedName: null });
  expect((await asA.page(`/project/?id=${id}`)).body).toMatch(/id="contractTotal">£30\.00</);
});

test("change orders list what changed, and with the quote always come to what the project does", async ({ asA, tenants: { a } }) => {
  test.slow();
  const { id, assignments } = await project(asA, a, 3);
  await addSale(asA, id, "Gaffer tape", "5.00", 2);
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=changeOrder&preview=1`)).body)).toContain("Mark a quote as accepted first");
  const quote = await generate(asA, id, "quote");
  await accept(asA, quote.id);
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=changeOrder&preview=1`)).body)).toContain("Nothing has changed since");

  /** Nothing is unissued, so the contract is the project's total, and the change orders add up to it */
  const settled = async () => {
    const now = await total(asA, id);
    const chain = dbQuery<{ total: number; snapshot: string }>("SELECT documents_total total, documents_snapshot snapshot FROM documents WHERE projects_id = ? AND documents_status = 'accepted' ORDER BY documents_id", [id]);
    expect(chain.at(-1)!.total).toBe(now);
    const deltas = chain.slice(1).flatMap((order) => JSON.parse(order.snapshot).changes.map((change: any) => change.delta as number));
    expect(chain[0].total + deltas.reduce((sum, delta) => sum + delta, 0)).toBe(now);
    expect((await asA.page(`/project/?id=${id}`)).body).toContain("The project matches the contract.");
  };
  await settled();

  // One of each: £60.00 of assets added, one removed, and 12.5% off another, which rounds
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignments[0]] });
  await ok(asA, "/api/projects/assets/setPrice.php", { assetsAssignments: [assignments[1]], assetsAssignments_customPrice: "33.33" });
  await ok(asA, "/api/projects/assets/setDiscount.php", { assetsAssignments: [assignments[1]], assetsAssignments_discount: 12.5 });
  await addSale(asA, id, "Batteries", "20.00", 3);
  // 29.16 + 30.00 + 10.00 + 60.00
  expect((await asA.page(`/project/?id=${id}`)).body).toContain("Unissued changes: +£29.16");
  await expectFinances(asA, a, id, { subTotal: 6333, discounts: 417, total: 5916, received: 0, sales: 7000, subHire: 0, staff: 0, grandTotal: 12916, value: 20000, mass: 2 });

  for (const layout of ["current", "ruled", "accent", "soft"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout, changeOrderTerms: "Agreed under {documentNumber}", label_approvedBy: "" });
    const { rows, text } = await printed(asA, id, "changeOrder", "&preview=1");
    expect(text, layout).toContain(`Changes to ${number(quote.id)}`);
    const at = (section: string) => rows.indexOf(section);
    expect(at("Added"), layout).toBeGreaterThan(0);
    expect(rows[at("Added") + 1]).toMatch(/^3 \| Batteries \n3 x £20\.00 \| £60\.00 \| \+£60\.00$/);
    expect(rows[at("Removed") + 1]).toMatch(/asset type .*£30\.00 \| -£30\.00$/);
    expect(rows[at("Changed") + 1]).toMatch(/asset type \n£30\.00 to 1 x £33\.33, less 12\.5% \| £30\.00 \| £29\.16 \| -£0\.84$/);
    expect(rows).toEqual(expect.arrayContaining(["Previous Contract Total | £100.00", "Net Change | +£29.16", "Revised Contract Total | £129.16", "Approved by | Date"]));
    expect(text).toContain("Agreed under CO-####");
  }

  // Hidden from the client: only what it does to the total is printed
  const hidden = await addAsset(asA, a, id);
  await ok(asA, "/api/projects/assets/setPrice.php", { assetsAssignments: [hidden], assetsAssignments_customPrice: "40.00" });
  await ok(asA, "/api/projects/assets/setHidden.php", { assetsAssignments: [hidden], assetsAssignments_hidden: 1 });
  expect((await printed(asA, id, "changeOrder", "&preview=1")).rows).toContain("Other adjustments | +£40.00");

  const order = await generate(asA, id, "changeOrder");
  expect(row(order.id)).toMatchObject({ documents_prefix: "CO-", documents_status: "draft", documents_basedOn: quote.id, documents_total: 16916 });
  expect(row(order.id).documents_number).toBeGreaterThan(row(quote.id).documents_number);
  // While it waits for an answer it is revised
  await addSale(asA, id, "Hazer", "10.00");
  const revised = await generate(asA, id, "changeOrder");
  expect(number(revised.id)).toBe(`${number(order.id)} R2`);
  expect(printedPage(revised.body).text).toContain("supersedes Revision 1");
  expect(await setStatus(asA, revised.id, "sent")).toMatchObject({ result: true });
  await accept(asA, revised.id);
  await settled();
  expect((await asA.page(`/project/?id=${id}`)).body).toContain(`${number(revised.id)} accepted (+£79.16)`);
  expect(await setStatus(asA, order.id, "accepted"), "the contract has moved on").toMatchObject({ result: false });
  expect(await setStatus(asA, quote.id, ""), "something was accepted on top of it").toMatchObject({ result: false });

  // A declined one changes nothing, and what it had goes on the next, which has a number of its own
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignments[1], assignments[2]] });
  const declined = await generate(asA, id, "changeOrder");
  expect(number(declined.id)).not.toContain(number(order.id));
  expect(await setStatus(asA, declined.id, "declined")).toMatchObject({ result: true });
  expect((await asA.page(`/project/?id=${id}`)).body).toContain("Unissued changes: -£59.16");
  const next = await generate(asA, id, "changeOrder");
  expect(row(next.id)).toMatchObject({ documents_revision: 1, documents_basedOn: revised.id });
  await accept(asA, next.id);
  await settled();

  // A muted line isn't the client's until it is unmuted
  const [{ id: hazer }] = dbQuery<{ id: number }>("SELECT payments_id id FROM payments WHERE projects_id = ? AND payments_comment = 'Hazer'", [id]);
  for (const [muted, unissued] of [[1, "Unissued changes: -£10.00"], [0, "The project matches the contract."]] as const) {
    await ok(asA, "/api/projects/setMuted.php", { projects_id: id, muted, sources: [`payment:${hazer}`] });
    expect((await asA.page(`/project/?id=${id}`)).body).toContain(unissued);
  }

  // Taking the last one back brings its changes back as unissued
  expect(await setStatus(asA, next.id, "sent")).toMatchObject({ result: true });
  expect((await asA.page(`/project/?id=${id}`)).body).toContain("Unissued changes: -£59.16");
});

test("a change order says which dates changed, and what that does to the price", async ({ asA, tenants: { a } }) => {
  test.slow();
  const { id, assignments } = await project(asA, a, 3);
  await ok(asA, "/api/projects/assets/setPrice.php", { assetsAssignments: [assignments[1]], assetsAssignments_customPrice: "33.33" });
  await ok(asA, "/api/projects/assets/setDiscount.php", { assetsAssignments: [assignments[2]], assetsAssignments_discount: 12.5 });
  const quote = await generate(asA, id, "quote");
  await accept(asA, quote.id);
  const agreed = row(quote.id).documents_total;
  expect(agreed).toBe(3000 + 3333 + 2625);
  const [{ start, end }] = dbQuery<{ start: string; end: string }>("SELECT DATE_FORMAT(projects_dates_deliver_start, '%Y-%m-%d') start, DATE_FORMAT(projects_dates_deliver_end, '%Y-%m-%d') end FROM projects WHERE projects_id = ?", [id]);
  const later = (date: string, days: number) => new Date(Date.parse(date) + days * 86400000).toISOString().slice(0, 10);
  const deliver = (from: string, to: string) => ok(asA, "/api/projects/changeProjectDeliverDates.php", { projects_id: id, projects_dates_deliver_start: `${from} 09:00:00`, projects_dates_deliver_end: `${to} 18:00:00` });
  const page = async () => (await asA.page(`/project/?id=${id}`)).body;
  /** The rows about the dates, and the totals */
  const order = async () => {
    const { rows } = await printed(asA, id, "changeOrder", "&preview=1");
    const at = rows.indexOf("Dates changed");
    return { rows, dates: at === -1 ? [] : rows.slice(at + 1, rows.findIndex((line, i) => i > at && /^(Added|Removed|Changed|Previous Contract Total.*)$/.test(line))) };
  };
  await ok(asA, "/api/instances/editInstanceDocuments.php", { dateFormat: "Y-m-d", timeFormat: "H:i" });

  // The event's own times: nothing costs more, but the client is told
  await deliver(start, later(end, 0));
  expect(await page()).toContain("The project matches the contract.");
  await ok(asA, "/api/projects/changeProjectDates.php", { projects_id: id, projects_dates_use_start: `${start} 10:00:00`, projects_dates_use_end: `${end} 17:00:00` });
  expect(await page()).toContain("Unissued changes: £0.00, new dates");
  let made = await order();
  expect(made.dates).toHaveLength(3);
  expect(made.dates[0]).toContain(`${start} 10:00`);
  expect(made.dates[2]).toBe("The new dates don't change the price");
  expect(made.rows).toContain("Net Change | £0.00");

  // Two more days: £20.00 on one asset, £17.50 on the discounted one, and nothing on the one with its own price. A sale is apart from that
  await deliver(start, later(end, 2));
  await addSale(asA, id, "Batteries", "5.00");
  made = await order();
  expect(made.dates).toHaveLength(4);
  expect(made.dates.join("\n")).toMatch(new RegExp(`\\| ${end} 18:00 \\| ${later(end, 2)} 18:00`));
  expect(made.dates.at(-1)).toBe("Price effect of the new dates: +£37.50 (included in the lines below)");
  // The lines still have it, once, so the totals add up
  expect(made.rows).toEqual(expect.arrayContaining([`Previous Contract Total | £${agreed / 100}`, "Net Change | +£42.50", `Revised Contract Total | £${(agreed + 4250) / 100}`]));
  expect(made.rows.filter((line) => /^1 \|.*\+£/s.test(line)).map((line) => line.split("| ").at(-1)).sort()).toEqual(["+£17.50", "+£20.00", "+£5.00"]);

  // A quote from before the lengths were kept goes by its dates, and one without dates says nothing of them
  const stored = row(quote.id).documents_snapshot;
  const older = JSON.parse(stored);
  for (const line of older.lines) delete line.rates;
  for (const part of older.projects) { delete part.days; delete part.weeks; }
  dbQuery("UPDATE documents SET documents_snapshot = ? WHERE documents_id = ?", [JSON.stringify(older), quote.id]);
  expect((await order()).dates).toEqual(made.dates);
  for (const part of older.projects) for (const date of ["deliver", "start", "finish", "collect"]) delete part[date];
  dbQuery("UPDATE documents SET documents_snapshot = ? WHERE documents_id = ?", [JSON.stringify(older), quote.id]);
  expect((await order()).dates).toEqual([]);
  expect(await page()).toContain("Unissued changes: +£42.50<");
  dbQuery("UPDATE documents SET documents_snapshot = ? WHERE documents_id = ?", [stored, quote.id]);

  // Once it's accepted, the next one starts from the new dates
  const change = await generate(asA, id, "changeOrder");
  const snapshot = JSON.parse(row(change.id).documents_snapshot);
  expect(snapshot.datesEffect).toBe(3750);
  expect(agreed + snapshot.changes.reduce((sum: number, one: any) => sum + one.delta, 0)).toBe(await total(asA, id));
  await accept(asA, change.id);
  expect(await page()).toContain("The project matches the contract.");
  // A length of hire that's typed in doesn't go by the dates
  await ok(asA, "/api/projects/changeProjectFinanceDurationMaths.php", { projects_id: id, projects_dates_finances_days: 5, projects_dates_finances_weeks: 0 });
  await deliver(start, end);
  expect((await order()).dates.at(-1)).toBe("The new dates don't change the price");
});

test("crew and sub-projects are part of the contract", async ({ asA, tenants: { a } }) => {
  const [{ id }, child] = [await project(asA, a), await project(asA, a)];
  await ok(asA, "/api/projects/changeSubProject.php", { projects_id: child.id, projects_parent_project_id: id });
  const crew = async (person: string, fields = {}) => (await asA.api("/api/projects/crew/assign.php", {
    formData: formData({ projects_id: id, crewAssignments_comment: "", crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00", ...fields }), users: [person],
  })).json.response.crewAssignments[0] as number;
  const [one] = [await crew("Crew One"), await crew("Crew Two")];
  const quote = await generate(asA, id, "quote", "&subProjects=on");
  expect(row(quote.id).documents_total).toBe(96000);
  await accept(asA, quote.id);

  // Someone else doing the same job is the same to the client
  await ok(asA, "/api/projects/crew/unassign.php", { crewAssignments_id: one });
  await crew("Crew Three");
  expect((await compare(asA, id, quote.id, "current")).changes).toEqual([]);
  await crew("Crew Four", { crewAssignments_estimate: 1 });
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: child.assignments });
  const { rows, text } = await printed(asA, id, "changeOrder", "&preview=1");
  expect(rows.find((line) => line.includes("Stagehand"))).toMatch(/\(Estimate\)[\s\S]*\| \+£450\.00$/);
  expect(text).toContain("you will be billed for actual hours worked");
  expect(rows).toContain("Net Change | +£420.00");
  expect(text).not.toContain("Crew Four");
});

test("quotes from before revisions kept what they said still work", async ({ asA, tenants: { a } }) => {
  const { id } = await project(asA, a);
  const old = await generate(asA, id, "quote");
  dbQuery("UPDATE documents SET documents_snapshot = NULL, documents_total = NULL WHERE documents_id = ?", [old.id]);
  expect((await asA.page(`/project/?id=${id}`)).body).toContain(number(old.id));
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=quote&numbering=same&upload=true`)).body)).toContain("from before");
  expect((await asA.api("/api/projects/documents/compare.php", { projects_id: id, from: old.id, to: "current" })).json).toMatchObject({ result: false });
  await accept(asA, old.id);
  expect((await asA.page(`/project/?id=${id}`)).body).toContain("change orders can't be made from it");
  expect(problem((await asA.page(`/project/projectInvoice.php?id=${id}&type=changeOrder&preview=1`)).body)).toContain("from before");
  expect(number((await generate(asA, id, "quote")).id)).toBe(`${number(old.id)} R2`);
});

test("the generate form offers the money on quotes to those who can see quotes, and on invoices to those who can see payments", async ({ page, asA, tenants: { a, password } }) => {
  const { id } = await project(asA, a);
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (permissions: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions, a.positions.limited]);
  try {
    await cacheCdn(page.context());
    await login(page, a.users.limited.email, password);
    for (const [permission, offered] of [["PROJECTS:QUOTES:VIEW", "Quote"], ["PROJECTS:PROJECT_PAYMENTS:VIEW", "Invoice"]]) {
      allow(`${actions},${permission}`);
      for (const type of ["Quote", "Invoice", "Delivery Note"]) {
        await page.goto(`/project/?id=${id}`, { waitUntil: "domcontentloaded" });
        await page.locator('.nav-link[href="#file-view"]').click();
        await page.getByRole("button", { name: `Create ${type}`, exact: true }).click();
        await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${type}`);
        const finance = page.locator('#pdfGenerateModal input[name="finance"]');
        if (type === offered) await expect(finance).toBeEnabled();
        else if (type !== "Delivery Note") await expect(finance).toBeDisabled();
        await expect(finance).toBeVisible({ visible: type === offered });
      }
    }
  } finally {
    allow(actions);
  }
});

test("only those who can see quotes see their prices, compare them or open their PDFs and change orders", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const { id } = await project(asA, a);
  await addSale(asA, id, "Safety chain", "1.23");
  const quote = await generate(asA, id, "quote");
  await accept(asA, quote.id);
  await addSale(asA, id, "Gaffer tape", "5.00");
  const order = await generate(asA, id, "changeOrder");
  const page = (await asLimitedA.page(`/project/?id=${id}`)).body;
  expect(page).toContain(number(quote.id)); // In the project's log
  expect(page).not.toContain(`data-document="${quote.id}"`);
  expect(page, "they can still make one").toContain('data-quote="true"');
  for (const hidden of ["Contract total", "contractTrail", "£31.23", number(order.id), "documentAccept", "callSheetModal"]) expect(page, hidden).not.toContain(hidden);
  expect(succeeded(await asLimitedA.api("/api/projects/documents/compare.php", { projects_id: id, from: quote.id, to: "current" }))).toBe(false);
  expect((await store(asLimitedA, await make(asA, id, "changeOrder"))).result).toBe(false);
  for (const file of [quote.file, order.file]) for (const [session, allowed] of [[asA, true], [asLimitedA, false]] as const) expect(succeeded(await session.api("/api/file/index.php", { f: file }))).toBe(allowed);

  // With that permission alone: everything about the quote, but nothing about payments or what invoices come to
  await ok(asA, "/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: 1, payments_amount: "7.77", payments_date: "2037-01-01" }) });
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (permissions: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions, a.positions.limited]);
  const paper = async (type: string) => (await printed(asLimitedA, id, type, "&finance=on&sales=on&prices=on&paymentsReceived=on")).text;
  try {
    allow(`${actions},PROJECTS:QUOTES:VIEW`);
    const own = (await asLimitedA.page(`/project/?id=${id}`)).body;
    for (const shown of ["contractTrail", "£31.23", number(order.id), 'id="pdfMoneyOptions"', 'id="quoteCompareModal"']) expect(own, shown).toContain(shown);
    for (const hidden of ["£7.77", 'mr-2 documentAccept"', 'id="invoiceAccount"', 'id="pdfPaymentsReceivedOptions"', 'id="pdfLockDueDate"']) expect(own, hidden).not.toContain(hidden);
    for (const file of [quote.file, order.file]) expect(succeeded(await asLimitedA.api("/api/file/index.php", { f: file }))).toBe(true);
    expect((await compare(asLimitedA, id, quote.id, "current")).delta).toBe(500);
    expect(await paper("quote")).toContain("£36.23");
    expect(await paper("quote")).not.toContain("£7.77");
    expect(await paper("invoice")).not.toContain("£36.23");
    allow(`${actions},PROJECTS:PROJECT_PAYMENTS:VIEW`);
    expect(await paper("quote")).not.toContain("£36.23");
    expect(succeeded(await asLimitedA.api("/api/file/index.php", { f: quote.file }))).toBe(false);
    // Nor can they make a link that opens one
    for (const [more, shares] of [["", false], [",PROJECTS:QUOTES:VIEW", true]] as const) {
      allow(`${actions},FILES:FILE_ATTACHMENTS:EDIT:SHARING_SETTINGS${more}`);
      for (const file of [quote.file, order.file]) {
        await asLimitedA.api("/api/file/share.php", { s3files_id: file });
        expect(!!dbQuery<{ shareKey: string | null }>("SELECT s3files_shareKey shareKey FROM s3files WHERE s3files_id = ?", [file])[0].shareKey, more).toBe(shares);
      }
    }
    allow(`${actions},PROJECTS:PROJECT_PAYMENTS:VIEW,PROJECTS:QUOTES:VIEW`);
    expect(await paper("quote")).toContain("£7.77");
  } finally {
    allow(actions);
  }

  // A document can't be compared through another project, or a number of another business's be marked
  expect(succeeded(await asA.api("/api/projects/documents/compare.php", { projects_id: a.projectId, from: quote.id, to: "current" }))).toBe(false);
  expect(await setStatus(asA, b.quoteDocumentId, "accepted")).toMatchObject({ result: false });
  // Nor can another kind of document, or one of a deleted project
  expect(await setStatus(asA, a.purchaseOrderDocumentId, "accepted")).toMatchObject({ result: false });
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [id]);
  expect(await setStatus(asA, order.id, "accepted")).toMatchObject({ result: false });
});

test("from quote to accepted change order on the Documents tab", async ({ page, asA, tenants: { a, password } }) => {
  test.slow();
  const { id } = await project(asA, a);
  await generate(asA, id, "quote");
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const open = async () => {
    await page.goto(`/project/?id=${id}`);
    await openTab(page, "#file-view");
  };
  const card = page.locator("#projectQuotes");

  // Nothing has changed, so the same revision is offered; then a new one is
  await open();
  await card.getByRole("button", { name: "Create Quote" }).click();
  await expect(page.locator("#pdfNumberingSelect")).toHaveValue("same");
  await addSale(asA, id, "Gaffer tape", "5.00");
  await open();
  await card.getByRole("button", { name: "Create Quote" }).click();
  await expect(page.locator("#pdfNumberingSelect")).toHaveValue("revise");
  await expect(page.locator("#pdfNumberingProblem")).toContainText("has changed since");
  const [tab] = await Promise.all([page.waitForEvent("popup"), page.locator('#pdfGenerate button[name="upload"]').click()]);
  await tab.waitForEvent("close");

  await open();
  await card.locator("li").first().getByRole("button", { name: "What changed" }).click();
  await expect(page.locator('#quoteCompareResult tr[data-change="added"]')).toContainText("Gaffer tape");
  await page.locator("#quoteCompareModal .close").click();
  await expect(page.locator("#quoteCompareModal")).toBeHidden();
  await card.locator("li").first().getByRole("button", { name: "Mark as accepted" }).click();
  await page.locator("#documentAcceptName").fill("Client Person");
  await Promise.all([page.waitForEvent("load"), page.locator("#documentAcceptForm button[type=submit]").click()]);
  await expect(page.locator("#contractTotal")).toHaveText("£35.00");

  await addSale(asA, id, "Batteries", "20.00", 3);
  await open();
  await expect(page.locator("#contractUnissued")).toContainText("+£60.00");
  await page.locator("#contractUnissued").getByRole("button", { name: "Create change order" }).click();
  const [order] = await Promise.all([page.waitForEvent("popup"), page.locator('#changeOrderModal button[name="upload"]').click()]);
  await order.waitForEvent("close");
  await open();
  await expect(card.locator("li").first()).toContainText("CO-");
  await card.locator("li").first().getByRole("button", { name: "Mark as accepted" }).click();
  await page.locator("#documentAcceptName").fill("Client Person");
  await Promise.all([page.waitForEvent("load"), page.locator("#documentAcceptForm button[type=submit]").click()]);
  await expect(page.locator("#contractTotal")).toHaveText("£95.00");
  expect(errors).toEqual([]);
});
