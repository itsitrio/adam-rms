import { cacheCdn } from "../cdn";
import { generate, make, storeFiles } from "../documents";
import { BASE_URL, TEST_USER } from "../env";
import { assign, newAsset, newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, mentions, newSession, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * Importing the documents from before they were numbered (server/importDocuments.php), and the business's users filling in
 * what those say and locking them (src/common/libs/Documents/documentImport.php). The old PDFs are only rows of s3files, as
 * they were stored then. Amounts are in pence, and an asset is £30.00 for the three days of the projects here.
 */

const FILE = { quote: 21, invoice: 20, deliveryNote: 22 } as const;
type Type = keyof typeof FILE;
type Row = Record<string, any>;
let admin: Session;
let restore: () => void;
let actions: string;

test.beforeAll(async ({ playwright, seeded: { a, b } }) => {
  restore = storeFiles();
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/server/instances.php"); // Its first page chooses a business for it
  // What other tests left
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = '2020-01-01 00:00:00' WHERE s3files_meta_type IN (20, 21, 22) AND s3files_meta_deleteOn IS NULL AND instances_id IN (?, ?)", [a.instanceId, b.instanceId]);
  actions = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].actions;
});
test.afterAll(async ({ seeded: { a, b } }) => {
  dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  dbQuery("DELETE FROM documents WHERE documents_imported IS NOT NULL AND instances_id IN (?, ?) AND NOT documents_number <=> 9000003 AND NOT documents_number <=> 9000004", [a.instanceId, b.instanceId]);
  await admin.request.dispose();
  restore();
});

let day = 0;
/** A project with `count` assets on it, each £30.00 */
async function project(session: Session, t: Tenant, count = 1) {
  const month = `2037-${String(1 + Math.floor(day / 7)).padStart(2, "0")}`, start = 1 + (day++ % 7) * 4;
  const date = (offset: number) => `${month}-${String(start + offset).padStart(2, "0")}`;
  const id = await newProject(session, t, t.users.full.id, { start: `${date(0)} 09:00:00`, end: `${date(2)} 18:00:00` });
  for (let i = 0; i < count; i++) expect((await assign(session, t, id, await newAsset(session, t))).json).toMatchObject({ result: true });
  return id;
}
/** A PDF as it was stored before documents were numbered. Returns its s3files_id */
function pdf(t: Tenant, projectId: number, type: Type, date: string, values: Row = {}) {
  const row = {
    instances_id: t.instanceId, s3files_path: "e2e", s3files_name: `Old ${type} ${date}`, s3files_filename: `old-${type}`, s3files_extension: "pdf", s3files_meta_type: FILE[type], s3files_meta_subType: projectId,
    s3files_meta_size: 1, s3files_meta_physicallyStored: 1, s3files_meta_uploaded: `${date} 10:20:30`, users_userid: t.users.limited.id, s3files_storage: "Local", ...values,
  };
  dbQuery(`INSERT INTO s3files (${Object.keys(row).join(", ")}) VALUES (${Object.keys(row).map(() => "?").join(", ")})`, Object.values(row));
  return dbQuery<{ id: number }>("SELECT MAX(s3files_id) id FROM s3files")[0].id;
}
const run = async (t: Tenant, numbering: string, session = admin) => (await session.api("/api/server/importDocuments.php", { instances_id: t.instanceId, numbering })).json;
const row = (id: number) => dbQuery<Row>("SELECT * FROM documents WHERE documents_id = ?", [id])[0];
const documentOf = (file: number) => dbQuery<Row>("SELECT * FROM documents WHERE s3files_id = ?", [file]);
/** Imports PDFs. Returns their documents_id */
async function imported(t: Tenant, numbering: "next" | "none", ...files: number[]) {
  expect(await run(t, numbering)).toMatchObject({ result: true });
  return files.map((file) => documentOf(file)[0].documents_id as number);
}
const save = async (session: Session, id: number, fields: Params) => (await session.api("/api/projects/documents/saveImported.php", { documents_id: id, ...fields })).json;
const lock = async (session: Session, id: number) => (await session.api("/api/projects/documents/lockImported.php", { documents_id: id })).json;
const unlock = async (t: Tenant, id: number, session = admin) => (await session.api("/api/server/unlockDocument.php", { instances_id: t.instanceId, documents_id: id })).json;
const remove = async (session: Session, id: number) => (await session.api("/api/projects/documents/deleteImported.php", { documents_id: id })).json;
const invoice = (more: Params = {}) => ({ date: "2023-05-04", total: "60.00", status: "sent", kind: "partial", billed: "20.00", due: "2023-06-01", ...more });
const remaining = async (session: Session, projects_id: number) => (await session.api("/api/projects/documents/invoiceChoices.php", { projects_id })).json.response.remaining as number;
/** The figures of the project's budget vs actual, in pence */
async function revenue(session: Session, id: number) {
  const { body } = await session.page(`/project/?id=${id}`);
  return Object.fromEntries([...(body.split('id="budgetRevenue"')[1] ?? "").matchAll(/data-figure="(\w+)" data-amount="(-?\d+)"/g)].map(([, figure, amount]) => [figure, Number(amount)]));
}
const tab = async (session: Session, id: number) => (await session.page(`/project/?id=${id}`)).body;
const list = async (session: Session, query: string) => (await session.page(`/documents.php?${query}&format=csv`)).body;

