import { cacheCdn } from "../cdn";
import { generate, storeFiles } from "../documents";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { newProject } from "../projects";
import { dbQuery, expect, newSession, type Session, test, type Tenant } from "../tenants";

/**
 * Finding documents (documents.php and the search box in the top bar, src/common/libs/Documents/documentSearch.php): by
 * number however it is typed, by the filters, and only those the user may open. The documents are put in the database by
 * themselves, dated 2035 so that a date range finds these and no others. Those the app makes have a test of their own.
 */

const YEAR = "from=2035-01-01&to=2035-12-31";
const QUOTE = 7100001, INVOICE = 7100002, VOID = 7100003, DELIVERY = 7100004, CHANGE = 7100005, UNTAKEN = 7100006, DELETED = 7100007, ORDER = 7100008;
let project: number;
let purchaseOrder: number;
let file: number;
let actions: string;

function add(t: Tenant, number: number, type: string, prefix: string, date: string, values: Record<string, unknown> = {}) {
  const row = {
    instances_id: t.instanceId, documents_type: type, documents_prefix: prefix, documents_number: number, documents_revision: 1, projects_id: project,
    users_userid: t.users.full.id, documents_created: `${date} 12:00:00`, documents_reserved: 0, documents_deleted: 0, ...values,
  };
  dbQuery(`INSERT INTO documents (${Object.keys(row).join(", ")}) VALUES (${Object.keys(row).map(() => "?").join(", ")})`, Object.values(row));
  return dbQuery<{ id: number }>("SELECT documents_id id FROM documents WHERE instances_id = ? AND documents_number = ? ORDER BY documents_id DESC LIMIT 1", [t.instanceId, number])[0].id;
}
const clear = () => dbQuery("DELETE FROM documents WHERE documents_number BETWEEN 7100000 AND 7199999");
const allow = (t: Tenant, permissions: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions, t.positions.limited]);

test.beforeAll(async ({ seeded: { a, b }, asA }) => {
  dbQuery("UPDATE purchaseOrders SET documents_id = NULL WHERE documents_id IN (SELECT documents_id FROM documents WHERE documents_number BETWEEN 7100000 AND 7199999)");
  clear();
  actions = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].actions;
  project = await newProject(asA, a, a.users.full.id, { start: "2035-06-01 09:00", end: "2035-06-02 09:00" });
  dbQuery("UPDATE projects SET projects_name = 'Finding project', clients_id = ? WHERE projects_id = ?", [a.clientId, project]);
  dbQuery("INSERT INTO s3files (s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_meta_type, s3files_meta_subType, s3files_meta_size, s3files_meta_physicallyStored, instances_id) VALUES ('e2e', 'e2e', 'finding', 'pdf', 21, ?, 1, 1, ?)", [project, a.instanceId]);
  file = dbQuery<{ id: number }>("SELECT MAX(s3files_id) id FROM s3files WHERE s3files_filename = 'finding'")[0].id;
  add(a, QUOTE, "quote", "OLDQ-", "2035-01-10", { documents_total: 10000, documents_searchText: "Fresnel lantern" });
  add(a, QUOTE, "quote", "Q-", "2035-02-10", { documents_revision: 2, documents_total: 20000, documents_searchText: "Profile lantern", s3files_id: file });
  add(a, INVOICE, "invoice", "INV-", "2035-03-10", { documents_total: 30000, documents_kind: "deposit", documents_status: "sent", documents_dueDate: "2035-04-01", documents_billsProjects: String(project) });
  add(a, VOID, "invoice", "INV-", "2035-03-11", { documents_total: 31000, documents_kind: "full", documents_status: "void", documents_billsProjects: String(project) });
  add(a, DELIVERY, "deliveryNote", "DN-", "2035-03-12");
  add(a, CHANGE, "changeOrder", "CO-", "2035-03-13", { documents_total: 5000, documents_status: "draft" });
  add(a, UNTAKEN, "invoice", "INV-", "2035-03-14", { documents_reserved: 1 });
  add(a, DELETED, "invoice", "INV-", "2035-03-15", { documents_deleted: 1 });
  // A purchase order, made as it always is but with the number and date these tests want
  const made = await asA.api("/api/purchaseOrders/new.php", { purchaseOrders_type: "labor", vendors_id: a.vendorId, projects_id: project, lines: JSON.stringify([{ quantity: "2", description: "Truss rigger", rate: "35" }]) });
  expect(made.json, made.body.slice(0, 300)).toMatchObject({ result: true });
  purchaseOrder = made.json.response.purchaseOrders_id;
  dbQuery("UPDATE documents SET documents_number = ?, documents_created = '2035-05-10 12:00:00' WHERE purchaseOrders_id = ?", [ORDER, purchaseOrder]);
  // The same number, and the same words, in the other business
  add(b, INVOICE, "invoice", "INV-", "2035-03-10", { projects_id: b.projectId, documents_total: 99900, documents_kind: "full", documents_status: "sent", documents_searchText: "Fresnel lantern" });
});
test.afterAll(({ seeded: { a } }) => {
  allow(a, actions);
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1, documents_id = NULL WHERE purchaseOrders_id = ?", [purchaseOrder]);
  clear();
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [project]);
  dbQuery("DELETE FROM s3files WHERE s3files_id = ?", [file]);
});

