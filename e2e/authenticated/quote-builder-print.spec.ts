import { login } from "../fixtures";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { generate, printedPage, store, storeFiles } from "../documents";
import { PHONE } from "../pages";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's Print or send (src/project/builderPrint.php) and its document templates
 * (src/project/twigIncludes/quoteBuilder/documents), which started as a copy of classic's: the same options, defaults, numbers
 * and documents, and what it adds for a project with groups (src/common/libs/QuoteBuilder/documents.php).
 */

const DATES = { start: "2036-12-08 09:00:00", end: "2036-12-08 18:00:00" };
let restore: () => void;
test.beforeAll(() => { restore = storeFiles(); });
test.afterAll(() => restore());
test.beforeEach(({ tenants: { a } }) => {
  setServer("all");
  setBusiness(a.instanceId, "on");
});
test.afterEach(({ tenants: { a } }) => {
  resetBetas();
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
  dbQuery("UPDATE userInstances SET userInstances_documentDefaults = NULL WHERE users_userid = ?", [a.users.full.id]);
});

async function ok(session: Session, endpoint: string, params: Params) {
  const { json } = await session.api(endpoint, params);
  expect(json, endpoint).toMatchObject({ result: true });
  return json.response;
}
/** A project with something of every kind: equipment, notes, a subrental and a sale under two headings and none, crew and discounts */
async function show(asA: Session, a: Tenant) {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ?, projects_invoiceNotes = 'Pay soon', projects_deliveryNotes = 'Ring first' WHERE projects_id = ?", [a.clientId, a.locationId, id]);
  expect((await assign(asA, a, id, await newAsset(asA, a))).json).toMatchObject({ result: true });
  const [{ assignment }] = dbQuery<{ assignment: number }>("SELECT assetsAssignments_id assignment FROM assetsAssignments WHERE projects_id = ?", [id]);
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_quantity = 10, assetsAssignments_discount = 10, assetsAssignments_comment = 'Handle with care' WHERE assetsAssignments_id = ?", [assignment]);
  const sections: number[] = [];
  for (const name of ["Audio", "Video", "Trucking"]) {
    await ok(asA, "/api/projects/quote/newSection.php", { projects_id: id, projectsQuoteSections_name: name });
    sections.push(dbQuery<{ id: number }>("SELECT MAX(projectsQuoteSections_id) id FROM projectsQuoteSections WHERE projects_id = ?", [id])[0].id);
    await ok(asA, "/api/projects/quote/newLine.php", { projects_id: id, projectsQuoteLines_text: `${name} </script> "note"`, projectsQuoteLines_price: "5.00", projectsQuoteSections_id: sections.at(-1)! });
  }
  for (const [type, comment, amount] of [[3, "LED wall", "400.00"], [2, "Gaffer tape", "20.00"], [1, "Deposit", "50.00"]]) {
    await ok(asA, "/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: type, payments_amount: amount, payments_quantity: 1, payments_date: "2036-12-01", payments_comment: comment, payments_supplier: "Some Rental House" }) });
  }
  await ok(asA, "/api/projects/crew/assign.php", { formData: formData({ projects_id: id, crewAssignments_comment: "", crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00" }), users: ["Crew One", "Crew Two"] });
  // Four of the ten under Audio, two under Video
  dbQuery("INSERT INTO projectsQuoteAllocations (assetsAssignments_id, projectsQuoteSections_id, projectsQuoteAllocations_quantity) VALUES (?, ?, 4), (?, ?, 2)", [assignment, sections[0], assignment, sections[1]]);
  const [{ tape }] = dbQuery<{ tape: number }>("SELECT payments_id tape FROM payments WHERE projects_id = ? AND payments_comment = 'Gaffer tape'", [id]);
  await ok(asA, "/api/projects/quote/place.php", { projects_id: id, projectsQuoteSections_id: sections[1], items: `payment:${tape}` });
  return { id, sections };
}

/** Everything a page that makes a PDF would give pdfmake, as plain data. Functions (headers, footers, table rules) are what they give back */
function definition(body: string) {
  const { definition: made } = printedPage(body);
  const table = { table: { widths: [1, 1, 1], body: [[], [], []] } };
  const plain = (value: any): any => {
    if (typeof value === "function") return [0, 1, 2, 3].map((n) => { try { return plain(value(n, value.length > 1 && typeof n === "number" && value === made.footer ? 3 : table)); } catch { return "needs a page"; } });
    if (Array.isArray(value)) return value.map(plain);
    if (value && typeof value === "object") return Object.fromEntries(Object.entries(value).map(([key, inside]) => [key, plain(inside)]));
    return value;
  };
  const all = plain(made);
  expect(JSON.stringify(all.content).length, "something is printed").toBeGreaterThan(500);
  // The time it was made is in the footer
  return JSON.parse(JSON.stringify(all).replace(/\d{1,2}:\d{2} ?([ap]m)?/gi, "time"));
}
const DETAILS = "&coverPage=on&clientAddress=on&clientEmail=on&clientPhone=on&clientWebsite=on&ourAddress=on&ourEmail=on&ourPhone=on&ourWebsite=on&pmdetails=on&venue=on&invoiceNotes=on&revisionNote=on";
const LINES = "&assets=on&showAll=on&checkboxes=on&comments=on&masses=on&flagsBlocks=on&totalmass=on&totalvalue=on&publishedNames=on";
const MONEY = "&finance=on&prices=on&discounts=on&rateBreakdown=on&paymentsReceived=on&subHires=on&sales=on&staff=on&groupCrew=on&paymentTerms=on";
const INVOICE = "&dueDate=on&paymentStamp=on&projectAccount=on&previouslyInvoiced=on&previouslyInvoicedLines=on&notYetInvoiced=on";

test("a project without groups has the same documents from the builder's templates as from classic's", async ({ asA, tenants: { a } }) => {
  test.slow();
  const { id } = await show(asA, a);
  // Something for a change order to list, and an invoice for the next one to tell of
  const quote = await generate(asA, id, "quote", LINES + MONEY);
  await ok(asA, "/api/projects/documents/setStatus.php", { documents_id: quote.id, status: "accepted", date: "2036-01-01", name: "Client" });
  await ok(asA, "/api/projects/quote/newLine.php", { projects_id: id, projectsQuoteLines_text: "Added since", projectsQuoteLines_price: "12.00" });
  await generate(asA, id, "invoice", `${LINES}${MONEY}&invoiceKind=percent&invoicePercent=25`);
  const documents = [
    ["quote", DETAILS + LINES + MONEY],
    ["quote", "&assets=on&prices=on&subHires=on&subHiresAsEquipment=on&sales=on&draft=true"],
    ["invoice", DETAILS + LINES + MONEY + INVOICE],
    ["invoice", `${LINES}${MONEY}${INVOICE}&invoiceKind=percent&invoicePercent=50`],
    ["deliveryNote", `${DETAILS + LINES}&preparedBy=on&subHires=on`],
    ["changeOrder", ""],
    ["callSheet", "&vacancies=on"],
  ];
  for (const layout of ["current", "accent"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout, cover_quote: "Dear **{client}**", intro_quote: "Hello", signature_quote: "Agreed by" });
    for (const [type, options] of documents) {
      const url = (page: string) => `/project/${page}.php?id=${id}&type=${type}&preview=1${options}`;
      const [builder, classic] = [await asA.page(url("builderPdf")), await asA.page(url("projectInvoice"))];
      expect(definition(builder.body), `${type} in the ${layout} layout, with ${options}. If classic's template changed (pdf.twig and what it includes), make the same change to the builder's`).toEqual(definition(classic.body));
    }
  }
});

test("it has classic's options and actions for each document, and the numbers and defaults are shared", async ({ page, asA, tenants: { a, password } }) => {
  const { id } = await show(asA, a);
  const print = async (type: string) => (await asA.page(`/project/builderPrint.php?id=${id}&type=${type}`)).body;
  const names = (body: string) => [...body.matchAll(/<(?:input|select|textarea)[^>]*\sname="([^"]+)"/g)].map(([, name]) => name);

  await test.step("every option in classic's dialog is in one of the builder's", async () => {
    const classic = (await asA.page(`/project/?id=${id}`)).body;
    const dialog = names(classic.slice(classic.indexOf('id="pdfGenerateModal"'), classic.indexOf("</form>", classic.indexOf('id="pdfGenerateModal"'))));
    const form = (body: string) => names(body.slice(body.indexOf('id="pdfGenerate"'), body.indexOf("</form>", body.indexOf('id="pdfGenerate"'))));
    const builder = new Set((await Promise.all(["quote", "invoice", "deliveryNote"].map(print))).flatMap(form));
    expect(dialog.length).toBeGreaterThan(40);
    // preparedBy is only for the boxed layouts, in both. "pdf" is read by nothing
    expect(dialog.filter((name) => !builder.has(name) && name !== "pdf")).toEqual([]);
  });
  await test.step("a document takes the next number, and is kept with classic's", async () => {
    const first = await generate(asA, id, "quote", LINES + MONEY);
    const { body } = await asA.page(`/project/builderPdf.php?id=${id}&type=quote&upload=true${LINES}${MONEY}`);
    const fields = Object.fromEntries([...body.matchAll(/formData\.append\("(\w+)", "([^"]*)"\)/g)].map(([, name, value]) => [name, JSON.parse(`"${value}"`)]));
    expect(await store(asA, { body, fields })).toMatchObject({ result: true });
    const rows = dbQuery<{ id: number; number: number; revision: number }>("SELECT documents_id id, documents_number number, documents_revision revision FROM documents WHERE projects_id = ? AND documents_type = 'quote' AND s3files_id IS NOT NULL ORDER BY documents_revision", [id]);
    expect(rows).toEqual([{ id: first.id, number: rows[0].number, revision: 1 }, { id: Number(fields.documents_id), number: rows[0].number, revision: 2 }]);
    expect((await asA.page(`/project/?id=${id}`)).body).toContain(`Q-${rows[0].number} R2`);
    expect(await print("quote")).toContain(`Same revision again (Q-${rows[0].number} R2)`);
  });

  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await test.step("the page previews the options as they are, and saves them as classic's defaults", async () => {
    await page.goto(`/project/builder.php?id=${id}`);
    await page.locator("#quoteBuilderPrint").click();
    await expect(page.locator("#builderPrintTypes a")).toHaveText(["Quote", "Invoice", "Delivery Note", "Call Sheet"]);
    const preview = page.frameLocator("#pdfPreviewFrame").locator("body[data-preview-bytes]");
    await expect(preview).toBeAttached({ timeout: 15_000 });
    await expect(page.locator("#pdfNumberingSelect"), "nothing has changed since").toHaveValue("same");
    await expect(page.locator("#pdfGroupOptions"), "the project has no groups").toHaveCount(0);

    const refreshed = page.waitForRequest((request) => request.url().includes("builderPdf.php") && request.url().includes("coverPage=on") && !request.url().includes("venue=on") && request.url().includes("preview=1"));
    await page.locator('input[name="coverPage"]').check();
    await page.locator('input[name="venue"]').uncheck();
    await refreshed;
    await page.locator("#pdfSaveMyDefaults").click();
    await expect(page.locator("#pdfSaveMyDefaults")).toHaveText("Saved as my default");
    await page.goto(`/project/?id=${id}#file-view`);
    await page.getByRole("button", { name: "Create Quote", exact: true }).click();
    await expect(page.locator('#pdfGenerateModal input[name="coverPage"]')).toBeChecked();
    await expect(page.locator('#pdfGenerateModal input[name="venue"]')).not.toBeChecked();

    // And back: a default for everyone saved in classic, and the person's own given up
    await ok(asA, "/api/instances/editInstanceDocuments.php", { defaultsType: "quote", defaults: { checkboxes: "true" } });
    await page.goto(`/project/builderPrint.php?id=${id}&type=quote`);
    await expect(page.locator('input[name="coverPage"]')).toBeChecked();
    await expect(page.locator('input[name="checkboxes"]'), "the person's own are used first").not.toBeChecked();
    await Promise.all([page.waitForEvent("load"), page.locator("#pdfClearMyDefaults").click()]);
    await expect(page.locator('input[name="coverPage"]')).not.toBeChecked();
    await expect(page.locator('input[name="checkboxes"]')).toBeChecked();
    await expect(page.locator("#pdfClearMyDefaults")).toBeHidden();

    await page.locator('input[name="pmdetails"]').uncheck();
    await page.locator("#pdfSaveDefaults").click();
    await expect(page.locator("#pdfSaveDefaults")).toHaveText("Saved as the default for everyone");
    const [{ settings }] = dbQuery<{ settings: any }>("SELECT instances_config_documents settings FROM instances WHERE instances_id = ?", [a.instanceId]);
    expect((typeof settings === "string" ? JSON.parse(settings) : settings).defaults.quote).toMatchObject({ pmdetails: false, checkboxes: true, coverPage: false });
  });
  await test.step("Generate PDF makes the document and keeps it on the project's Documents tab", async () => {
    await page.locator("#pdfNumberingSelect").selectOption("revise");
    const [tab] = await Promise.all([page.waitForEvent("popup"), page.getByRole("button", { name: "Generate PDF" }).click()]);
    await tab.waitForEvent("close");
    const made = dbQuery<{ number: number; revision: number; file: number; size: number }>("SELECT documents_number number, documents_revision revision, s3files_id file, s3files_meta_size size FROM documents JOIN s3files USING (s3files_id) WHERE projects_id = ? AND documents_type = 'quote' ORDER BY documents_revision DESC", [id]);
    expect(made.map(({ revision }) => revision)).toEqual([3, 2, 1]);
    expect(made[0].size, "a real document").toBeGreaterThan(5000);
    await page.goto(`/project/?id=${id}#file-view`);
    await expect(page.locator("#projectQuotes li").first()).toContainText(`Q-${made[0].number} R3`);
    await expect(page.locator("#projectQuotes li").first()).toBeVisible();
  });
  await test.step("an invoice can bill part of the project", async () => {
    await page.goto(`/project/builderPrint.php?id=${id}&type=invoice`);
    const asked = page.waitForRequest((request) => /builderPdf\.php.*invoiceKind=percent&invoicePercent=50.*preview=1/.test(request.url()));
    await page.locator("#pdfInvoiceMore").click();
    await page.locator("#pdfInvoiceKind").selectOption("percent");
    await page.locator("#pdfInvoicePercent").fill("50");
    await expect(page.locator("#pdfInvoiceResult")).toContainText("This invoice:");
    await asked;
  });
  await test.step("a call sheet's notes are kept", async () => {
    await page.goto(`/project/builderPrint.php?id=${id}&type=callSheet`);
    await page.locator("#callSheetNotes").fill("Park behind the hall");
    await expect(page.getByRole("button", { name: "Generate PDF" }), "until they are saved").toBeDisabled();
    await expect(page.locator("#callSheetNotesState")).toContainText("Saved for this project's next call sheet.");
    await expect(page.getByRole("button", { name: "Generate PDF" })).toBeEnabled();
    expect(dbQuery("SELECT projects_callSheetNotes notes FROM projects WHERE projects_id = ?", [id])).toEqual([{ notes: "Park behind the hall" }]);
  });
  await test.step("one group is only a draft", async () => {
    const { projectsQuoteGroups_id: group } = await ok(asA, "/api/projects/builder/newGroup.php", { projects_id: id, projectsQuoteGroups_name: "Main stage" });
    await ok(asA, "/api/projects/builder/newSection.php", { projectsQuoteGroups_id: group, projectsQuoteSections_name: "Risers" });
    await page.goto(`/project/builderPrint.php?id=${id}&type=quote`);
    const previewed = page.waitForRequest((request) => new RegExp(`builderPdf\\.php.*[?&]group=${group}&.*preview=1`).test(request.url()));
    await page.getByLabel("Print one group only").selectOption("Main stage");
    await previewed;
    await expect(page.getByRole("button", { name: "Generate PDF" })).toBeDisabled();
    await expect(page.locator("#pdfNumberingSelect")).toBeDisabled();
    await page.getByLabel("Print one group only").selectOption("The whole project");
    await expect(page.getByRole("button", { name: "Generate PDF" })).toBeEnabled();
  });
  await test.step("it fits a phone", async () => {
    await page.setViewportSize(PHONE);
    //CI's headless browser has no PDF viewer, and the Preview button is only for browsers with one
    await page.addInitScript(() => Object.defineProperty(navigator, "pdfViewerEnabled", { get: () => true }));
    await page.goto(`/project/builderPrint.php?id=${id}&type=quote`);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await expect(page.getByRole("button", { name: "Generate PDF" })).toBeVisible();
    await expect(page.locator("#pdfPreviewFrame")).toBeHidden();
    await page.getByRole("button", { name: "Preview" }).click();
    await expect(page.locator('input[name="coverPage"]')).toBeHidden();
    await expect(page.frameLocator("#pdfPreviewFrame").locator("body[data-preview-bytes]")).toBeAttached({ timeout: 15_000 });
    await page.getByRole("button", { name: "Options" }).click();
    await expect(page.locator('input[name="coverPage"]')).toBeVisible();
  });
});

test("it offers what the type of project has and the person can see, and is only there in the beta", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  const print = (session: Session, type: string) => session.page(`/project/builderPrint.php?id=${id}&type=${type}`);
  const types = (body: string) => [...body.matchAll(/builderPrint\.php\?id=\d+&(?:amp;)?type=(\w+)"/g)].map(([, type]) => type);
  // No crew, quotes or payments for the limited user: only a quote without money on it
  const limited = (await print(asLimitedA, "quote")).body;
  expect(types(limited)).toEqual(["quote", "invoice", "deliveryNote"]);
  expect(limited).toContain('name="assets"');
  for (const option of ["finance", "prices", "staff", "numbering"]) expect(limited, option).not.toContain(`name="${option}"`);
  expect((await asLimitedA.page(`/project/builderPdf.php?id=${id}&type=callSheet`)).body).not.toContain("docDefinition");

  dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 0 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  try {
    const { body } = await print(asA, "quote");
    expect(types(body)).toEqual(["deliveryNote", "callSheet"]);
    expect(body).toContain('name="type" value="deliveryNote"');
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  }

  resetBetas();
  for (const file of ["builderPrint", "builderPdf"]) {
    const response = await asA.request.get(`/project/${file}.php?id=${id}&type=quote`, { maxRedirects: 0 });
    expect(response.status(), file).toBe(302);
    expect(response.headers().location).toContain(`/project/?id=${id}`);
  }
});

test("a project's groups are printed around their headings, or one by itself", async ({ asA, tenants: { a } }) => {
  const { id, sections: [audio, video, trucking] } = await show(asA, a);
  const pdf = (type: string, options: string) => asA.page(`/project/builderPdf.php?id=${id}&type=${type}${options}`);
  const quote = async (options: string) => printedPage((await pdf("quote", `&preview=1&assets=on&prices=on&sales=on&staff=on${options}`)).body);
  const group = async (name: string) => (await ok(asA, "/api/projects/builder/newGroup.php", { projects_id: id, projectsQuoteGroups_name: name })).projectsQuoteGroups_id;
  const [main, second] = [await group("Main stage"), await group("Second stage")];
  await ok(asA, "/api/projects/builder/arrange.php", { projects_id: id, order: `${main}:${audio},${trucking}|${second}:${video}` });
  // Audio and Trucking are together under Main stage, wherever the classic page puts them on the quote
  await ok(asA, "/api/projects/quote/orderSections.php", { projects_id: id, order: `${audio},${video},${trucking}` });
  for (const layout of ["current", "ruled"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    await test.step(layout, async () => {
      const all = await quote("&groupSubtotals=on&sectionSubtotals=on&groupSummary=on");
      expect(all.text).toMatch(/Main stage.*Audio Total.*Trucking Total.*Main stage Total £50\.00.*Second stage.*Video Total.*Second stage Total £45\.00/s);
      // 4 at £10.00 with two notes, 2 with a note and the tape, and everything else that is printed: 4 and 20 hours of crew
      expect(all.rows).toEqual(expect.arrayContaining(["Main stage | £50.00", "Second stage | £45.00", "Other Items | £940.00"]));

      const plain = await quote("");
      expect(plain.text).toContain("Main stage");
      expect(plain.text, "no subtotals").not.toMatch(/(Audio|stage) Total/);
      const breaks = (made: { definition: any }) => (JSON.stringify(made.definition.content).match(/"pageBreak":"before"/g) ?? []).length;
      expect(breaks(await quote("&groupPageBreaks=on")), "the first group starts where it is").toBe(breaks(plain) + 1);

      const one = await quote(`&group=${second}&finance=on&totalvalue=on`);
      expect(one.text).toContain("Second stage only");
      expect(one.text).toMatch(/Video.*Second stage Total £45\.00/s);
      expect(one.text, "nothing else of the project").not.toMatch(/Audio|Trucking|Stagehand|Main stage|Grand Total/);
    });
  }
  const problem = async (type: string, options: string) => (await pdf(type, options)).body.match(/id="pdfProblem">([^<]*)/)?.[1];
  const numbers = () => dbQuery("SELECT documents_id FROM documents WHERE projects_id = ?", [id]).length;
  expect(await problem("quote", `&upload=true&group=${second}`)).toContain("can only be a draft printout");
  expect(await problem("invoice", `&preview=1&group=${second}`)).toContain("Only a quote or delivery note");
  expect(await problem("quote", `&preview=1&group=${a.quoteGroupId}`)).toContain("isn&#039;t on this project");
  expect(numbers(), "no number was taken").toBe(0);
  expect(printedPage((await pdf("deliveryNote", `&upload=true&group=${second}`)).body).text).toContain("Second stage only");
  expect(numbers()).toBe(1);
  const screen = (await asA.page(`/project/builderPrint.php?id=${id}&type=quote`)).body;
  for (const option of ["groupSummary", "groupSubtotals", "sectionSubtotals", "groupPageBreaks", "group"]) expect(screen).toContain(`name="${option}"`);
  expect((await asA.page(`/project/projectInvoice.php?id=${id}&type=quote&preview=1&assets=on&groupSummary=on`)).body, "classic knows nothing of them").not.toContain("Main stage");
});