test("the page counts what there is to import, and a run gives each PDF a number after those there are, once", async ({ asA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  const theirs = pdf(b, b.projectId, "quote", "2021-01-01");
  const files = [pdf(a, id, "invoice", "2023-03-01"), pdf(a, id, "quote", "2022-01-05"), pdf(a, id, "quote", "2023-02-01"), pdf(a, id, "deliveryNote", "2023-04-01")];
  // Neither a deleted PDF nor one that has gone is imported, nor one of a deleted project
  const not = [pdf(a, id, "quote", "2022-01-01", { s3files_meta_deleteOn: "2023-01-01 00:00:00" }), pdf(a, id, "quote", "2022-01-01", { s3files_meta_physicallyStored: 0 })];
  const gone = await project(asA, a, 0);
  not.push(pdf(a, gone, "quote", "2022-01-01"));
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [gone]);
  // Nor the PDF that was replaced when a document was generated again as the same revision
  const made = await generate(asA, id, "quote");
  not.push(pdf(a, id, "quote", "2024-01-01", { s3files_name: `${row(made.id).documents_prefix}${row(made.id).documents_number} - v1` }));

  const url = `/server/importDocuments.php?id=${a.instanceId}`;
  const { body } = await admin.page(url);
  const found = Object.fromEntries([...body.matchAll(/<tr data-type="(\w+)"><td>[^<]*<\/td><td class="text-right">(\d+)<\/td><td>([^<]*)<\/td><td>([^<]*)</g)].map(([, type, ...rest]) => [type, rest]));
  expect([found.quote[0], found.invoice[0], found.deliveryNote[0]]).toEqual(["2", "1", "1"]);
  expect(found.quote[1]).toContain("2022");
  expect(found.quote[2]).toContain("2023");
  expect(body).toMatch(/id="importCopies">1</);
  const [{ n }] = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM documents WHERE instances_id = ? AND documents_number IS NOT NULL AND documents_reserved = 0 AND documents_deleted = 0", [a.instanceId]);
  expect(body.match(/id="importNumbered">([\d,]+)</)?.[1].replace(",", "")).toBe(String(n));

  expect(await run(a, "sideways")).toMatchObject({ result: false });
  expect(await run(a, "next")).toMatchObject({ result: true, response: { quote: 2, invoice: 1, deliveryNote: 1 } });
  const first = row(made.id).documents_number;
  // Oldest first, each with its project, PDF, date and who made it
  for (const [file, number, prefix, date] of [[files[1], 1, "Q-", "2022-01-05"], [files[2], 2, "Q-", "2023-02-01"], [files[0], 3, "INV-", "2023-03-01"], [files[3], 4, "DN-", "2023-04-01"]] as const) {
    const documents = documentOf(file);
    expect(documents).toHaveLength(1);
    expect(documents[0]).toMatchObject({ documents_number: first + number, documents_prefix: prefix, documents_revision: 1, projects_id: id, instances_id: a.instanceId, users_userid: a.users.limited.id, documents_locked: null, documents_total: null, documents_status: null });
    expect(documents[0].documents_imported).not.toBeNull();
    expect(dbQuery("SELECT 1 FROM documents WHERE documents_id = ? AND documents_created = ?", [documents[0].documents_id, `${date} 10:20:30`])).toHaveLength(1);
  }
  for (const file of [...not, theirs]) expect(documentOf(file)).toEqual([]);
  // The numbers the business takes next are after those
  expect(row((await generate(asA, id, "deliveryNote")).id).documents_number).toBe(first + 5);

  const [audit] = dbQuery<Row>("SELECT * FROM auditLog WHERE auditLog_actionType = 'IMPORT-DOCUMENTS' ORDER BY auditLog_id DESC LIMIT 1");
  expect(audit.auditLog_actionData).toContain(`(business ${a.instanceId}), numbered after whatever exists. Quotes: 2, invoices: 1, delivery notes: 1`);
  expect(dbQuery("SELECT 1 FROM users WHERE users_userid = ? AND users_email = ?", [audit.users_userid, TEST_USER.email])).toHaveLength(1);

  expect(await run(a, "none")).toMatchObject({ result: true, response: { quote: 0, invoice: 0, deliveryNote: 0 } });
  expect((await admin.page(url)).body).toContain('id="importNothing"');
  const later = pdf(a, id, "invoice", "2020-03-01");
  expect(await run(a, "next")).toMatchObject({ result: true, response: { quote: 0, invoice: 1, deliveryNote: 0 } });
  expect(documentOf(later)[0].documents_number).toBe(first + 6);

  // The Documents tab lists each once, in its card
  const page = await tab(asA, id);
  for (const file of files) expect(page.split(`data-imported="${documentOf(file)[0].documents_id}" data-type`).length - 1, "Edit, and Confirm and lock").toBe(2);
  expect(page.match(/DN-\d+ - Old deliveryNote 2023-04-01/g)).toHaveLength(1);
  for (const file of [files[1], files[2]]) expect(page.split(`<li data-document="${documentOf(file)[0].documents_id}"`)).toHaveLength(2);
  expect(page.split(`<li data-invoice="${documentOf(files[0])[0].documents_id}"`)).toHaveLength(2);
});