/** The numbers listed, in order */
async function listed(session: Session, query: string) {
  const page = await session.page(`/documents.php?${query}`);
  expect(page.body, query).toContain("documentSearchForm");
  return [...page.body.matchAll(/class="stack-link text-nowrap">([^<]+)</g)].map((match) => match[1]);
}
const Q = `Q-${QUOTE} R2`, INV = `INV-${INVOICE}`, VOIDED = `INV-${VOID}`, DN = `DN-${DELIVERY}`, CO = `CO-${CHANGE}`, PO = `LPO-${ORDER}`;

test("a number is found however it is typed, and printed as the document has it", async ({ asA }) => {
  for (const typed of [INV, `inv${INVOICE}`, `#${INVOICE}`, `${INVOICE}`, ` Inv ${INVOICE} `, `invoice ${INVOICE}`]) expect(await listed(asA, `q=${encodeURIComponent(typed)}`), typed).toEqual([INV]);
  // The newest revision, unless another is typed. Even with a prefix the business no longer uses
  for (const typed of [`Q-${QUOTE}`, `oldq${QUOTE}`, `Q-${QUOTE}r2`, `${QUOTE} R2`, `q ${QUOTE} rev 2`, `${QUOTE} R9`]) expect(await listed(asA, `q=${encodeURIComponent(typed)}`), typed).toEqual([Q]);
  expect(await listed(asA, `q=${QUOTE}r1`)).toEqual([`OLDQ-${QUOTE}`]);
  expect(await listed(asA, `q=${encodeURIComponent(`LPO-${ORDER} R1`)}`)).toEqual([PO]);
  // Words before a number that isn't a document's, and those that aren't there to find
  for (const typed of [`Tour ${INVOICE}`, `${UNTAKEN}`, `${DELETED}`, "99999999999999999999"]) expect(await listed(asA, `q=${encodeURIComponent(typed)}`), typed).toEqual([]);
});

test("each filter narrows the list, and the columns sort it", async ({ asA, tenants: { a } }) => {
  const all = [PO, CO, DN, VOIDED, INV, Q];
  const cases: [string, string[]][] = [
    ["", all], ["type[]=quote", [Q]], ["type[]=invoice&type[]=poLabor", [PO, VOIDED, INV]], ["type=deliveryNote", [DN]],
    ["status=void", [VOIDED]], ["status=sent", [INV]], ["status=draft", [PO, CO]], ["status=none", [DN, Q]], ["status=paid", []],
    [`project=${project}`, all], [`project=${a.projectId}`, []], [`client=${a.clientId}`, all], [`vendor=${a.vendorId}`, [PO]],
    ["min=200", [VOIDED, INV, Q]], ["max=70.00", [PO, CO]], ["min=300&max=300", [INV]], ["min=lots", all],
    ["revised=1", [Q]], ["revisions=all", [...all, `OLDQ-${QUOTE}`]], ["revisions=all&status=superseded", [`OLDQ-${QUOTE}`]],
    ["sort=date&order=asc", [...all].reverse()], ["sort=number&order=desc", [PO, CO, DN, VOIDED, INV, Q]], ["sort=total&order=desc", [VOIDED, INV, Q, PO, CO, DN]], ["sort=total&order=asc", [CO, PO, Q, INV, VOIDED, DN]],
    // Words: the project, the client, who it was bought from and what its lines say
    ["q=finding+project", all], ["q=finding+profile", [Q]], [`q=${encodeURIComponent(`${a.marker} client`)}`, [CO, DN, VOIDED, INV, Q]], [`q=${encodeURIComponent(`${a.marker} vendor`)}`, [PO]],
    ["q=truss+RIGGER", [PO]], ["q=fresnel", []], ["q=fresnel&revisions=all", [`OLDQ-${QUOTE}`]], ["q=100%25", []],
  ];
  for (const [query, expected] of cases) expect(await listed(asA, `${YEAR}&${query}`), query).toEqual(expected);
  expect(await listed(asA, "from=2035-03-12&to=2035-03-12")).toEqual([DN]);
  // Paid, once it has been
  dbQuery("INSERT INTO payments (payments_amount, payments_quantity, payments_type, payments_date, payments_deleted, projects_id) VALUES (30000, 1, 1, '2035-04-01 09:00:00', 0, ?)", [project]);
  expect(await listed(asA, `${YEAR}&status=paid`)).toEqual([INV]);
  dbQuery("DELETE FROM payments WHERE projects_id = ?", [project]);
});

