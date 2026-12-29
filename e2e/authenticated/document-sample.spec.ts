import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { dbQuery, expect, mentions, newSession, type Session, snapshot, test } from "../tenants";

/**
 * The made-up project and purchase orders that Settings > Documents can preview (src/common/libs/Documents/sampleDocuments.php).
 * They have something in every part of every document, and are gone once the preview has been made.
 *
 * When a document gains a section, add it to PRINTED: if the sample has nothing to print there, this fails.
 */
const NOT_FOUND = "Oops! Page not found.";
const LAYOUTS = ["current", "ruled", "accent", "soft"];
const PURCHASE_ORDERS = ["labor", "subrental", "service", "goods"];
/** What the settings page asks for with nothing changed */
const OPTIONS = "instancelogo clientAddress clientEmail clientPhone clientWebsite ourAddress ourEmail ourPhone ourWebsite pmdetails preparedBy totalmass totalvalue venue invoiceNotes assets masses publishedNames finance prices discounts subHires sales staff groupCrew paymentTerms paymentStamp".split(" ");

function address(type: string) {
  if (PURCHASE_ORDERS.includes(type)) return `/purchaseOrderPdf.php?id=sample-${type}&preview=1`;
  let options = OPTIONS;
  if (type === "deliveryNote") options = [...OPTIONS.filter((option) => !["finance", "prices", "discounts", "groupCrew"].includes(option)), "showAll", "comments", "checkboxes"];
  if (["changeOrder", "callSheet"].includes(type)) options = ["instancelogo", "vacancies"];
  return `/project/projectInvoice.php?id=sample&type=${type}&preview=1&${options.map((option) => `${option}=on`).join("&")}`;
}

/** The text in the script that a PDF is made from, in order */
function text(body: string) {
  const script = body.slice(body.indexOf("docDefinition"));
  return [...script.matchAll(/"((?:[^"\\\n]|\\.)*)"/g)].map((match) => match[1].replace(/\\u([0-9a-f]{4})/gi, (_, code) => String.fromCharCode(parseInt(code, 16))).replace(/\\n/g, "\n").replace(/\\\//g, "/").trim()).filter((piece) => !["", "left", "right", "center"].includes(piece)).join("|");
}
const preview = async (session: Session, type: string, settings: Record<string, string>) => (await session.api(address(type), settings)).body;

const EQUIPMENT = ["Sample Lighting|", "LED Wash Light", "Color filters", "Sample Audio|", "Powered Speaker", "Staging|", "Stage Deck", "Other Items|", "Cables and adapters"];
const LINES = ["Subrental Items|", "Video projector", "Sales|", "Gaffer tape", "Delivery and pickup service"];
const CREW = ["Staff|", "Lighting technician - 10 hours", "Overtime (1.5x): 2 hours", "Audio engineer - 2 days", "Stagehand - 8 hours"];
const PARTIES = ["Sample Client|", "Ship to|Sample Ship-To Client|", "Carrier|Sample Carrier|", "Venue|Sample Venue|"];
/** What each document prints from the sample, whatever its layout */
const PRINTED: Record<string, string[]> = {
  quote: [...PARTIES, "Revision 2 - supersedes Revision 1", "Sample notes for the client.", ...EQUIPMENT, ...LINES, ...CREW, "(Estimate)", "Lines marked Estimate", "Discounts|-£72.00", "Sample project discount|-£100.00", "Grand Total|£5,333.00"],
  invoice: [
    ...PARTIES, "Payment Due", "Partial Invoice|", "This Invoice|", ...["Equipment|", "LED Wash Light", "Other Items|", "Subrental Items|Video projector", "Staff|Lighting technician", "Stagehand - 8 hours @ £30.00 (Estimate)", "Discounts|Sample project discount"],
    "Invoice Total|£2,466.50|Deposits and Credit Applied|-£500.00|Balance Due|£1,966.50", "Project Account|", "Changes Since|+£1,196.00", "Deposits Received|£500.00", "Payments Received to Date|£900.00",
    "Previously Invoiced|item|Number", "(Deposit)|", "Gaffer tape|6|£120.00|Delivery and pickup service|1|£280.00", "Not Yet Invoiced|For information only", "Not Yet Invoiced|£2,466.50",
  ],
  deliveryNote: [...PARTIES.slice(2), "Sample Ship-To Client|", "Sample delivery notes", "SAMPLE-1", "Sample note", ...EQUIPMENT, "Subrental Items|", "Video projector", "Gaffer tape", "Total Items|"],
  changeOrder: [
    ...PARTIES, "Changes to Q-", "Dates changed|Collect|", "Price effect of the new dates", "Added|6|Sample Brand - Stage Deck|", "Removed|1|Sample Brand - Fog Machine|£80.00", "Changed|", "Video projector|", "2 x £300.00 to 2 x £350.00|", "|£600.00|£700.00|+£100.00",
    "Previous Contract Total|£4,137.00|Net Change|+£1,196.00|Revised Contract Total|£5,333.00",
  ],
  callSheet: ["Venue|Sample Venue|", "Contacts|Sample Venue Management|555-0103", "Client|Sample Client|", "Sample call sheet notes", "Lighting technician|", "555-0104", "Audio engineer|", "Sample Engineer", "Time to be confirmed|", "Stagehand|", "Open|"],
  labor: ["Labor Purchase Order|TESTL-####|", "Venue|Sample Venue|", "Audio engineer|", "hour|10|£45.00/hour|£450.00", "08:00am - 06:00pm"],
  subrental: ["Subrental Purchase Order|TESTS-####|", "Ship to|", "Video projector|", "£500.00", "08:00am - "],
  service: ["Service Purchase Order|TESTV-####|", "Delivery and pickup|", "£220.00"],
  goods: ["Purchase Order|TESTG-####|", "Ship to|", "Part No.|", "SAMPLE-100", "£144.00"],
};
for (const type of PURCHASE_ORDERS) PRINTED[type].push("Vendor|Sample Vendor|Sample Contact|", "Terms|Net 30|", "Required By|", "Project|Sample project|", "Sample notes for the vendor.", "Sample note", "Sample detail under a line", "Sales Tax (8%)|", "Shipping|£40.00", "Total|£", "Unsaved terms");