test("only someone with the server permission can see the page, import or unlock", async ({ asA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  const file = pdf(a, id, "deliveryNote", "2023-04-01");
  expect(mentions(await asA.page(`/server/importDocuments.php?id=${a.instanceId}`), "Oops! Page not found.")).toBe(true);
  expect(await run(a, "next", asA)).toMatchObject({ result: false });
  expect(documentOf(file)).toEqual([]);
  const [document] = await imported(a, "none", file);
  expect(await lock(asA, document)).toMatchObject({ result: true });
  expect(await unlock(a, document, asA)).toMatchObject({ result: false });
  expect(await unlock(b, document)).toMatchObject({ result: false }); // It isn't that business's
  expect(row(document).documents_locked).not.toBeNull();
  // Neither works for a business that has been deleted
  dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [b.instanceId]);
  try {
    expect(await run(b, "next")).toMatchObject({ result: false });
    expect(mentions(await admin.page(`/server/importDocuments.php?id=${b.instanceId}`), "Oops! Page not found.")).toBe(true);
  } finally {
    dbQuery("UPDATE instances SET instances_deleted = 0 WHERE instances_id = ?", [b.instanceId]);
  }
});

test("without numbers they are listed as Imported with their date, and found by project but not number", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 0);
  const name = `Unnumbered ${id}`;
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, id]);
  const [quote, bill, note] = await imported(a, "none", pdf(a, id, "quote", "2019-01-05"), pdf(a, id, "invoice", "2019-02-05"), pdf(a, id, "deliveryNote", "2019-03-05"));
  for (const document of [quote, bill, note]) expect(row(document).documents_number).toBeNull();
  const query = "from=2019-01-01&to=2019-12-31";
  for (const sort of ["", "&sort=number", "&sort=date"]) {
    const csv = await list(asA, `${query}${sort}`);
    expect(csv.match(new RegExp(name, "g"))).toHaveLength(3);
    expect(csv.match(/Imported, not locked/g)).toHaveLength(3);
  }
  expect((await list(asA, `q=${encodeURIComponent(name)}`)).match(new RegExp(name, "g"))).toHaveLength(3);
  const page = (await asA.page(`/documents.php?${query}`)).body;
  expect(page.match(/>Imported (?!<)[^<]*2019/g)).toHaveLength(3);
  expect(page.match(/data-type="\w+" data-name="[^"]*">Edit</g)).toHaveLength(3);
  // The filter leaves out those that are locked
  expect(await lock(asA, note)).toMatchObject({ result: true });
  expect((await list(asA, `${query}&imported=unlocked`)).match(new RegExp(name, "g"))).toHaveLength(2);
  expect((await list(asA, query)).match(new RegExp(name, "g"))).toHaveLength(3);
  // The next quote isn't a revision of one without a number
  const made = await generate(asA, id, "quote");
  expect(row(made.id)).toMatchObject({ documents_revision: 1 });
  expect(row(made.id).documents_number).not.toBeNull();
});

