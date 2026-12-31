import fs from "fs";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { newProject } from "../projects";
import { dbQuery, expect, formData, newSession, type Session, type Tenant, test } from "../tenants";

/** The clients these tests create are put away afterwards, so the clients page's first page stays the seeded ones */
test.afterEach(() => { dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE 'BillCo %' OR clients_name LIKE 'ShipCo %' OR clients_name LIKE 'CarrierCo %'"); });


/**
 * Each business chooses how its generated documents (quotes, invoices, delivery notes) look - what each is called,
 * the page size, the text in the page header and footer and which options are ticked to start with - and whether
 * masses are shown and entered in kilograms or pounds. Masses are always stored in kg.
 *
 * The seeded asset type weighs 1kg, and the seeded project has one asset of it.
 */

async function ok(response: Promise<{ json: any }>, what: string) {
  expect((await response).json, what).toMatchObject({ result: true });
}

/** The PDF is built in the browser from a script, where Twig's JS escaping writes spaces and the like as " " */
function jsEscaped(text: string) {
  return text.replace(/[^A-Za-z0-9,._]/g, (c) => `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`);
}

async function document(session: Session, t: Tenant, type: "invoice" | "quote" | "deliveryNote") {
  const page = await session.page(`/project/projectInvoice.php?id=${t.projectId}&type=${type}&assets=1&masses=1&totalmass=1&paymentTerms=1`);
  expect(page.status, `opening the ${type}`).toBe(200);
  return page.body;
}

/** Other specs expect the settings a new business has */
function reset(...tenants: Tenant[]) {
  for (const t of tenants) {
    dbQuery("UPDATE instances SET instances_config_documents = NULL, instances_config_massUnit = 'kg' WHERE instances_id = ?", [t.instanceId]);
    dbQuery("UPDATE userInstances SET userInstances_documentDefaults = NULL WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [t.instanceId]);
  }
}

test.afterEach(({ tenants: { a, b } }) => reset(a, b));

test("a business's documents use its names, page size, header and footer", async ({ asA, playwright, tenants: { a, b, password } }) => {
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  const before = await document(asA, a, "deliveryNote");
  expect(before).toContain('text: "Delivery\\u0020Note"');
  expect(before).toContain("pageSize: 'A4'");
  expect(before).toContain("Generated\\u0020by\\u0020AnthroRMS");
  // Not on the first page unless the business asks, and on every page after it
  expect(before).toContain("currentPage === 1 && !false ? null");

  await ok(asA.api("/api/instances/editInstanceDocuments.php", {
    pageSize: "LETTER", name_deliveryNote: "Manifest", name_quote: "Estimate", headerText: "Header by e2e", footerText: "Footer by e2e",
    firstPage: "true", deliveryNoteFooter: "Received by: ____",
  }), "saving the settings");

  const manifest = await document(asA, a, "deliveryNote");
  expect(manifest).toContain('text: "Manifest"');
  expect(manifest).not.toContain("Delivery\\u0020Note");
  expect(manifest).toContain("pageSize: 'LETTER'");
  expect(manifest).toContain(jsEscaped("Header by e2e"));
  expect(manifest).toContain(jsEscaped("Footer by e2e"));
  expect(manifest).not.toContain("Generated\\u0020by\\u0020AnthroRMS");
  expect(manifest).toContain("currentPage === 1 && !true ? null");
  expect(manifest).toContain('"text":"Received by: ____"');
  expect(await document(asA, a, "quote")).toContain('text: "Estimate"');
  // Names that weren't set keep their default, and the delivery note's footer stays off other documents
  const invoice = await document(asA, a, "invoice");
  expect(invoice).toContain('text: "Invoice"');
  expect(invoice).not.toContain("Received by: ____");

  const project = (await asA.page(`/project/?id=${a.projectId}`)).body;
  expect(project).toContain("Create Manifest");
  expect(project).toContain("Create Estimate");
  expect(project).toContain("Create Invoice");

  // Only what is sent changes
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { name_deliveryNote: "" }), "clearing one name");
  const cleared = await document(asA, a, "deliveryNote");
  expect(cleared).toContain('text: "Delivery\\u0020Note"');
  expect(cleared).toContain("pageSize: 'LETTER'");

  // Another business's documents are its own
  const other = await document(asB, b, "deliveryNote");
  expect(other).toContain("pageSize: 'A4'");
  expect(other).not.toContain(jsEscaped("Header by e2e"));
});

test("settings that aren't recognised are refused or ignored", async ({ asA, tenants: { a } }) => {
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { pageSize: "A0" })).json).toMatchObject({ result: false });
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { defaultsType: "receipt", defaults: { assets: "false" } })).json).toMatchObject({ result: false });
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { defaultsType: "quote", defaults: { assets: "false", "<script>": "true", subProjects: "true" } }), "saving defaults");
  const stored = JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json);
  expect(stored.defaults.quote).toEqual({ assets: false });

  await ok(asA.api("/api/instances/editInstance.php", { formData: formData({ instances_phone: "01234 567890", instances_config_massUnit: "stone" }) }), "an unknown unit");
  expect(dbQuery("SELECT instances_config_massUnit unit FROM instances WHERE instances_id = ?", [a.instanceId])).toEqual([{ unit: "kg" }]);
});