test("a row links to where the document lives, its PDF and its earlier revisions, and the CSV has the same rows", async ({ asA, tenants: { a } }) => {
  const { body } = await asA.page(`/documents.php?${YEAR}`);
  const row = (number: string) => body.split("<tr ").find((text) => text.includes(`>${number}</a>`))!;
  expect(row(Q)).toContain(`f=${file}`);
  expect(row(Q)).toContain("1 earlier");
  expect(row(Q)).toContain(`>OLDQ-${QUOTE}</a>`);
  expect(row(Q)).toMatch(new RegExp(`/project/\\?id=${project}&amp;show=document-\\d+#file-view`));
  expect(row(INV)).toContain(`/client.php?id=${a.clientId}`);
  expect(row(INV)).toContain("£300.00");
  expect(row(INV)).toContain(">Sent<");
  expect(row(INV)).not.toContain("fa-file-pdf");
  expect(row(PO)).toContain(`/purchaseOrder.php?id=${purchaseOrder}`);
  expect(row(PO)).toContain(`/vendor.php?id=${a.vendorId}`);
  expect(row(PO)).toContain("£70.00");

  const csv = await asA.page(`/documents.php?${YEAR}&type[]=invoice&sort=number&order=asc&format=csv`);
  const lines = csv.body.replace(/^\uFEFF/, "").trim().split("\n");
  expect(lines).toHaveLength(3);
  expect(lines[0]).toContain("Number,Type,Kind,Status,Project");
  expect(lines[1]).toMatch(new RegExp(`^${INV},Invoice,Deposit,Sent,"Finding project","${a.marker} client",2035-03-10,2035-04-01,300.00,`));
  expect(lines[2]).toMatch(new RegExp(`^${VOIDED},Invoice,`));
});

test("documents the app makes can be found by what their lines say, and purchase orders by what they come to", async ({ asA, tenants: { a } }) => {
  const putBack = storeFiles();
  try {
    const own = await newProject(asA, a, a.users.full.id, { start: "2035-07-01 09:00", end: "2035-07-02 09:00" });
    dbQuery("INSERT INTO payments (payments_amount, payments_quantity, payments_type, payments_date, payments_deleted, projects_id, payments_comment) VALUES (1500, 1, 2, '2035-07-01 09:00:00', 0, ?, 'Zephyr haze fluid')", [own]);
    const quote = await generate(asA, own, "quote");
    const invoice = await generate(asA, own, "invoice");
    const text = (id: number) => dbQuery<{ text: string }>("SELECT documents_searchText text FROM documents WHERE documents_id = ?", [id])[0].text;
    expect(text(quote.id)).toContain("Zephyr haze fluid");
    expect(text(invoice.id)).toContain("Zephyr haze fluid");
    expect(await listed(asA, `project=${own}&q=zephyr`)).toHaveLength(2);
    dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [own]);
    expect(await listed(asA, "q=zephyr")).toEqual([]);
  } finally {
    putBack();
  }
  // Issued and then changed, it is a new revision with its own total and words
  expect((await asA.api("/api/purchaseOrders/status.php", { purchaseOrders_id: purchaseOrder, status: "issued" })).json).toMatchObject({ result: true });
  expect((await asA.api("/api/purchaseOrders/lines.php", { purchaseOrders_id: purchaseOrder, lines: JSON.stringify([{ quantity: "3", description: "Truss climber", rate: "35" }]) })).json).toMatchObject({ result: true });
  const revisions = () => dbQuery("SELECT documents_revision revision, documents_total total, documents_searchText text FROM documents WHERE purchaseOrders_id = ? ORDER BY documents_revision", [purchaseOrder]);
  expect(revisions()).toEqual([{ revision: 1, total: 7000, text: "Truss rigger" }, { revision: 2, total: 10500, text: "Truss climber" }]);
  dbQuery("DELETE FROM documents WHERE purchaseOrders_id = ? AND documents_revision = 1", [purchaseOrder]);
  dbQuery("UPDATE documents SET documents_revision = 1, documents_total = 7000, documents_searchText = 'Truss rigger', documents_created = '2035-05-10 12:00:00' WHERE purchaseOrders_id = ?", [purchaseOrder]);
});