test("an invoice counts nowhere until it is locked, and then as one made here does", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 2);
  const [bill] = await imported(a, "next", pdf(a, id, "invoice", "2023-05-01"));
  const name = `INV-${row(bill).documents_number}`;
  expect(await lock(asA, bill)).toMatchObject({ result: false, error: { message: `Edit ${name} and enter its total, kind, amount billed, status first` } });
  expect(await save(asA, bill, { date: "2023-05-04" })).toMatchObject({ result: true }); // Part finished
  for (const [wrong, says] of [[{ date: "2999-01-01" }, "future"], [{ date: "soon" }, "date it was made"], [{ total: "lots" }, "total as an amount"], [{ billed: "60.01" }, "more than its total"], [{ kind: "some" }, "kind"], [{ status: "paid" }, "Status"], [{ status: "void" }, "why it is void"], [{ due: "x" }, "due"]] as const)
    expect((await save(asA, bill, invoice(wrong))).error?.message, JSON.stringify(wrong)).toContain(says);
  expect(await save(asA, bill, invoice())).toMatchObject({ result: true });
  expect(row(bill)).toMatchObject({ documents_total: 2000, documents_statedTotal: 6000, documents_kind: "partial", documents_status: "sent" });
  // Its status can't be changed as for others
  expect((await asA.api("/api/projects/documents/setInvoiceStatus.php", { documents_id: bill, status: "void", reason: "x" })).json).toMatchObject({ result: false });

  const accounting = async () => (await asA.page("/reports/accounting.php?format=csv&period=custom&start=2023-05-04&end=2023-05-04")).body;
  expect(await remaining(asA, id)).toBe(6000);
  expect(await revenue(asA, id)).toMatchObject({ invoiced: 0 });
  expect(await accounting()).not.toContain(name);
  expect(await tab(asA, id)).toContain('id="invoicesUnlocked"');

  expect(await lock(asA, bill)).toMatchObject({ result: true });
  expect(await remaining(asA, id)).toBe(4000);
  expect(await revenue(asA, id)).toMatchObject({ invoiced: 2000 });
  expect(await accounting()).toContain(name);
  const page = await tab(asA, id);
  expect(page).not.toContain('id="invoicesUnlocked"');
  expect(page).toContain(">Imported</span>");
  expect(page).not.toContain(`data-imported="${bill}"`);
  // It can't be edited, nor made again
  expect(await save(asA, bill, invoice({ total: "1.00" }))).toMatchObject({ result: false });
  expect(await lock(asA, bill)).toMatchObject({ result: false });
  // The final invoice takes it off
  const final = await generate(asA, id, "invoice", "&invoiceKind=final");
  expect(row(final.id).documents_total).toBe(4000);
  expect(await remaining(asA, id)).toBe(0);
  expect(dbQuery("SELECT 1 FROM auditLog WHERE projects_id = ? AND auditLog_actionData LIKE 'Confirmed and locked %'", [id])).toHaveLength(1);
});