test("the generate PDF form starts with the options saved for each type of document", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const box = (name: string) => page.locator(`#pdfGenerateModal input[name="${name}"]`);
  const open = async (type: "Quote" | "Invoice" | "Delivery Note") => {
    await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
    await page.locator('.nav-link[href="#file-view"]').click();
    await page.getByRole("button", { name: `Create ${type}`, exact: true }).click();
    await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${type}`);
  };

  await open("Quote");
  await expect(box("clientAddress")).toBeChecked();
  await expect(box("checkboxes")).not.toBeChecked();
  await box("clientAddress").uncheck();
  await box("checkboxes").check();
  await page.locator("#pdfSaveDefaults").click();
  await expect(page.locator("#pdfSaveDefaults")).toHaveText("Saved as the default for everyone");

  await open("Quote");
  await expect(box("clientAddress")).not.toBeChecked();
  await expect(box("checkboxes")).toBeChecked();
  await expect(box("venue")).toBeChecked();

  // Each type has its own, and a delivery note's hidden finance options stay off
  await open("Invoice");
  await expect(box("clientAddress")).toBeChecked();
  await expect(box("checkboxes")).not.toBeChecked();
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { defaultsType: "deliveryNote", defaults: { finance: "true", comments: "true" } }), "saving delivery note defaults");
  await open("Delivery Note");
  await expect(box("comments")).toBeChecked();
  await expect(box("finance")).not.toBeChecked();
  await expect(box("clientAddress")).toBeChecked();

  // A user's own defaults go on top of the business's, until they go back to the business's
  await open("Quote");
  await expect(page.locator("#pdfClearMyDefaults")).toBeHidden();
  await box("clientAddress").check();
  await box("venue").uncheck();
  await page.locator("#pdfSaveMyDefaults").click();
  await expect(page.locator("#pdfSaveMyDefaults")).toHaveText("Saved as my default");
  await open("Quote");
  await expect(box("clientAddress")).toBeChecked();
  await expect(box("venue")).not.toBeChecked();
  await expect(box("checkboxes")).toBeChecked();
  await page.locator("#pdfClearMyDefaults").click();
  await expect(box("clientAddress")).not.toBeChecked();
  await open("Quote");
  await expect(box("clientAddress")).not.toBeChecked();
  await expect(box("checkboxes")).toBeChecked();
});

test("a user's own defaults are theirs alone", async ({ asA, asLimitedA, tenants: { a } }) => {
  await ok(asA.api("/api/projects/documentDefaults.php", { defaultsType: "invoice", defaults: { venue: "false", "<script>": "true" } }), "saving my defaults");
  expect((await asA.api("/api/projects/documentDefaults.php", { defaultsType: "receipt", defaults: { venue: "false" } })).json).toMatchObject({ result: false });
  const stored = dbQuery<{ user: number; json: string }>(
    "SELECT users_userid user, userInstances_documentDefaults json FROM userInstances WHERE userInstances_documentDefaults IS NOT NULL",
  );
  expect(stored.map((row) => row.user)).toEqual([a.users.full.id]);
  expect(JSON.parse(stored[0].json).invoice).toEqual({ venue: false });
  expect((await asA.page(`/project/?id=${a.projectId}`)).body).toContain('"invoice":{"venue":false}');
  expect((await asLimitedA.page(`/project/?id=${a.projectId}`)).body).not.toContain('"invoice":{"venue":false}');
});

test("the generate PDF form previews the document as its options change", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.setViewportSize({ width: 1400, height: 900 });
  await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
  await page.locator('.nav-link[href="#file-view"]').click();
  await page.getByRole("button", { name: "Create Quote", exact: true }).click();
  const frame = page.locator("#pdfPreviewFrame");
  await expect(frame).toHaveAttribute("src", /projectInvoice\.php\?.*type=quote.*clientAddress=on.*preview=1/);
  // The preview is the document itself, made in the page and not downloaded or stored
  const files = () => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE instances_id = ?", [a.instanceId])[0].n;
  const before = files();
  await expect(page.frameLocator("#pdfPreviewFrame").locator("body")).toHaveAttribute("data-preview-bytes", /^[1-9]\d{3,}$/);
  expect(files()).toBe(before);
  await page.locator('#pdfGenerateModal input[name="clientAddress"]').uncheck();
  await expect(frame).not.toHaveAttribute("src", /clientAddress=on/);
});

test("more of a document can be changed: wording, dates, references, logo, colour and text", async ({ asA, tenants: { a } }) => {
  const before = await document(asA, a, "quote");
  expect(before).toContain('"Our Reference:"');
  expect(before).toContain(jsEscaped("1 Jan 2030 09:00am"));
  expect(before).toContain('"v1"');
  expect(before).toContain("fillColor: '#E8E8E8'");

  await ok(asA.api("/api/instances/editInstanceDocuments.php", {
    label_reference: "Job No", label_equipment: "Gear </script>", dateFormat: "M j, Y", timeFormat: "g:i A", reference_quote: "Q-{project}-{version}",
    logoAlign: "left", logoSize: "large", accentColour: "#102030", intro_quote: "Thank you for asking.", signature_quote: "Accepted by",
  }), "saving the settings");
  const quote = await document(asA, a, "quote");
  expect(quote).toContain('"Job No:"');
  expect(quote).not.toContain("Our Reference");
  expect(quote).not.toContain("Gear </script>");
  expect(quote).toContain(jsEscaped("Jan 1, 2030 9:00 AM"));
  expect(quote).toContain(`"Q\\u002D${a.projectId}\\u002D1"`);
  expect(quote).toContain("fillColor: '#102030'");
  expect(quote).toContain("color: '#FFFFFF'");
  expect(quote).toContain('"text":"Thank you for asking."');
  expect(quote).toContain('"Accepted by:"');
  // The opening text, signature line and reference are the quote's alone
  const invoice = await document(asA, a, "invoice");
  expect(invoice).not.toContain("Thank you for asking.");
  expect(invoice).not.toContain("Accepted by");
  expect(invoice).toContain('"v1"');

  for (const bad of [{ dateFormat: "\\e\\v\\i\\l" }, { accentColour: "red" }, { logoSize: "huge" }]) {
    expect((await asA.api("/api/instances/editInstanceDocuments.php", bad)).json, JSON.stringify(bad)).toMatchObject({ result: false });
  }
});

test("settings can be previewed before they are saved", async ({ asA, tenants: { a } }) => {
  const preview = await asA.api(`/project/projectInvoice.php?id=${a.projectId}&type=deliveryNote&preview=1`, { name_deliveryNote: "Manifest", pageSize: "LETTER" });
  expect(preview.body).toContain('text: "Manifest"');
  expect(preview.body).toContain("pageSize: 'LETTER'");
  expect(preview.body).toContain("previewBytes");
  expect(dbQuery("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])).toEqual([{ json: null }]);
  expect(await document(asA, a, "deliveryNote")).toContain("pageSize: 'A4'");

  const settings = (await asA.page("/instances/configuration/invoices.php")).body;
  expect(settings).toContain('id="documentPreview"');
});

test("the settings page has a tab for each part, one Save for all of it, and a preview that follows the tab", async ({ page, tenants: { a, password } }) => {
  const instance = () => dbQuery<Record<string, unknown>>("SELECT * FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  const before = instance();
  try {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    await page.setViewportSize({ width: 1440, height: 1000 });
    // An address with a tab's name opens that tab
    await page.goto("/instances/configuration/invoices.php#quote", { waitUntil: "domcontentloaded" });
    await expect(page.locator("#documentsPane_quote")).toBeVisible();
    await expect(page.locator("#documentsTabs .nav-link.active")).toHaveText("Quote");
    await expect(page.locator("#documentsTabs .nav-link")).toHaveText(["Look & layout", "Invoice", "Quote", "Delivery note", "Change order", "Call sheet", "Purchase orders", "Wording"]);

    // What each tab holds: the fields shared by every document on the first, each document's own on its tab
    const fields = await page.evaluate(() => Object.fromEntries([...document.querySelectorAll("#documentSettings .tab-pane")].map((pane) => [
      pane.id.replace("documentsPane_", ""),
      [...new Set([...pane.querySelectorAll("input, select, textarea")].map((field) => (field as HTMLInputElement).name || field.id))],
    ])));
    const own = (type: string, footer: string, extra: string[] = []) => [
      `name_${type}`, `prefix_${type}`, `reference_${type}`, `signature_${type}`, `party_${type}_billTo`, `party_${type}_shipTo`, `party_${type}_carrier`, `intro_${type}`, footer, ...extra, `cover_${type}`,
    ];
    expect(fields.look).toEqual(["layout", "pageSize", "dateFormat", "timeFormat", "logoAlign", "logoSize", "documentsUseAccent", "documentsAccent", "accentColour", "headerText", "footerText", "firstPage", "showCrewNames", "showSupplierNames", "coverLayout", "coverAlign"]);
    expect(fields.invoice).toEqual(own("invoice", "instances_termsAndPayment", ["mailPaymentsTo"]));
    expect(fields.quote).toEqual(own("quote", "instances_quoteTerms", ["startMuted"]));
    expect(fields.deliveryNote).toEqual(own("deliveryNote", "deliveryNoteFooter"));
    // Always signed for, and with no cover page; a call sheet has no number either, and isn't addressed to anyone
    expect(fields.changeOrder).toEqual(own("changeOrder", "changeOrderTerms").slice(0, -1));
    expect(fields.callSheet).toEqual(["name_callSheet", "signature_callSheet", "intro_callSheet", "callSheetFooter"]);
    expect(fields.purchaseOrder).toEqual(["prefix_poLabor", "prefix_poSubrental", "prefix_poService", "prefix_poGoods", "poTerms", "poSignature", "poVendorSignature", "poEmailSubject", "poEmailMessage", "poQuoteEmailSubject", "poQuoteEmailMessage", "poConfirmLink", "vendorPaperwork", "vendorPaperworkRequired", "vendorPaperworkRequired_w9", "vendorPaperworkRequired_insurance", "vendorPaperworkRequired_contract", "billToleranceAmount", "billTolerancePercent", "billsAutoApprove", "billsNotOwnApproval", "billsBlockPaperwork", "poAutoClose",
      "budgetAlertPercent", "poDraftDays", "account_equipmentRevenue", "account_salesRevenue", "account_subrentalRevenue", "account_laborRevenue", "account_deposits", "account_paymentsReceived", "account_laborCost", "account_subrentalCost", "account_serviceCost", "account_goodsCost", "account_expenses", "account_salesTax", "account_shipping", "account_vendorPayments", "account_vendorCredits", "account_vendorDiscounts"]);
    expect(fields.wording.length).toBeGreaterThan(10);
    expect(fields.wording.filter((name) => !name.startsWith("label_"))).toEqual([]);
    // "Mail payments to" is the Invoice tab's alone
    await expect(page.locator('#documentSettings [name="mailPaymentsTo"]')).toHaveCount(1);

    // The formatting help, once in the page, shows under the box whose link was clicked
    await expect(page.locator(".documentsFormattingLink")).toHaveCount(14);
    await page.locator("#documentsPane_quote .documentsFormattingLink").first().click();
    await expect(page.locator("#documentsPane_quote .form-group").filter({ has: page.locator("#documentsIntro_quote") }).locator("#documentsFormattingHelp")).toBeVisible();

    // The preview opens on its button, over the page at this width, showing the tab's document
    const preview = page.locator("#documentPreview");
    const previewing = () => page.locator("#documentPreviewForm");
    await expect(preview).toBeHidden();
    await page.locator("#documentPreviewToggle").click();
    await expect(preview).toBeVisible();
    await expect(page.locator("#documentPreviewType")).toHaveValue("quote");
    await expect(previewing()).toHaveAttribute("action", /type=quote&/);
    await expect(page.frameLocator("#documentPreview").locator("body")).toHaveAttribute("data-preview-bytes", /^[1-9]\d{3,}$/);
    const box = (await page.locator("#documentPreviewColumn").boundingBox())!;
    expect(Math.round(box.x + box.width)).toBe(1440);
    // It follows the tab, and the address follows it too; the tabs that aren't a document keep the one last shown
    await page.locator("#documentsTab_invoice").click();
    await expect(page.locator("#documentPreviewType")).toHaveValue("invoice");
    await expect(previewing()).toHaveAttribute("action", /type=invoice&/);
    await expect(page).toHaveURL(/invoices\.php#invoice$/);
    // At this width it covers the right of the page until it is closed
    await page.locator("#documentPreviewClose").click();
    await expect(preview).toBeHidden();
    await page.locator("#documentsTab_wording").click();
    await expect(page).toHaveURL(/invoices\.php#wording$/);
    await page.locator("#documentsTab_look").click();
    await expect(page).toHaveURL(/invoices\.php$/);
    await page.locator("#documentPreviewToggle").click();
    await expect(page.locator("#documentPreviewType")).toHaveValue("invoice");
    await expect(previewing()).toHaveAttribute("action", /type=invoice&/);
    await page.locator("#documentPreviewClose").click();
    await expect(preview).toBeHidden();

    // One Save stores a footer and a generated-document setting together, each through the endpoint it always used
    const sent: { url: string; data: string }[] = [];
    page.on("request", (request) => { if (request.method() === "POST" && request.url().includes("/api/")) sent.push({ url: request.url(), data: decodeURIComponent(request.postData() ?? "") }); });
    await page.locator("#documentsTab_quote").click();
    await page.locator("#instances_quoteTerms").fill("E2E footer saved with the rest");
    await page.locator("#documentsName_quote").fill("E2E Estimate");
    await expect(page.locator("#documentsSave")).toBeInViewport();
    const reloaded = page.waitForEvent("load");
    await page.locator("#documentsSave").click();
    await reloaded;
    await expect(page.locator("#documentsPane_quote")).toBeVisible();
    await expect(page.locator("#instances_quoteTerms")).toHaveValue("E2E footer saved with the rest");
    await expect(page.locator("#documentsName_quote")).toHaveValue("E2E Estimate");
    expect(sent.map((request) => request.url.replace(/^.*\/api\//, ""))).toEqual(["instances/editInstanceDocuments.php", "instances/editInstance.php"]);
    expect([...sent[1].data.matchAll(/formData\[\d+\]\[name\]=([^&]+)/g)].map((match) => match[1])).toEqual(["instances_termsAndPayment", "instances_quoteTerms"]);
    expect(sent[0].data).not.toContain("instances_");
    // Nothing else changed: the other footer is as it was, and so is the rest of the business
    const after = instance();
    expect(after.instances_quoteTerms).toBe("E2E footer saved with the rest");
    expect(JSON.parse(after.instances_config_documents as string).names).toEqual({ invoice: "", quote: "E2E Estimate", deliveryNote: "", changeOrder: "", callSheet: "" });
    const rest = (row: Record<string, unknown>) => ({ ...row, instances_quoteTerms: null, instances_config_documents: null });
    expect(rest(after)).toEqual(rest(before));
  } finally {
    dbQuery("UPDATE instances SET instances_quoteTerms = ? WHERE instances_id = ?", [before.instances_quoteTerms, a.instanceId]);
  }
});

test("dollars are written with a plain $", async ({ asA, tenants: { a } }) => {
  try {
    dbQuery("UPDATE instances SET instances_config_currency = 'USD' WHERE instances_id = ?", [a.instanceId]);
    const data = await asA.api("/api/projects/data.php", { instances_id: a.instanceId, id: a.projectId });
    expect(data.json.response.FINANCIALS.formattedValue).toMatch(/^\$\d/);
  } finally {
    dbQuery("UPDATE instances SET instances_config_currency = 'GBP' WHERE instances_id = ?", [a.instanceId]);
  }
});

test("masses are shown and entered in the business's unit, and stored in kg", async ({ asA, playwright, tenants: { a, b, password } }) => {
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  expect((await asA.page(`/asset.php?id=${a.assetTypeId}`)).body).toContain("1.00kg");
  await ok(asA.api("/api/instances/editInstance.php", { formData: formData({ instances_config_massUnit: "lb" }) }), "choosing pounds");

  const asset = (await asA.page(`/asset.php?id=${a.assetTypeId}`)).body;
  expect(asset).toContain("2.20lb");
  expect(asset).not.toContain("1.00kg");
  expect(asset).toContain('name="assetTypes_mass" value="2.205"');
  const deliveryNote = await document(asA, a, "deliveryNote");
  expect(deliveryNote).toContain("2.20lb");
  expect(deliveryNote).not.toMatch(/\d(\.\d+)?kg/);
  const data = await asA.api("/api/projects/data.php", { instances_id: a.instanceId, id: a.projectId });
  expect(data.json.response.FINANCIALS.formattedMass).toBe("2.20lb");
  expect(data.json.response.FINANCIALS.mass).toBe(1);

  // What the form sends in pounds is stored in kg; without massUnit (the app) it is kg as before
  const typeMass = () => Number(dbQuery<{ mass: string }>("SELECT assetTypes_mass mass FROM assetTypes WHERE assetTypes_id = ?", [a.assetTypeId])[0].mass);
  const type = dbQuery<{ name: string; manufacturer: number }>("SELECT assetTypes_name name, manufacturers_id manufacturer FROM assetTypes WHERE assetTypes_id = ?", [a.assetTypeId])[0];
  const edit = (fields: Record<string, string | number>) => asA.api("/api/assets/editAssetType.php", {
    instances_id: a.instanceId, formData: formData({ assetTypes_id: a.assetTypeId, assetTypes_name: type.name, manufacturers_id: type.manufacturer, assetTypes_dayRate: "10.00", assetTypes_weekRate: "30.00", assetTypes_value: "100.00", ...fields }),
  });
  await ok(edit({ assetTypes_mass: 10, massUnit: "lb" }), "editing the type in pounds");
  expect(typeMass()).toBeCloseTo(4.53592, 5);
  await ok(edit({ assetTypes_mass: 1 }), "editing the type in kg");
  expect(typeMass()).toBe(1);

  // Another business keeps its own unit
  expect((await asB.page(`/asset.php?id=${b.assetTypeId}`)).body).toContain("1.00kg");
});

test("the copy that is downloaded is the copy that is stored", async ({ page, asA, tenants: { a, password } }) => {
  // With file storage on the PDF is uploaded and then downloaded. It used to be made twice, and pdfmake draws
  // lines (the accent rule, the signature line) in the wrong place the second time
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { accentColour: "#102030", signature_quote: "Accepted by" }), "saving the settings");
  dbQuery("INSERT INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled') ON DUPLICATE KEY UPDATE config_value = 'Enabled'");
  try {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    let stored = Buffer.alloc(0);
    await page.route("**/api/s3files/uploadProjectInvoice.php", async (route) => {
      stored = route.request().postDataBuffer()!;
      await route.fulfill({ json: { result: true, response: { url: "stored" } } });
    });
    const download = page.waitForEvent("download");
    await page.goto(`/project/projectInvoice.php?id=${a.projectId}&type=quote&assets=1`).catch(() => {});
    const downloaded = fs.readFileSync(await (await download).path());
    expect(downloaded.subarray(0, 5).toString()).toBe("%PDF-");
    expect(stored.includes(downloaded), "the upload holds the downloaded file, byte for byte").toBe(true);
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'FILES_ENABLED'");
  }
});

test("a document can start with a cover page", async ({ asA, tenants: { a } }) => {
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: "Cover text by e2e", firstPage: "true" }), "saving the cover text");
  const url = `/project/projectInvoice.php?id=${a.projectId}&type=quote&assets=1`;
  const without = (await asA.page(url)).body;
  expect(without).not.toContain('"Prepared for"');
  expect(without).not.toContain("Cover text by e2e");
  expect(without).toContain("currentPage === 1 && !true ? null");

  const withCover = (await asA.page(`${url}&coverPage=on`)).body;
  expect(withCover).toContain('"Prepared for"');
  expect(withCover).toContain('"text":"Cover text by e2e"');
  // The cover comes before the rest, and has no page header or footer, whatever the business chose for first pages
  expect(withCover.indexOf('"Prepared for"')).toBeLessThan(withCover.indexOf('"Our Reference:"'));
  expect(withCover).toContain("currentPage === 1 && !false ? null");
  // Its text is the quote's alone
  expect((await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=invoice&coverPage=on`)).body).not.toContain("Cover text by e2e");
});