test("only the documents a user could open where they live are found", async ({ asLimitedA, tenants: { a } }) => {
  const cases: [string, string[]][] = [
    ["PROJECTS:VIEW", [DN]],
    ["PROJECTS:PROJECT_PAYMENTS:VIEW,VENDORS:VIEW", []],
    ["PURCHASE_ORDERS:VIEW", [PO]],
    ["PROJECTS:QUOTES:VIEW,VENDORS:VIEW", []],
    ["PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:VIEW", [DN, VOIDED, INV]],
    ["PROJECTS:VIEW,PROJECTS:QUOTES:VIEW", [CO, DN, Q]],
    ["PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:VIEW,PROJECTS:QUOTES:VIEW", [CO, DN, VOIDED, INV, Q]],
  ];
  for (const [permissions, expected] of cases) {
    allow(a, permissions);
    if (expected.length === 0) expect((await asLimitedA.page("/documents.php")).body, permissions).toContain("Oops! Page not found.");
    else {
      expect(await listed(asLimitedA, YEAR), permissions).toEqual(expected);
      const csv = await asLimitedA.page(`/documents.php?${YEAR}&format=csv`);
      expect(csv.body.trim().split("\n"), permissions).toHaveLength(expected.length + 1);
    }
    // By number too, from the top bar and its API
    for (const [number, printed] of [[QUOTE, Q], [INVOICE, INV], [ORDER, PO], [DELIVERY, DN]] as const) {
      const found = (await asLimitedA.api("/api/search/search.php", { term: number }, "GET")).json.response.documents;
      expect(found.results.map((result: any) => result.printed), `${permissions} ${printed}`).toEqual(expected.includes(printed) ? [printed] : []);
      expect((await asLimitedA.page(`/search.php?term=${number}`)).body.includes(printed), `${permissions} ${printed}`).toBe(expected.includes(printed));
    }
  }
  // No client on a purchase order, or link to who it's from, without permission to see them
  allow(a, "PURCHASE_ORDERS:VIEW");
  expect(await listed(asLimitedA, `${YEAR}&client=${a.clientId}`)).toEqual([]);
  const { body } = await asLimitedA.page(`/documents.php?${YEAR}`);
  expect(body).not.toContain(`/vendor.php?id=`);
  expect(body).not.toContain(`/project/?id=${project}`);
  // A project of a type without finance has no change orders, and doesn't say what the others come to
  allow(a, "PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:VIEW,PROJECTS:QUOTES:VIEW");
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 0 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  try {
    expect(await listed(asLimitedA, YEAR)).toEqual([DN, VOIDED, INV, Q]);
    expect(await listed(asLimitedA, `${YEAR}&min=1`)).toEqual([]);
    expect((await asLimitedA.page(`/documents.php?${YEAR}`)).body).not.toContain("£");
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
    allow(a, actions);
  }
});

test("another business's documents and vendors are never found, even with the same number", async ({ asA, tenants: { a, b } }) => {
  for (const query of [`q=${INVOICE}`, "q=fresnel&revisions=all", `project=${b.projectId}`, `client=${b.clientId}`, `vendor=${b.vendorId}`, `q=${encodeURIComponent(b.marker)}`, "min=999&max=999"]) {
    const { body } = await asA.page(`/documents.php?${query}`);
    const rows = body.split("<tbody>")[1] ?? "";
    expect(rows, query).not.toContain(b.marker);
    expect(rows, query).not.toContain("£999.00");
  }
  const search = (term: string) => asA.api("/api/search/search.php", { term }, "GET").then((response) => response.json.response);
  expect(await search(String(INVOICE))).toMatchObject({ documents: { total: 1, exact: 1, results: [{ total: 30000 }] } });
  const vendors = (await search(`${b.marker} vendor`)).results.filter((result: any) => result.type === "vendor").map((result: any) => result.data.vendors_id);
  expect(vendors).not.toContain(b.vendorId);
  expect(a.vendorId).not.toBe(b.vendorId);
});