test("only a server admin can unlock one, which takes it out of the figures again", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 1);
  const [bill] = await imported(a, "next", pdf(a, id, "invoice", "2023-05-01"));
  // It says more than the project does now
  expect(await save(asA, bill, invoice({ kind: "full", total: "45.00", billed: "" }))).toMatchObject({ result: true });
  expect(await lock(asA, bill)).toMatchObject({ result: true });
  expect(row(bill).documents_total).toBe(4500);
  const billed = JSON.parse(row(bill).documents_snapshot).invoice.billed as { key: string; amount: number }[];
  expect(billed.map((line) => line.amount)).toEqual([3000, 1500]);
  expect(await unlock(a, bill, asA)).toMatchObject({ result: false });
  expect((await admin.page(`/server/importDocuments.php?id=${a.instanceId}`)).body).toContain(`<tr data-document="${bill}">`);
  expect(await unlock(a, bill)).toMatchObject({ result: true });
  expect(row(bill)).toMatchObject({ documents_locked: null, documents_snapshot: null, documents_statedTotal: 4500 });
  expect(await revenue(asA, id)).toMatchObject({ invoiced: 0 });
  expect(await remaining(asA, id)).toBe(3000);
  expect(dbQuery("SELECT 1 FROM auditLog WHERE projects_id = ? AND auditLog_actionData LIKE 'Unlocked %'", [id])).toHaveLength(1);
  expect(await save(asA, bill, invoice({ kind: "full", total: "30.00" }))).toMatchObject({ result: true });
  expect(await lock(asA, bill)).toMatchObject({ result: true });
  expect(await remaining(asA, id)).toBe(0);
});

test("a quote can be filled from the project as it is now, accepted, and compared with later revisions", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 1);
  const [quote] = await imported(a, "next", pdf(a, id, "quote", "2023-05-01"));
  const fill = async (more: Params = {}) => (await asA.api("/api/projects/documents/imported.php", { documents_id: quote, ...more })).json.response;
  expect(await fill()).toMatchObject({ date: "2023-05-01", total: "", status: "", lines: null });
  const lines = await fill({ fromProject: 1 });
  expect(lines).toMatchObject({ total: 3000, totalTyped: "30.00" });
  expect(row(quote).documents_snapshot).toBeNull(); // Not until it is saved
  const fields = { date: "2023-05-01", total: "99.00", status: "accepted", acceptedDate: "2023-05-02", acceptedName: "Sam", lines: "project" };
  expect((await save(asA, quote, { ...fields, hash: "x" })).error.message).toContain("project has changed");
  expect((await save(asA, quote, { ...fields, hash: lines.hash, acceptedName: "" })).error.message).toContain("who accepted it");
  expect(await save(asA, quote, { ...fields, hash: lines.hash })).toMatchObject({ result: true });
  expect(row(quote)).toMatchObject({ documents_total: 3000, documents_status: "accepted", documents_acceptedName: "Sam" });
  expect(row(quote).documents_searchText).toContain(`${a.marker} asset type`);
  // It isn't the contract until it is locked
  const basis = async () => (await make(asA, id, "changeOrder")).body;
  expect(await basis()).toContain("pdfProblem");
  expect((await asA.api("/api/projects/documents/setStatus.php", { documents_id: quote, status: "declined" })).json).toMatchObject({ result: false });
  expect(await lock(asA, quote)).toMatchObject({ result: true });

  expect((await assign(asA, a, id, await newAsset(asA, a))).json).toMatchObject({ result: true });
  const { json } = await asA.api("/api/projects/documents/compare.php", { projects_id: id, from: quote, to: "current" });
  expect(json).toMatchObject({ result: true });
  expect(JSON.stringify(json.response)).toContain(`${a.marker} asset type`);
  expect(await basis()).not.toContain('id="pdfProblem"');
  // The next one is a revision of it
  const next = await generate(asA, id, "quote");
  expect(row(next.id)).toMatchObject({ documents_number: row(quote).documents_number, documents_revision: 2 });
});