test("the cover page can be the business's own formatted text alone", async ({ asA, tenants: { a } }) => {
  const text = ["# Welcome to {business}", "", "Quote for **{project}**, prepared for *{client}*.", "Second line </script>", "", "- One", "- Two", "", "---", "1. First"].join("\n");
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: text, coverLayout: "custom", coverAlign: "right" }), "saving the cover");
  const body = (await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote&coverPage=on`)).body;
  const stack = JSON.parse(body.match(/\{ stack: (\[.*\]), alignment: 'right' \},/)![1]);
  expect(stack).toMatchObject([
    { text: [{ text: `Welcome to ${a.marker} Ltd` }], fontSize: 28, bold: true },
    { text: [{ text: "Quote for " }, { text: `${a.marker} project`, bold: true }, { text: ", prepared for " }, { text: `${a.marker} client`, italics: true }, { text: "." }, { text: "\n" }, { text: "Second line </script>" }] },
    { ul: [{ text: [{ text: "One" }] }, { text: [{ text: "Two" }] }] },
    { canvas: [{ type: "line" }] },
    { ol: [{ text: [{ text: "First" }] }] },
  ]);
  // Nothing typed gets out of the text it is in, and the standard cover's own lines are gone
  expect(body).not.toContain("Second line </script>");
  expect(body).not.toContain('"Prepared for"');
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { coverLayout: "fancy" })).json).toMatchObject({ result: false });
});

test("footers are formatted too, and keep what was typed as text", async ({ asA, tenants: { a } }) => {
  const terms = dbQuery<{ terms: string }>("SELECT instances_quoteTerms terms FROM instances WHERE instances_id = ?", [a.instanceId])[0].terms;
  try {
    await ok(asA.api("/api/instances/editInstance.php", { formData: formData({ instances_quoteTerms: "## Deposit Policy\nA **50%** deposit for {project} & <b>more</b>" }) }), "saving the footer");
    const body = (await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote&paymentTerms=on`)).body;
    expect(body).toContain('"text":[{"text":"Deposit Policy"}],"fontSize":20,"bold":true');
    expect(body).toContain(`{"text":"A "},{"text":"50%","bold":true},{"text":" deposit for ${a.marker} project \\u0026 more"}`);
    expect((await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote`)).body).not.toContain("Deposit Policy");
  } finally {
    dbQuery("UPDATE instances SET instances_quoteTerms = ? WHERE instances_id = ?", [terms, a.instanceId]);
  }
});

test("the cover's text can start new pages", async ({ asA, tenants: { a } }) => {
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: "Welcome\n===\n## Terms\nPay on time\n===\nMore terms", coverLayout: "custom", coverAlign: "left" }), "saving the cover");
  const body = (await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote&coverPage=on`)).body;
  const stack = JSON.parse(body.match(/\{ stack: (\[.*\]), alignment: 'left' \},/)![1]);
  expect(stack.map((node: any) => node.pageBreak ?? null)).toEqual([null, "after", null, null, "after", null]);
  // Only the first of them is without the page header and footer
  expect(body).toContain("currentPage === 1 && !false ? null");
});