test.beforeAll(({ seeded: { a } }) => { dbQuery("UPDATE instances SET instances_config_currency = 'GBP', instances_config_region = 'GB', instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]); });

for (const layout of LAYOUTS) test(`the samples fill every part of every document in the ${layout} layout`, async ({ asA }) => {
  const parties = "billTo,shipTo,carrier";
  const settings = { layout, poTerms: "Unsaved terms", prefix_poLabor: "TESTL-", prefix_poSubrental: "TESTS-", prefix_poService: "TESTV-", prefix_poGoods: "TESTG-", ...Object.fromEntries(["quote", "invoice", "deliveryNote", "changeOrder"].map((type) => [`parties_${type}`, parties])) };
  for (const [type, pieces] of Object.entries(PRINTED)) {
    const body = await preview(asA, type, settings), printed = text(body);
    // Only the pages about the project have a Current layout
    const drawn = layout === "current" && !["quote", "invoice", "deliveryNote"].includes(type) ? "ruled" : layout;
    if (drawn !== "current") expect(body, `${type} is drawn in ${layout}`).toContain(`var layout = "${drawn}"`);
    for (const piece of pieces) {
      expect.soft(printed, `${type} in ${layout}`).toContain(piece);
    }
    expect.soft(body, `${type} in ${layout} never shows the made-up project's ID`).not.toMatch(/-\d{3,10}\\u0020|"-\d{3,10}"/);
  }
});

test("the samples use the business's currency and wording", async ({ asA, tenants: { a } }) => {
  const label = { label_additionalHires: "Cross-rentals", name_quote: "Estimate sheet", prefix_quote: "EST/", layout: "ruled" };
  dbQuery("UPDATE instances SET instances_config_currency = 'JPY' WHERE instances_id = ?", [a.instanceId]);
  try {
    const quote = text(await preview(asA, "quote", label));
    for (const piece of ["Cross-rentals|", "Estimate sheet|", "EST/", "Grand Total|JP¥5,333"]) expect(quote).toContain(piece);
    expect(quote).not.toContain("Subrental Items");
    expect(text(await preview(asA, "goods", {}))).toContain("Shipping|JP¥40|");
  } finally {
    dbQuery("UPDATE instances SET instances_config_currency = 'GBP' WHERE instances_id = ?", [a.instanceId]);
  }
});

test("a business with no projects previews the samples, which leave nothing behind", async ({ page, asA, playwright, tenants: { a, password } }) => {
  const name = `E2E sample preview ${Date.now()}`;
  expect((await asA.api("/api/instances/new.php", { instances_name: name, role: "e2e" })).json).toMatchObject({ result: true });
  const [{ id }] = dbQuery<{ id: number }>("SELECT instances_id id FROM instances WHERE instances_name = ?", [name]);
  const select = (instance: number) => dbQuery("UPDATE users SET users_selectedInstanceIDLast = ? WHERE users_userid = ?", [instance, a.users.full.id]);
  select(id);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const session = await newSession(request, a.users.full.email, password);
    /** Every row of every table (but for who visited which page and logged in when), and the next ID of those whose IDs people see */
    const tables = dbQuery<{ name: string }>("SELECT TABLE_NAME name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME NOT IN ('analyticsEvents', 'authTokens', 'loginAttempts')").map((table) => `\`${table.name}\``);
    const stored = () => ({
      business: snapshot(id),
      tables: dbQuery(`CHECKSUM TABLE ${tables.join(", ")}`),
      next: dbQuery("SELECT /*+ SET_VAR(information_schema_stats_expiry = 0) */ TABLE_NAME name, AUTO_INCREMENT next FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('projects', 'clients', 'assets', 'assetTypes', 'payments', 'purchaseOrders', 'locations') ORDER BY 1"),
    });
    await session.page("/instances/configuration/invoices.php"); // Anything that opening a page keeps about the user
    const before = stored();
    expect(before.business.data.projects).toEqual([]);
    for (const type of Object.keys(PRINTED)) expect(text(await preview(session, type, { layout: "soft" })), type).toContain(PURCHASE_ORDERS.includes(type) ? "Sample Vendor" : "Sample Client");
    // One that ends before it is finished
    expect((await session.api(address("quote"), { budgetAlertPercent: "lots" })).body).toContain('id="pdfProblem"');
    expect(stored()).toEqual(before);

    // The settings page starts with them, and lists them first
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/instances/configuration/invoices.php#quote", { waitUntil: "domcontentloaded" });
    const using = page.locator("#documentPreviewUsing"), made = page.frameLocator("#documentPreview").locator("body");
    await page.locator("#documentPreviewToggle").click();
    await expect(using).toContainText("Using Sample project, with these settings");
    await expect(made).toHaveAttribute("data-preview-bytes", /^[1-9]\d{3,}$/);
    await page.locator("#documentPreviewType").selectOption("purchaseOrder");
    await expect(using).toContainText("Using Sample labor purchase order,");
    await page.locator("#documentPreviewPick_purchaseOrder .select2-selection").click();
    await expect(page.locator(".select2-results__option")).toHaveText(["Sample labor purchase order", "Sample subrental purchase order", "Sample service purchase order", "Sample goods purchase order"]);
    await page.locator(".select2-search__field").fill("goods");
    await expect(page.locator(".select2-results__option")).toHaveText(["Sample goods purchase order"]);
    await page.locator(".select2-results__option").click();
    await expect(using).toContainText("Using Sample goods purchase order,");

    // The one picked is remembered
    await page.reload({ waitUntil: "domcontentloaded" });
    await page.locator("#documentPreviewToggle").click();
    await expect(using).toContainText("Using Sample project,"); // The tab being shown chooses its own document
    await page.locator("#documentPreviewType").selectOption("purchaseOrder");
    await expect(using).toContainText("Using Sample goods purchase order,");
  } finally {
    select(a.instanceId);
    dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [id]);
    await request.dispose();
  }
});

test("only people who can open the settings and see the document can preview a sample", async ({ asA, asLimitedA, tenants: { a } }) => {
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const SETTINGS = "BUSINESS:BUSINESS_SETTINGS:VIEW";
  const may = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions.join(","), a.positions.limited]);
  const refused = async (type: string) => mentions(await asLimitedA.page(address(type)), NOT_FOUND);
  try {
    may("PROJECTS:VIEW", "PROJECTS:QUOTES:VIEW", "PROJECTS:PROJECT_CREW:VIEW", "PURCHASE_ORDERS:VIEW");
    for (const type of ["quote", "changeOrder", "callSheet", "goods"]) expect(await refused(type), `${type} without the settings`).toBe(true);
    may(SETTINGS);
    for (const type of ["quote", "goods"]) expect(await refused(type), `${type} with only the settings`).toBe(true);
    may(SETTINGS, "PROJECTS:VIEW");
    for (const [type, no] of [["quote", false], ["invoice", false], ["changeOrder", true], ["callSheet", true], ["labor", true]] as const) expect(await refused(type), `${type} with projects`).toBe(no);
    may(SETTINGS, "PURCHASE_ORDERS:VIEW");
    for (const [type, no] of [["quote", true], ["labor", false]] as const) expect(await refused(type), `${type} with purchase orders`).toBe(no);
  } finally {
    may(actions);
  }
  // They are only for previewing, and nothing else knows them
  for (const url of ["/project/projectInvoice.php?id=sample&type=quote", "/purchaseOrderPdf.php?id=sample-goods", "/purchaseOrderPdf.php?id=sample-other&preview=1", "/project/?id=sample"]) {
    expect(mentions(await asA.page(url), NOT_FOUND), url).toBe(true);
  }
  // Another project's ID in what is posted isn't used in its place
  const posted = text(await preview(asA, "quote", { id: String(a.projectId) }));
  expect(posted).toContain("Sample project");
  expect(posted).not.toContain(`${a.marker} project`);
});