test("vendor bills are found by the vendor's number, only with permission and only the business's own", async ({ playwright, asA, asLimitedA, tenants: { a, b, password } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(request, b.users.full.email, password);
  const NUMBER = "HX/7100-B", YEAR = "from=2036-01-01&to=2036-12-31";
  const enter = async (session: Session, t: Tenant, values: Record<string, string>) => {
    const made = await session.api("/api/vendorBills/save.php", { vendors_id: t.vendorId, number: NUMBER, date: "2036-02-01", dueDate: "2036-03-02", amount: "125", lines: JSON.stringify([{ description: "Hoist repair", project: t === a ? project : t.projectId }]), submit: "1", ...values });
    expect(made.json, made.body.slice(0, 300)).toMatchObject({ result: true });
    return made.json.response.vendorBills_id as number;
  };
  const found = async (session: Session, term: string) => (await session.api("/api/search/search.php", { term }, "GET")).json.response.documents;
  const bills = [await enter(asA, a, {}), await enter(asA, a, { number: `${NUMBER}2`, date: "2036-02-02", amount: "80", submit: "" }), await enter(asB, b, { amount: "999" })];
  const [id] = bills;
  // The second is for the project's purchase order, and the first has a PDF
  dbQuery("UPDATE vendorBillLines SET projects_id = NULL, purchaseOrders_id = ? WHERE vendorBills_id = ?", [purchaseOrder, bills[1]]);
  dbQuery("INSERT INTO s3files (s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_meta_type, s3files_meta_subType, s3files_meta_size, s3files_meta_physicallyStored, instances_id) VALUES ('e2e', 'e2e', 'findingBill', 'pdf', 26, ?, 1, 1, ?)", [id, a.instanceId]);
  const [pdf] = dbQuery<{ id: number }>("SELECT MAX(s3files_id) id FROM s3files WHERE s3files_filename = 'findingBill'");
  try {
    const { body } = await asA.page(`/documents.php?${YEAR}`);
    const row = body.split("<tr ").find((text) => text.includes(`>${NUMBER}</a>`))!;
    for (const shown of [`/vendorBill.php?id=${id}"`, ">Vendor Bill<", ">Awaiting approval<", "badge-warning", `/project/?id=${project}"`, `/vendor.php?id=${a.vendorId}"`, "£125.00", `f=${pdf.id}`]) expect(row, shown).toContain(shown);
    const both = [`${NUMBER}2`, NUMBER];
    const cases: [string, string[]][] = [
      ["", both], ["type[]=vendorBill", both], ["type[]=invoice", []], ["status=awaiting", [NUMBER]], ["status=draft", [`${NUMBER}2`]], ["status=none", []], [`project=${project}`, both], [`project=${a.projectId}`, []],
      [`vendor=${a.vendorId}`, both], [`client=${a.clientId}`, []], ["min=100", [NUMBER]], ["revised=1", []], ["sort=total&order=desc", [NUMBER, `${NUMBER}2`]],
      // The one with the whole number comes first, whatever the order. Part of it, or who it's from, finds both
      [`q=${encodeURIComponent(NUMBER.toLowerCase())}`, [NUMBER, `${NUMBER}2`]], ["q=x/7100", both], [`q=${encodeURIComponent(`${a.marker} vendor`)}`, both], ["q=x%257100", []],
    ];
    for (const [query, expected] of cases) expect(await listed(asA, `${YEAR}&${query}`), query).toEqual(expected);
    const csv = (await asA.page(`/documents.php?${YEAR}&type[]=vendorBill&sort=total&order=desc&format=csv`)).body.trim().split("\n");
    expect(csv).toHaveLength(3);
    expect(csv[1]).toMatch(new RegExp(`^${NUMBER},"Vendor Bill",,"Awaiting approval","Finding project","${a.marker} vendor",2036-02-01,2036-03-02,125.00,`));

    // Business B has a bill with the same number: each finds its own
    expect(await found(asA, NUMBER)).toMatchObject({ total: 2, exact: 1, results: [{ id, total: 12500 }, {}] });
    expect(await found(asB, NUMBER)).toMatchObject({ total: 1, exact: 1, results: [{ id: bills[2], total: 99900 }] });
    expect(await listed(asB, YEAR)).toEqual([NUMBER]);
    expect((await asA.page(`/search.php?term=${encodeURIComponent(NUMBER)}`)).body).toContain('id="searchJump"');

    allow(a, "VENDOR_BILLS:VIEW");
    expect(await listed(asLimitedA, YEAR)).toEqual(both);
    expect((await asLimitedA.page("/documents.php")).body).toMatch(/href="[^"]*\/documents\.php" class="nav-link/);
    allow(a, "PROJECTS:VIEW,PROJECTS:PROJECT_PAYMENTS:VIEW,PURCHASE_ORDERS:VIEW");
    expect(await listed(asLimitedA, YEAR)).toEqual([]);
    expect(await listed(asLimitedA, `q=${encodeURIComponent(NUMBER)}`)).toEqual([]);
    expect((await asLimitedA.page("/documents.php")).body).not.toContain('value="vendorBill"');
    expect((await found(asLimitedA, NUMBER)).total).toBe(0);

    dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE vendorBills_id = ?", [id]);
    expect(await listed(asA, YEAR)).toEqual([`${NUMBER}2`]);
  } finally {
    allow(a, actions);
    await request.dispose();
    dbQuery("DELETE FROM s3files WHERE s3files_id = ?", [pdf.id]);
    for (const bill of bills) dbQuery("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE vendorBills_id = ?", [bill]);
  }
});