test("the text is Markdown, with tables, and keeps its blanks, rules and placeholders", async ({ asA, tenants: { a } }) => {
  const text = [
    "Total", "---", "1. One", "After the list", "", "3. Three", "   - inside", "", "> Quoted for {client}", "",
    "| Item | Qty | Sign |", "|:-----|:-:|--------:|", "| {project} | 2 | ____ |", "| | | |", "",
    "| | |", "|--|--|", "| Name | |", "",
    "#### For {client}", "Signed: ________ on __/__/____ at the_snake_case_place", "___", "[Email us](mailto:{managerEmail}) or [not this](javascript:alert(1))",
  ].join("\n");
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: text, coverLayout: "custom", coverAlign: "left" }), "saving the cover");
  const body = (await asA.page(`/project/projectInvoice.php?id=${a.projectId}&type=quote&coverPage=on`)).body;
  const stack = JSON.parse(body.match(/\{ stack: (\[.*\]), alignment: 'left' \},/)![1]);
  const empty = { text: " " };
  expect(stack).toMatchObject([
    // A line of dashes is a rule, not what makes the line above it a heading
    { text: [{ text: "Total" }] }, { canvas: [{ type: "line" }] },
    // Text after a list isn't part of its last item, and a list starts from its own number
    { ol: [{ text: [{ text: "One" }] }] }, { text: [{ text: "After the list" }] },
    { ol: [{ stack: [{ text: [{ text: "Three" }] }, { ul: [{ text: [{ text: "inside" }] }] }] }], start: 3 },
    { table: { body: [[{ stack: [{ text: [{ text: `Quoted for ${a.marker} client` }] }] }]] }, layout: "documentQuote" },
    // Its rows aren't split over pages and its headings are printed again on each; the dashes say how wide and which side
    { table: { headerRows: 1, dontBreakRows: true, keepWithHeaderRows: 1, widths: ["33.33%", "16.67%", "50%"], body: [
      [{ text: [{ text: "Item" }], bold: true, alignment: "left" }, { text: [{ text: "Qty" }], bold: true, alignment: "center" }, { text: [{ text: "Sign" }], bold: true, alignment: "right" }],
      [{ text: [{ text: `${a.marker} project` }] }, { text: [{ text: "2" }] }, { text: [{ text: "____" }] }],
      [empty, empty, empty],
    ] }, layout: "documentTable" },
    // With no headings, only its rows are printed
    { table: { dontBreakRows: true, widths: ["50%", "50%"], body: [[{ text: [{ text: "Name" }] }, empty]] } },
    { text: [{ text: `For ${a.marker} client` }], fontSize: 13, bold: true, headlineLevel: 4 },
    // Underscores are blanks to write on, never emphasis or a rule; a link only opens a web page, an email or a call
    { text: [
      { text: "Signed: ________ on __/__/____ at the_snake_case_place" }, { text: "\n" }, { text: "___" }, { text: "\n" },
      { text: "Email us", link: expect.stringMatching(/^mailto:[^{}]+@[^{}]+$/) }, { text: " or " }, { text: "not this" },
    ] },
  ]);
  expect(stack[2].start ?? 1).toBe(1);
  expect(stack[7].table.headerRows).toBeUndefined();
  expect(stack[9].text[6].link).toBeUndefined();
  // Copying "fi" and "fl" out of the PDF needs them printed as two letters
  expect(body).toContain("defaultStyle: docSetup.style()");
  expect(body).toContain("fontFeatures: { liga: false }");
});