test("quotes can be put together as revisions of one, with a number or without", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 0);
  for (const numbering of ["next", "none"] as const) {
    const documents = await imported(a, numbering, pdf(a, id, "quote", "2018-01-03"), pdf(a, id, "quote", "2018-01-01"), pdf(a, id, "quote", "2018-01-02"));
    const [late, early, middle] = documents;
    const together = (document: number) => row(document).documents_number ?? row(document).documents_importGroup;
    const set = (document: number, revisions: number[], date = String(row(document).documents_created).slice(0, 10)) => save(asA, document, { date, total: "10.00", status: "sent", revisions: revisions.join(",") });
    const before = row(late).documents_number;
    const dates: Record<number, string> = { [late]: "2018-01-03", [early]: "2018-01-01", [middle]: "2018-01-02" };
    expect(await set(late, [early, middle], dates[late])).toMatchObject({ result: true });
    expect([early, middle, late].map((document) => row(document).documents_revision)).toEqual([1, 2, 3]);
    expect(new Set(documents.map(together)).size).toBe(1);
    if (numbering === "next") expect(row(early).documents_number).toBe(before);
    else expect(row(early)).toMatchObject({ documents_number: null, documents_importGroup: Math.min(...documents) });
    // They follow their dates
    expect(await save(asA, early, { date: "2018-02-01" })).toMatchObject({ result: true });
    expect([middle, late, early].map((document) => row(document).documents_revision)).toEqual([1, 2, 3]);
    // One can be taken out again
    expect(await set(middle, [], dates[middle])).toMatchObject({ result: true });
    expect(row(middle).documents_revision).toBe(1);
    expect(together(late)).toBe(together(early));
    if (numbering === "next") expect(row(middle).documents_number).not.toBe(row(late).documents_number);
    // Not once one of them is locked
    expect(await set(late, [early], dates[late])).toMatchObject({ result: true });
    expect(await lock(asA, late)).toMatchObject({ result: true });
    expect((await set(early, [middle], "2018-02-01")).error.message).toContain("Another revision of this quote is locked");
    expect((await set(middle, [late], dates[middle])).result).toBe(false);
    expect((await asA.page(`/project/?id=${id}`)).status).toBe(200);
  }
});