test("the top bar finds vendors, but not archived ones or without permission", async ({ asA, asLimitedA, tenants: { a } }) => {
  const term = encodeURIComponent(`${a.marker} vendor`);
  const link = `/vendor.php?id=${a.vendorId}"`;
  expect((await asA.page(`/search.php?term=${term}`)).body).toContain(link);
  expect((await asLimitedA.page(`/search.php?term=${term}`)).body).not.toContain(link);
  for (const column of ["vendors_archived", "vendors_deleted"]) {
    dbQuery(`UPDATE vendors SET ${column} = 1 WHERE vendors_id = ?`, [a.vendorId]);
    expect((await asA.page(`/search.php?term=${term}`)).body, column).not.toContain(link);
    dbQuery(`UPDATE vendors SET ${column} = 0 WHERE vendors_id = ?`, [a.vendorId]);
  }
});

test("a number typed in the top bar jumps to the document, and the filters work in the browser", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/documents.php");
  await page.locator("#top-bar-search input[name=term]").fill(`inv${INVOICE}`);
  await page.locator("#top-bar-search input[name=term]").press("Enter");
  await page.locator("#searchJump").filter({ hasText: `Open ${INV}` }).click();
  await expect(page.locator(".documentShown")).toContainText(INV);
  await expect(page.locator(".documentShown")).toBeInViewport();

  await page.goto(`/documents.php?${YEAR}`);
  const numbers = page.locator("#documentsTable .stack-title > a");
  await page.getByLabel("Quote", { exact: true }).check();
  await expect(numbers).toHaveText([Q]);
  await page.getByLabel("Current revision only").uncheck();
  await expect(numbers).toHaveText([Q, `OLDQ-${QUOTE}`]);
  await page.getByLabel("Current revision only").check();
  await expect(numbers).toHaveText([Q]);
  await page.getByText("1 earlier").click();
  await expect(page.getByRole("link", { name: `OLDQ-${QUOTE}`, exact: true })).toBeVisible();
  await page.getByLabel("Quote", { exact: true }).uncheck();
  await expect(numbers).toHaveCount(6);
  await page.locator("#documents_status").selectOption("void");
  await expect(numbers).toHaveText([VOIDED]);

  // On a phone the filters in use are chips, which take them away
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/documents.php?${YEAR}&type[]=quote&type[]=deliveryNote&revisions=all`);
  await expect(numbers).toHaveText([DN, Q, `OLDQ-${QUOTE}`]);
  await page.locator("[data-document-type=deliveryNote]").click();
  await expect(numbers).toHaveText([Q, `OLDQ-${QUOTE}`]);
  await page.getByRole("button", { name: "Remove filter: Earlier revisions too" }).click();
  await expect(numbers).toHaveText([Q]);
});