test("a cover can hold pages of terms", async ({ asA, tenants: { a } }) => {
  const long = "Terms ".repeat(4500).trim(); // 26,999 characters
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: long, cover_invoice: long, cover_deliveryNote: long }), "saving long covers");
  const stored = JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json);
  expect(stored.cover.deliveryNote).toBe(long);
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { cover_quote: "x".repeat(30010) }), "saving a cover that is too long");
  const cut = JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json);
  expect(cut.cover.quote).toHaveLength(30000);
});

test("a business chooses which of the bill-to, ship-to and carrier each document names", async ({ asA, tenants: { a } }) => {
  const stamp = Date.now();
  const client = async (name: string, extra: Record<string, unknown> = {}) => {
    const id = (await asA.api("/api/clients/new.php", { instances_id: a.instanceId, clients_name: `${name} ${stamp}` })).json.response.clients_id as number;
    if (extra.carrier) dbQuery("UPDATE clients SET clients_isCarrier = 1 WHERE clients_id = ?", [id]);
    return { id, name: `${name} ${stamp}` };
  };
  const billTo = await client("BillCo"), shipTo = await client("ShipCo"), carrier = await client("CarrierCo", { carrier: true });
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-07-01 09:00:00", end: "2037-07-01 18:00:00" });
  const [{ type }] = dbQuery<{ type: number }>("SELECT projectsTypes_id type FROM projects WHERE projects_id = ?", [project]);
  const [{ was }] = dbQuery<{ was: number }>("SELECT projectsTypes_config_client was FROM projectsTypes WHERE projectsTypes_id = ?", [type]);
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = ?", [type]);
  try {
    await ok(asA.api("/api/projects/changeClient.php", { instances_id: a.instanceId, projects_id: project, clients_id: billTo.id }), "bill-to");
    const doc = async (kind: string) => (await asA.page(`/project/projectInvoice.php?id=${project}&type=${kind}&assets=1`)).body;
    const names = (body: string) => [billTo, shipTo, carrier].filter((c) => body.includes(`text: "${jsEscaped(c.name)}",\n                            style: { bold: true}`)).map((c) => c.name);

    // Without a ship-to, every document names the client, as they did before there were ship-to clients
    for (const kind of ["quote", "invoice", "deliveryNote"]) expect(names(await doc(kind)), `${kind} before a ship-to`).toEqual([billTo.name]);

    await ok(asA.api("/api/projects/changeShipping.php", { instances_id: a.instanceId, projects_id: project, shipToClients_id: shipTo.id, carrierClients_id: carrier.id }), "ship-to and carrier");
    expect(names(await doc("quote"))).toEqual([billTo.name]);
    expect(names(await doc("invoice"))).toEqual([billTo.name]);
    const delivery = await doc("deliveryNote");
    expect(names(delivery)).toEqual([shipTo.name, carrier.name]);
    expect(delivery).toContain(`text: "Ship to"`);
    expect(delivery).toContain(`text: "Carrier"`);

    // The business's own choice, and its own wording for the labels
    await ok(asA.api("/api/instances/editInstanceDocuments.php", { instances_id: a.instanceId, parties_quote: "billTo,shipTo", parties_deliveryNote: "billTo,carrier", label_shipTo: "Deliver to" }), "choosing parties");
    expect(names(await doc("quote"))).toEqual([billTo.name, shipTo.name]);
    expect(await doc("quote")).toContain(`text: "Deliver to"`);
    expect(names(await doc("deliveryNote"))).toEqual([billTo.name, carrier.name]);
    expect(names(await doc("invoice"))).toEqual([billTo.name]);
    await ok(asA.api("/api/instances/editInstanceDocuments.php", { instances_id: a.instanceId, parties_invoice: "" }), "no parties");
    expect(names(await doc("invoice"))).toEqual([]);

    // Unknown parties are refused and change nothing, and the settings page shows the choice
    expect((await asA.api("/api/instances/editInstanceDocuments.php", { instances_id: a.instanceId, parties_quote: "billTo,everyone" })).json).toMatchObject({ result: false });
    expect(names(await doc("quote"))).toEqual([billTo.name, shipTo.name]);
    const settingsPage = (await asA.page("/instances/configuration/invoices.php")).body;
    expect(settingsPage).toMatch(/id="party_quote_shipTo"[^>]*checked/);
    expect(settingsPage).not.toMatch(/id="party_invoice_billTo"[^>]*checked/);
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = ? WHERE projectsTypes_id = ?", [was, type]);
  }
});