test("one can be deleted, which leaves its PDF, takes it out of the figures and isn't undone by importing again", async ({ playwright, seeded, asA, tenants: { a, b } }) => {
  const id = await project(asA, a, 2);
  const name = `Deleted ${id}`;
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, id]);
  const files = [pdf(a, id, "invoice", "2016-05-01"), pdf(a, id, "invoice", "2016-05-02"), pdf(a, id, "deliveryNote", "2016-05-03")];
  const [open, locked, note] = await imported(a, "next", ...files);
  const listed = async () => (await list(asA, "from=2016-01-01&to=2016-12-31")).match(new RegExp(name, "g"))?.length ?? 0;
  expect(await save(asA, locked, invoice({ date: "2016-05-02" }))).toMatchObject({ result: true });
  expect(await lock(asA, locked)).toMatchObject({ result: true });
  expect(await remaining(asA, id)).toBe(4000);
  expect(await listed()).toBe(3);
  const listing = await tab(asA, id);
  expect(listing.match(/importedDelete" data-id=/g)).toHaveLength(3);
  expect(listing.match(/>Confirm and lock<\/button>\s*<button[^>]*importedDelete"/g), "Delete is on the line of the other buttons").toHaveLength(2);
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, seeded.password);
  expect(await remove(asB, open)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  await asB.request.dispose();

  // Not while a payment is for it, until that is moved
  const payment = (await asA.api("/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_amount: "5.00", payments_type: 1, payments_date: "2024-02-01", documents_id: locked }) })).json;
  expect(payment).toMatchObject({ result: true });
  expect((await remove(asA, locked)).error.message).toContain("Move them");
  expect(row(locked).documents_deleted).toBe(0);
  const [{ payments_id }] = dbQuery<Row>("SELECT payments_id FROM payments WHERE documents_id = ?", [locked]);
  expect((await asA.api("/api/projects/editPayment.php", { formData: formData({ payments_id, payments_amount: "5.00", documents_id: "" }) })).json).toMatchObject({ result: true });

  for (const document of [open, locked, note]) expect(await remove(asA, document)).toMatchObject({ result: true });
  expect(await remove(asA, open)).toMatchObject({ result: false }); // It has been already
  expect(await lock(asA, open)).toMatchObject({ result: false });
  expect(await listed()).toBe(0);
  expect(await list(asA, `q=INV-${row(locked).documents_number}`)).not.toContain(name);
  expect(await remaining(asA, id)).toBe(6000);
  expect(await revenue(asA, id)).toMatchObject({ invoiced: 0, received: 500 });
  expect((await asA.page("/reports/accounting.php?format=csv&period=custom&start=2016-05-01&end=2016-05-03")).body).not.toContain(`INV-${row(locked).documents_number}`);
  const page = await tab(asA, id);
  expect(page).not.toMatch(/importedDelete" data-id=/);
  for (const file of files) expect(page).toContain(`<li data-file="${file}">`);
  expect(dbQuery("SELECT 1 FROM auditLog WHERE projects_id = ? AND auditLog_actionData LIKE 'Deleted %'", [id])).toHaveLength(3);

  // Importing again leaves them, and says so. The invoice made instead bills everything, with a number of its own
  expect(await run(a, "next")).toMatchObject({ result: true, response: { quote: 0, invoice: 0, deliveryNote: 0 } });
  for (const file of files) expect(documentOf(file)).toMatchObject([{ documents_deleted: 1 }]);
  expect((await admin.page(`/server/importDocuments.php?id=${a.instanceId}`)).body).toMatch(/id="importDeleted">[1-9]/);
  const made = await generate(asA, id, "invoice");
  expect(row(made.id)).toMatchObject({ documents_total: 6000, documents_revision: 1 });
  expect(row(made.id).documents_number).toBeGreaterThan(row(note).documents_number);
  // One made here can't be deleted
  expect(await remove(asA, Number(made.id))).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(row(made.id).documents_deleted).toBe(0);
});

test("a deleted quote keeps its number and revision, and can't be deleted from under a change order", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, 1);
  const [first, second, third] = await imported(a, "next", pdf(a, id, "quote", "2015-01-01"), pdf(a, id, "quote", "2015-01-02"), pdf(a, id, "quote", "2015-01-03"));
  const fields = { total: "30.00", status: "sent" };
  expect(await save(asA, first, { ...fields, date: "2015-01-01", revisions: String(second) })).toMatchObject({ result: true });
  expect(await remove(asA, second)).toMatchObject({ result: true });
  // Another takes the revision after it, whether it was imported or is made here
  expect(await save(asA, first, { ...fields, date: "2015-01-01", revisions: String(third) })).toMatchObject({ result: true });
  expect(row(third)).toMatchObject({ documents_number: row(first).documents_number, documents_revision: 3 });
  expect(await save(asA, third, { ...fields, date: "2015-01-03" })).toMatchObject({ result: true });
  for (const document of [first, third]) expect(await lock(asA, document)).toMatchObject({ result: true });
  expect(await remove(asA, third)).toMatchObject({ result: true });
  const quote = await generate(asA, id, "quote");
  expect(row(quote.id)).toMatchObject({ documents_number: row(first).documents_number, documents_revision: 4 });
  // As if it had been accepted on top of the first
  dbQuery("UPDATE documents SET documents_type = 'changeOrder', documents_status = 'accepted', documents_basedOn = ? WHERE documents_id = ?", [first, quote.id]);
  expect((await remove(asA, first)).error.message).toContain("accepted on top of this");
  dbQuery("UPDATE documents SET documents_status = 'declined' WHERE documents_id = ?", [quote.id]);
  expect(await remove(asA, first)).toMatchObject({ result: true });
});

test("someone who can't see what clients are charged can only see to delivery notes", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a, 0);
  const [bill, note] = await imported(a, "next", pdf(a, id, "invoice", "2023-05-01"), pdf(a, id, "deliveryNote", "2023-05-01"));
  const allow = (permissions: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions, a.positions.limited]);
  allow("PROJECTS:VIEW");
  for (const endpoint of ["imported", "saveImported", "lockImported"]) expect((await asLimitedA.api(`/api/projects/documents/${endpoint}.php`, { documents_id: bill, date: "2023-05-01" })).json, endpoint).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect(await save(asLimitedA, note, { date: "2023-05-02" })).toMatchObject({ result: true });
  expect(await lock(asLimitedA, note)).toMatchObject({ result: true });
  // Deleting any of them needs what making an invoice void does, and for an invoice seeing what clients are charged
  expect(await remove(asLimitedA, note)).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  allow("PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:DELETE");
  expect(await remove(asLimitedA, bill)).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect(await remove(asLimitedA, note)).toMatchObject({ result: true });
  // Making an invoice void needs what doing that to any other does
  allow("PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:VIEW,PROJECTS:PROJECT_PAYMENTS:CREATE");
  expect((await save(asLimitedA, bill, invoice({ status: "void", voidReason: "Wrong" }))).error.message).toContain("permission");
  expect(await save(asLimitedA, bill, invoice())).toMatchObject({ result: true });
  expect(await save(asA, bill, invoice({ status: "void", voidReason: "Wrong" }))).toMatchObject({ result: true });
  expect(await lock(asA, bill)).toMatchObject({ result: true });
  expect(await revenue(asA, id)).toMatchObject({ invoiced: 0 });
});