test.describe("previewing the settings", () => {
  const PROJECT_TYPE = "Preview parties";
  const SHOWN = "Preview payee";
  const instance = (t: Tenant) => dbQuery<Record<string, unknown>>("SELECT * FROM instances WHERE instances_id = ?", [t.instanceId])[0];

  test.afterEach(({ tenants: { a } }) => {
    dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projectsTypes_id IN (SELECT projectsTypes_id FROM projectsTypes WHERE projectsTypes_name = ? AND instances_id = ?)", [PROJECT_TYPE, a.instanceId]);
    dbQuery("UPDATE projectsTypes SET projectsTypes_deleted = 1 WHERE projectsTypes_name = ? AND instances_id = ?", [PROJECT_TYPE, a.instanceId]);
    dbQuery("UPDATE locations SET locations_deleted = 1 WHERE locations_name = 'Preview Hall'");
    dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE purchaseOrders_payeeName = ?", [SHOWN]);
  });

  /** The business's newest project, which the settings page previews: it has a client and a venue, and no ship-to or carrier */
  async function previewProject(asA: Session, a: Tenant) {
    dbQuery("INSERT INTO projectsTypes (projectsTypes_name, instances_id, projectsTypes_config_venue, projectsTypes_config_client) VALUES (?, ?, 1, 1)", [PROJECT_TYPE, a.instanceId]);
    const [{ type }] = dbQuery<{ type: number }>("SELECT MAX(projectsTypes_id) type FROM projectsTypes WHERE projectsTypes_name = ?", [PROJECT_TYPE]);
    const clientId = async (name: string) => (await asA.api("/api/clients/new.php", { instances_id: a.instanceId, clients_name: name })).json.response.clients_id as number;
    dbQuery("INSERT INTO locations (locations_name, instances_id) VALUES ('Preview Hall', ?)", [a.instanceId]);
    const [{ venue }] = dbQuery<{ venue: number }>("SELECT MAX(locations_id) venue FROM locations WHERE locations_name = 'Preview Hall'");
    const project = await newProject(asA, a, a.users.full.id, { start: "2037-08-01 09:00:00", end: "2037-08-01 18:00:00" });
    dbQuery("UPDATE projects SET projectsTypes_id = ?, clients_id = ?, locations_id = ? WHERE projects_id = ?", [type, await clientId("BillCo Preview"), venue, project]);
    return { project, clientId };
  }
  const newPurchaseOrder = async (session: Session) =>
    (await session.api("/api/purchaseOrders/new.php", { purchaseOrders_type: "labor", purchaseOrders_payeeName: SHOWN, lines: JSON.stringify([{ quantity: "1", description: "Rigger", rate: "100" }]) })).json.response as { purchaseOrders_id: number; number: string };

  test("each layout names the parties ticked, saved or not", async ({ asA, tenants: { a } }) => {
    const { project, clientId } = await previewProject(asA, a);
    /** The names at the top, in order, with the title of each in the boxed layouts */
    const named = async (type: string, settings: Record<string, string>) => {
      const { body } = await asA.api(`/project/projectInvoice.php?id=${project}&type=${type}&preview=1&venue=on`, settings);
      const boxed = body.indexOf("docBlocks.partyBoxes([");
      const start = boxed > -1 ? boxed : body.indexOf("stack: [", body.indexOf("content: ["));
      const top = body.slice(start, body.indexOf(boxed > -1 ? "docBlocks.strip([" : 'width: "50%"', start));
      const text = [...top.matchAll(/"(?:[^"\\]|\\.)*"/g)].map((match) => JSON.parse(match[0]) as string);
      return text.filter((piece) => piece.trim() !== "" && (boxed === -1 || !/^(font|bold)/.test(piece))).join("|");
    };
    const BILL = "BillCo Preview", SHIP = "ShipCo Preview", CARRY = "CarrierCo Preview", VENUE = "Preview Hall";
    const layouts = ["current", "ruled", "accent", "soft"];
    const expected = (type: string, layout: string, parties: [string, string][]) => {
      // A change order is never in the Current layout, which prints the venue further down
      if (layout === "current" && type !== "changeOrder") return parties.map(([key, name]) => (parties.length > 1 && key !== "Bill" ? `${key}|${name}` : name)).join("|");
      const isDelivery = type === "deliveryNote", shipped = parties.some(([key]) => key === "Ship to");
      const boxes = parties.map(([key, name]) => `${{ Bill: type === "invoice" ? "Bill To" : "Client", "Ship to": isDelivery ? "Deliver To" : "Ship to" }[key] ?? key}|${name}`);
      boxes.splice(parties.findIndex(([key]) => key === "Carrier") === -1 ? boxes.length : boxes.length - 1, 0, `${isDelivery && !shipped ? "Deliver To" : "Venue"}|${VENUE}`);
      return boxes.join("|");
    };
    const check = async (cases: [string, [string, string][]][], types: string[]) => {
      for (const type of types) for (const layout of layouts) for (const [parties, names] of cases) {
        const want = expected(type, layout, names);
        expect(await named(type, { layout, [`parties_${type}`]: parties }), `${type} in ${layout} with "${parties}"`).toBe(want);
      }
    };
    // Without a ship-to or a carrier, only the client can be named
    await check([["", []], ["billTo", [["Bill", BILL]]], ["shipTo", [["Bill", BILL]]], ["billTo,shipTo,carrier", [["Bill", BILL]]], ["carrier", []]], ["invoice", "changeOrder"]);

    await ok(asA.api("/api/projects/changeShipping.php", { instances_id: a.instanceId, projects_id: project, shipToClients_id: await clientId(SHIP) }), "ship-to");
    dbQuery("UPDATE projects SET carrierClients_id = ? WHERE projects_id = ?", [await clientId(CARRY), project]);
    await check([["shipTo", [["Ship to", SHIP]]], ["billTo,shipTo,carrier", [["Bill", BILL], ["Ship to", SHIP], ["Carrier", CARRY]]]], ["quote", "invoice", "deliveryNote", "changeOrder"]);
    expect(instance(a).instances_config_documents, "a preview stores nothing").toBeNull();

    // Saved, they are printed the same. Every type is given a choice other than what it starts with
    for (const layout of layouts) {
      const types = ["quote", "invoice", "deliveryNote", "changeOrder"];
      await ok(asA.api("/api/instances/editInstanceDocuments.php", { instances_id: a.instanceId, layout, ...Object.fromEntries(types.map((type) => [`parties_${type}`, "billTo,carrier"])) }), `saving ${layout}`);
      for (const type of types) expect(await named(type, { headerText: "" }), `${type} saved in ${layout}`).toBe(expected(type, layout, [["Bill", BILL], ["Carrier", CARRY]]));
    }

    // Settings that can't be saved say so, rather than showing the saved ones
    expect((await asA.api(`/project/projectInvoice.php?id=${project}&type=quote&preview=1`, { budgetAlertPercent: "lots" })).body).toContain('id="pdfProblem"');
  });

  test("a purchase order can be previewed with settings that aren't saved", async ({ asA, asLimitedA, playwright, tenants: { a, b, password } }) => {
    const { purchaseOrders_id: id, number } = await newPurchaseOrder(asA);
    const url = `/purchaseOrderPdf.php?id=${id}&preview=1`;
    const settings = { layout: "accent", pageSize: "LETTER", prefix_poLabor: "CREW/", footerText: "Unsaved footer", poTerms: "Unsaved terms for {vendor}, {documentNumber}", poSignature: "Unsaved signature", poVendorSignature: "Unsaved vendor signature" };
    const stored = () => [instance(a), dbQuery("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id]), dbQuery("SELECT * FROM documents WHERE instances_id = ? ORDER BY documents_id", [a.instanceId]), dbQuery("SELECT COUNT(*) n FROM s3files WHERE instances_id = ?", [a.instanceId])];
    const before = stored();
    const shown = `CREW/${number.replace("LPO-", "")}`;
    const { body } = await asA.api(url, settings);
    for (const piece of ['var layout = "accent"', "pageSize: 'LETTER'", '"Unsaved footer"', `Unsaved terms for ${SHOWN}, ${shown}`, '"Unsaved signature"', '"Unsaved vendor signature"', `"${shown}"`, "previewBytes"]) {
      expect(body.replaceAll("\\/", "/")).toContain(piece);
    }
    expect(stored(), "a preview stores and numbers nothing").toEqual(before);
    // Only that response, and only a preview, uses what was posted
    for (const later of [await asA.page(url), await asA.api(`/purchaseOrderPdf.php?id=${id}`, settings)]) {
      expect(later.body).toContain(`"${number}"`);
      expect(later.body).not.toContain("Unsaved");
    }
    expect((await asA.api(url, { poDraftDays: "0" })).body).toContain('id="pdfProblem"');

    // The same checks as looking at it
    const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
    for (const session of [asLimitedA, asB]) {
      const refused = (await session.api(url, settings)).body;
      expect(refused).not.toContain(SHOWN);
      expect(refused).not.toContain("Unsaved");
    }
  });

  test("the settings page previews what is ticked, and purchase orders", async ({ page, asA, tenants: { a, password } }) => {
    await previewProject(asA, a);
    const { number } = await newPurchaseOrder(asA);
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/instances/configuration/invoices.php#quote", { waitUntil: "domcontentloaded" });
    const type = page.locator("#documentPreviewType"), using = page.locator("#documentPreviewUsing");
    /** Whether the PDF in the preview is made from a script that has some text */
    const made = (text: string) => expect.poll(async () => { const script = (await page.frameLocator("#documentPreview").locator("head").textContent())!; return script.includes("docDefinition") && script.includes(text); });
    const named = `text: "${jsEscaped("BillCo Preview")}",\n                            style: { bold: true}`; // the client is in the page header too
    await page.locator("#documentPreviewToggle").click();
    await made(named).toBe(true);
    // A box unticked shows before it is saved. The preview covers the page at this width
    await page.locator("#party_quote_billTo").evaluate((box: HTMLInputElement) => box.click());
    await made(named).toBe(false);

    // The Purchase orders tab shows one
    await page.locator("#documentPreviewClose").click();
    await page.locator("#documentsTab_purchaseOrder").click();
    await page.locator("#documentsPoSignature").fill("Signed unsaved");
    await page.locator("#documentPreviewToggle").click();
    await expect(type).toHaveValue("purchaseOrder");
    await expect(using).toContainText(`Using ${number} for ${SHOWN}`);
    await expect(page.locator("#documentPreviewCover")).toBeHidden();
    await expect(page.frameLocator("#documentPreview").locator("body")).toHaveAttribute("data-preview-bytes", /^[1-9]\d{3,}$/);
    await made("Signed unsaved").toBe(true);

    // With none to show it uses a sample
    dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = purchaseOrders_deleted + 2 WHERE instances_id = ?", [a.instanceId]);
    try {
      await page.reload({ waitUntil: "domcontentloaded" });
      await page.locator("#documentPreviewToggle").click();
      await expect(using).toContainText("Using Sample labor purchase order,");
      await made("Sample Vendor").toBe(true);
    } finally {
      dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = purchaseOrders_deleted - 2 WHERE instances_id = ? AND purchaseOrders_deleted > 1", [a.instanceId]);
    }
  });

  test("another project or purchase order can be picked for the preview, and is remembered", async ({ page, asA, tenants: { a, password } }) => {
    const picked = (await previewProject(asA, a)).project, newest = await newProject(asA, a, a.users.full.id, { start: "2037-08-02 09:00:00", end: "2037-08-02 18:00:00" });
    dbQuery("UPDATE projects SET projects_name = 'Preview picked' WHERE projects_id = ?", [picked]);
    dbQuery("UPDATE projects SET projects_name = 'Preview newest' WHERE projects_id = ?", [newest]);
    const order = await newPurchaseOrder(asA), newestOrder = await newPurchaseOrder(asA);
    const using = page.locator("#documentPreviewUsing");
    /** Does something, and gives the ID of the record that the preview asks for because of it */
    const asked = async (file: string, action: () => Promise<unknown>) => {
      const [request] = await Promise.all([page.waitForRequest((request) => request.url().includes(`/${file}?`)), action()]);
      expect(request.postData(), "the settings on the page are sent").toContain("layout=");
      return Number(new URL(request.url()).searchParams.get("id"));
    };
    const pick = async (kind: string, term: string) => {
      await page.locator(`#documentPreviewPick_${kind} .select2-selection`).click();
      await page.locator(".select2-search__field").fill(term.replace(" for", ""));
      await page.locator(".select2-results__option", { hasText: term }).click();
    };
    try {
      await cacheCdn(page.context());
      await login(page, a.users.full.email, password);
      await page.goto("/instances/configuration/invoices.php#quote", { waitUntil: "domcontentloaded" });
      const open = () => page.locator("#documentPreviewToggle").click();
      expect(await asked("projectInvoice.php", open)).toBe(newest);
      expect(await asked("projectInvoice.php", () => pick("project", "Preview picked"))).toBe(picked);
      await expect(using).toContainText("Using Preview picked, with these settings");
      expect(await asked("purchaseOrderPdf.php", () => page.locator("#documentPreviewType").selectOption("purchaseOrder"))).toBe(newestOrder.purchaseOrders_id);
      expect(await asked("purchaseOrderPdf.php", () => pick("purchaseOrder", `${order.number} for`))).toBe(order.purchaseOrders_id);
      await expect(using).toContainText(`Using ${order.number} for ${SHOWN}`);

      // Remembered for the next visit, unless it has gone since
      dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE purchaseOrders_id = ?", [order.purchaseOrders_id]);
      await page.reload({ waitUntil: "domcontentloaded" });
      expect(await asked("projectInvoice.php", open)).toBe(picked);
      expect(await asked("purchaseOrderPdf.php", () => page.locator("#documentPreviewType").selectOption("purchaseOrder"))).toBe(newestOrder.purchaseOrders_id);
      await expect(using).toContainText(`Using ${newestOrder.number} for`);

      // A deleted one is refused, whoever asks
      dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [picked]);
      for (const url of [`/project/projectInvoice.php?id=${picked}&type=quote&preview=1`, `/purchaseOrderPdf.php?id=${order.purchaseOrders_id}&preview=1`]) {
        expect((await asA.api(url, { layout: "ruled" })).body, url).toContain("404");
      }
    } finally {
      dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id IN (?, ?)", [picked, newest]);
    }
  });
});