test("the server admin imports, and the business edits, fills in and locks, in the browser", async ({ browser, asA, tenants: { a } }) => {
  const id = await project(asA, a, 1);
  const file = pdf(a, id, "invoice", "2017-05-01");
  const open = async (session: Session) => {
    const context = await browser.newContext();
    await context.addCookies((await session.request.storageState()).cookies);
    const page = await context.newPage();
    await cacheCdn(page);
    return page;
  };
  const server = await open(admin);
  await server.goto(`/server/importDocuments.php?id=${a.instanceId}`);
  await server.getByLabel("Numbered after whatever exists").check();
  await server.getByRole("button", { name: /^Import 1 document/ }).click();
  await server.locator(".bootbox .btn-primary").click();
  await expect(server.locator(".bootbox-alert")).toContainText("invoices: 1");
  await server.context().close();

  const [{ documents_id: bill, documents_number: number }] = documentOf(file);
  const page = await open(asA);
  await page.goto("/documents.php?imported=unlocked&from=2017-01-01&to=2017-12-31");
  await page.locator(`.importedEdit[data-imported="${bill}"]`).click();
  const modal = page.locator("#importedModal");
  await expect(modal).toContainText(`Edit INV-${number}`);
  await modal.getByRole("button", { name: "Fill from the project as it is now" }).click();
  await expect(modal.locator("#importedLinesNote")).toContainText("may have changed since the PDF was made");
  await expect(modal.locator("#importedTotal")).toHaveValue("30.00");
  await modal.getByLabel("Status").selectOption("sent");
  await modal.getByLabel("Kind").selectOption("full");
  await expect(modal.locator("#importedBilled")).toBeHidden();
  await modal.getByRole("button", { name: "Save, confirm and lock" }).click();
  const confirm = page.locator(".bootbox-confirm");
  await expect(confirm).toContainText("invoiced and outstanding figures");
  await confirm.getByRole("button", { name: "Confirm and lock" }).click();
  await expect(page.locator(".importedEdit")).toHaveCount(0);
  expect(row(bill)).toMatchObject({ documents_total: 3000, documents_kind: "full" });
  expect(row(bill).documents_locked).not.toBeNull();
  // The Documents tab has the same dialog
  await imported(a, "next", pdf(a, id, "deliveryNote", "2017-05-02"));
  await page.goto(`/project/?id=${id}`);
  await openTab(page, "#file-view");
  await page.locator(".importedLock").click();
  await page.locator(".bootbox-confirm .btn-success").click();
  await expect(page.locator(".importedLock")).toHaveCount(0);
  await openTab(page, "#file-view");
  await page.locator(`.importedDelete[data-id="${bill}"]`).click();
  await expect(page.locator(".bootbox-confirm")).toContainText("invoiced amount");
  await page.locator(".bootbox-confirm .btn-danger").click();
  await expect(page.locator(".importedDelete")).toHaveCount(1); // The delivery note's
  expect(row(bill).documents_deleted).toBe(1);
  await page.context().close();
});
