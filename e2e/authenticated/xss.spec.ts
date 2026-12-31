import crypto from "crypto";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { TEST_USER } from "../env";
import { login, loggedInState } from "../fixtures";
import { businessPages, placeholders, prepared, serverPages } from "../pages";
import { dbQuery, expect, formData, succeeded, test, type Tenant } from "../tenants";

/**
 * Stored cross-site scripting: anything a user types into a name, note or comment is shown to other users,
 * so a page that prints it without escaping it lets one user run script in another's browser. This gives
 * business A's records names and notes that contain script, opens every page, and fails if any of it runs
 * (or if one breaks a page's own script, which means it landed inside a <script> unescaped).
 *
 * Only plain-text fields are set; ones meant to hold HTML (CMS pages, training steps) are left alone. The fields'
 * values are put back afterwards.
 */

type Field = { table: string; idColumn: string; column: string; id: (a: Tenant) => number };
const f = (table: string, idColumn: string, column: string, id: (a: Tenant) => number): Field => ({ table, idColumn, column, id });
const FIELDS: Field[] = [
  f("projects", "projects_id", "projects_name", (a) => a.projectId),
  f("projects", "projects_id", "projects_description", (a) => a.projectId),
  f("projects", "projects_id", "projects_name", (a) => a.subProjectId),
  f("clients", "clients_id", "clients_name", (a) => a.clientId),
  f("clients", "clients_id", "clients_notes", (a) => a.clientId),
  f("clientsBrands", "clientsBrands_id", "clientsBrands_name", (a) => a.clientBrandId),
  f("clientsBrands", "clientsBrands_id", "clientsBrands_notes", (a) => a.clientBrandId),
  f("vendors", "vendors_id", "vendors_name", (a) => a.vendorId),
  f("vendors", "vendors_id", "vendors_notes", (a) => a.vendorId),
  f("vendorPaperwork", "vendorPaperwork_id", "vendorPaperwork_label", (a) => a.vendorPaperworkId),
  f("vendorPaperwork", "vendorPaperwork_id", "vendorPaperwork_notes", (a) => a.vendorPaperworkId),
  f("purchaseOrders", "purchaseOrders_id", "purchaseOrders_payeeName", (a) => a.purchaseOrderId),
  f("purchaseOrders", "purchaseOrders_id", "purchaseOrders_shipToName", (a) => a.purchaseOrderId),
  f("purchaseOrders", "purchaseOrders_id", "purchaseOrders_vendorNotes", (a) => a.purchaseOrderId),
  f("purchaseOrders", "purchaseOrders_id", "purchaseOrders_terms", (a) => a.purchaseOrderId),
  f("purchaseOrderLines", "purchaseOrderLines_id", "purchaseOrderLines_description", (a) => a.purchaseOrderLineId),
  f("purchaseOrderLines", "purchaseOrderLines_id", "purchaseOrderLines_notes", (a) => a.purchaseOrderLineId),
  f("purchaseOrderLines", "purchaseOrderLines_id", "purchaseOrderLines_description", (a) => a.subrentalLineId),
  f("purchaseOrderTemplates", "purchaseOrderTemplates_id", "purchaseOrderTemplates_name", (a) => a.purchaseOrderTemplateId),
  f("purchaseOrderReceipts", "purchaseOrderReceipts_id", "purchaseOrderReceipts_note", (a) => a.purchaseOrderReceiptId),
  f("vendorBills", "vendorBills_id", "vendorBills_number", (a) => a.vendorBillId),
  f("vendorBills", "vendorBills_id", "vendorBills_note", (a) => a.vendorBillId),
  f("vendorBills", "vendorBills_id", "vendorBills_number", (a) => a.approvedBillId),
  f("vendorBills", "vendorBills_id", "vendorBills_payeeName", (a) => a.approvedBillId),
  f("vendorPayments", "vendorPayments_id", "vendorPayments_reference", (a) => a.vendorCreditId),
  f("vendorPayments", "vendorPayments_id", "vendorPayments_note", (a) => a.vendorCreditId),
  f("instancesAddresses", "instancesAddresses_id", "instancesAddresses_name", (a) => a.businessAddressId),
  f("instancesAddresses", "instancesAddresses_id", "instancesAddresses_address", (a) => a.businessAddressId),
  f("locations", "locations_id", "locations_name", (a) => a.locationId),
  f("locations", "locations_id", "locations_address", (a) => a.locationId),
  f("manufacturers", "manufacturers_id", "manufacturers_name", (a) => a.manufacturerId),
  f("assetTypes", "assetTypes_id", "assetTypes_name", (a) => a.assetTypeId),
  f("assetCategories", "assetCategories_id", "assetCategories_name", (a) => a.categoryId),
  f("assetCategoriesGroups", "assetCategoriesGroups_id", "assetCategoriesGroups_name", (a) => a.categoryGroupId),
  f("assetGroups", "assetGroups_id", "assetGroups_name", (a) => a.assetGroupId),
  f("assets", "assets_id", "assets_notes", (a) => a.assetId),
  f("assetsMovements", "assetsMovements_id", "assetsMovements_customLocation", (a) => a.movementId),
  f("assetsAssignments", "assetsAssignments_id", "assetsAssignments_comment", (a) => a.assignmentId),
  f("assetsAssignmentsStatus", "assetsAssignmentsStatus_id", "assetsAssignmentsStatus_name", (a) => a.assignmentStatusId),
  f("projectsStatuses", "projectsStatuses_id", "projectsStatuses_name", (a) => a.projectStatusIds.first),
  f("projectsStatuses", "projectsStatuses_id", "projectsStatuses_name", (a) => a.projectStatusIds.second),
  f("projectsStatuses", "projectsStatuses_id", "projectsStatuses_description", (a) => a.projectStatusIds.first),
  f("projectsTypes", "projectsTypes_id", "projectsTypes_name", (a) => a.projectTypeId),
  f("projectsTypes", "projectsTypes_id", "projectsTypes_description", (a) => a.projectTypeId),
  f("projectsNotes", "projectsNotes_id", "projectsNotes_title", (a) => a.noteId),
  f("payments", "payments_id", "payments_reference", (a) => a.paymentId),
  f("payments", "payments_id", "payments_supplier", (a) => a.paymentId),
  f("expenses", "expenses_id", "expenses_category", (a) => a.expenseId),
  f("expenses", "expenses_id", "expenses_supplier", (a) => a.expenseId),
  f("expenses", "expenses_id", "expenses_description", (a) => a.expenseId),
  f("liabilities", "liabilities_id", "liabilities_name", (a) => a.liabilityId),
  f("liabilities", "liabilities_id", "liabilities_lender", (a) => a.liabilityId),
  f("liabilities", "liabilities_id", "liabilities_notes", (a) => a.liabilityId),
  f("liabilityTransactions", "liabilityTransactions_id", "liabilityTransactions_notes", (a) => a.liabilityTransactionId),
  f("crewAssignments", "crewAssignments_id", "crewAssignments_role", (a) => a.crewAssignmentId),
  f("crewRates", "crewRates_id", "crewRates_name", (a) => a.crewRateId),
  f("projectsVacantRoles", "projectsVacantRoles_id", "projectsVacantRoles_name", (a) => a.vacantRoleId),
  f("maintenanceJobs", "maintenanceJobs_id", "maintenanceJobs_title", (a) => a.maintenanceJobId),
  f("maintenanceJobs", "maintenanceJobs_id", "maintenanceJobs_faultDescription", (a) => a.maintenanceJobId),
  f("projectsListViews", "projectsListViews_id", "projectsListViews_name", (a) => a.sharedListViewId),
  f("projectsListViews", "projectsListViews_id", "projectsListViews_name", (a) => a.privateListViewId),
  f("cmsPages", "cmsPages_id", "cmsPages_name", (a) => a.cmsPageId),
  f("modules", "modules_id", "modules_name", (a) => a.moduleId),
  f("modulesSteps", "modulesSteps_id", "modulesSteps_name", (a) => a.moduleStepId),
  f("instancePositions", "instancePositions_id", "instancePositions_displayName", (a) => a.positions.limited),
  f("signupCodes", "signupCodes_id", "signupCodes_role", (a) => a.signupCodeId),
  f("users", "users_userid", "users_name1", (a) => a.users.limited.id),
  f("users", "users_userid", "users_name2", (a) => a.users.limited.id),
  f("users", "users_userid", "users_name2", (a) => a.users.full.id),
];

/** Runs __xss(n) if it's printed unescaped into HTML, an attribute or a script; short enough for a varchar(100) */
const payload = (n: number) => `x<img src=x onerror=__xss(${n})>'"</script><script>__xss(${n})</script>`;
const fieldName = (n: number) => `${FIELDS[n].table}.${FIELDS[n].column}`;

async function scriptsRunOpening(page: Page, url: string) {
  const problems: string[] = [];
  const onError = (error: Error) => problems.push(`a record's text broke the page's script: ${error.message}`);
  page.on("pageerror", onError);
  await page.goto(url, { waitUntil: "load" });
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
  page.off("pageerror", onError);
  const ran: number[] = await page.evaluate(() => (window as unknown as { __xssRan: number[] }).__xssRan);
  for (const n of new Set(ran)) problems.push(`script in ${fieldName(n)} ran`);
  return problems;
}

test.describe("record names and notes containing script", () => {
  let originals: { field: Field; id: number; value: unknown }[] = [];

  test.beforeAll(({ seeded: { a } }) => {
    originals = FIELDS.map((field) => {
      const id = field.id(a);
      const [row] = dbQuery<Record<string, unknown>>(`SELECT \`${field.column}\` v FROM \`${field.table}\` WHERE \`${field.idColumn}\` = ?`, [id]);
      return { field, id, value: row?.v ?? null };
    });
    FIELDS.forEach((field, n) => {
      dbQuery(`UPDATE \`${field.table}\` SET \`${field.column}\` = ? WHERE \`${field.idColumn}\` = ?`, [payload(n), field.id(a)]);
    });
    dbQuery("UPDATE instances SET instances_config_documents = '{\"vendorPaperwork\":true}' WHERE instances_id = ?", [a.instanceId]); // So that vendors' pages show it
  });
  // Opening a page changes nothing, so log in once as each user and start every test from that session
  let asA: Awaited<ReturnType<typeof loggedInState>>;
  let asAdmin: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser, seeded: { a, password } }) => {
    asA = await loggedInState(browser, a.users.full.email, password);
    asAdmin = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  });
  test.afterAll(({ seeded: { a } }) => {
    dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
    for (const { field, id, value } of originals) {
      dbQuery(`UPDATE \`${field.table}\` SET \`${field.column}\` = ? WHERE \`${field.idColumn}\` = ?`, [value, id]);
    }
  });

  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.addInitScript(() => {
      const w = window as unknown as { __xssRan: number[]; __xss: (n: number) => void };
      w.__xssRan = [];
      w.__xss = (n) => w.__xssRan.push(n);
    });
  });

  for (const c of businessPages) {
    test(`${c.url(placeholders)} doesn't run it`, async ({ page, tenants: { a } }) => {
      await page.context().addCookies(asA.cookies);
      expect(await prepared(c, a, () => scriptsRunOpening(page, c.url(a)))).toEqual([]);
    });
  }
  // A vendor's page has no scripts of its own either, so nothing at all may run on it
  test("/public/purchaseOrder.php, which a vendor opens from an email, doesn't run it", async ({ page, tenants: { a } }) => {
    const token = crypto.randomBytes(32).toString("hex");
    const documents = dbQuery<{ v: string | null }>("SELECT instances_config_documents v FROM instances WHERE instances_id = ?", [a.instanceId])[0].v;
    const labels = Object.fromEntries(["vendor", "venue", "terms", "quantity", "rate", "total"].map((label) => [label, payload(0)]));
    dbQuery("UPDATE instances SET instances_config_documents = ? WHERE instances_id = ?", [JSON.stringify({ poConfirmLink: true, poTerms: `# ${payload(0)}\n- **${payload(0)}**\n{vendor} {business}`, labels }), a.instanceId]);
    dbQuery("UPDATE purchaseOrders SET purchaseOrders_status = 'issued' WHERE purchaseOrders_id = ?", [a.purchaseOrderId]);
    dbQuery(`INSERT INTO purchaseOrderEmails (purchaseOrders_id, documents_id, purchaseOrderEmails_to, purchaseOrderEmails_subject, purchaseOrderEmails_created, purchaseOrderEmails_sent, purchaseOrderEmails_tokenHash,
      purchaseOrderEmails_tokenExpires, purchaseOrderEmails_response, purchaseOrderEmails_responseName, purchaseOrderEmails_responseNote, purchaseOrderEmails_responded) VALUES (?, ?, ?, 'e2e', NOW(), NOW(), ?, '2099-01-01', 'declined', ?, ?, NOW())`,
    [a.purchaseOrderId, a.purchaseOrderDocumentId, payload(0), crypto.createHash("sha256").update(token).digest("hex"), payload(0), payload(0)]);
    try {
      expect(await scriptsRunOpening(page, `/public/purchaseOrder.php?t=${token}`)).toEqual([]);
      await expect(page.locator("#answered")).toContainText(payload(0));
      expect(await page.locator("script, img[src=x]").count()).toBe(0);
      // Nor on the business's page for it, which shows who it was sent to and what they answered
      await page.context().addCookies(asA.cookies);
      expect(await scriptsRunOpening(page, `/purchaseOrder.php?id=${a.purchaseOrderId}`)).toEqual([]);
      await expect(page.locator("#poVendorResponse")).toContainText(payload(0));
      expect(await scriptsRunOpening(page, "/purchaseOrders.php")).toEqual([]);
    } finally {
      dbQuery("DELETE FROM purchaseOrderEmails WHERE purchaseOrders_id = ?", [a.purchaseOrderId]);
      dbQuery("UPDATE purchaseOrders SET purchaseOrders_status = 'draft' WHERE purchaseOrders_id = ?", [a.purchaseOrderId]);
      dbQuery("UPDATE instances SET instances_config_documents = ? WHERE instances_id = ?", [documents, a.instanceId]);
    }
  });
  for (const url of serverPages) {
    test(`${url} doesn't run it`, async ({ page }) => {
      await page.context().addCookies(asAdmin.cookies);
      expect(await scriptsRunOpening(page, url)).toEqual([]);
    });
  }
});

/**
 * The server audit log prints auditLog_actionData straight into the page. Callers store plain text
 * (a renamed file, a note with line breaks) and JSON objects (a module edit). Both have to stay
 * readable, and neither may run as markup in a server administrator's browser.
 */
test.describe("server audit log action data", () => {
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.addInitScript(() => {
      const w = window as unknown as { __xssRan: number[]; __xss: (n: number) => void };
      w.__xssRan = [];
      w.__xss = (n) => w.__xssRan.push(n);
    });
  });

  test("is shown as text, including JSON and line breaks", async ({ page }) => {
    const marker = `e2eauditxss${Date.now()}`;
    const hostile = `<img src=x onerror=__xss(1)></pre><script>__xss(1)</script>`;
    const plain = `Set the name to file's ${hostile}\nkept on its own line ${marker}`;
    const recorded = {
      modules_name: hostile,
      note: `first line\nsecond line & "quotes" ${marker}`,
      path: "notes/file",
    };
    const insert = "INSERT INTO auditLog (auditLog_actionType, auditLog_actionTable, auditLog_actionData, auditLog_timestamp, auditLog_deleted) VALUES (?, ?, ?, NOW(), 0)";
    dbQuery(insert, ["RENAME-FILE", "s3files", plain]);
    dbQuery(insert, ["EDIT", "modules", JSON.stringify(recorded)]);

    try {
      await login(page, TEST_USER.email, TEST_USER.password);
      await page.goto(`/server/auditLog.php?q=${marker}`, { waitUntil: "load" });

      const ran: number[] = await page.evaluate(() => (window as unknown as { __xssRan: number[] }).__xssRan);
      expect(ran).toEqual([]);
      await expect(page.locator("img[src='x']")).toHaveCount(0);
      await expect(page.locator("script", { hasText: "__xss" })).toHaveCount(0);
      await expect(page.locator("td pre")).toHaveCount(2);

      const html = await page.locator("table").innerHTML();
      expect(html).toContain("&lt;img src=x onerror=__xss(1)&gt;");
      expect(html).not.toContain("<img");
      expect(html).not.toContain("<script>");

      const blocks = (await page.locator("td pre").allTextContents()).map((text) => text.trim());
      expect(blocks).toContain(plain);
      const jsonBlock = blocks.find((text) => text.startsWith("{"));
      expect(jsonBlock, "JSON action data is still readable").toBeDefined();
      expect(JSON.parse(jsonBlock!)).toEqual(recorded);
    } finally {
      dbQuery("DELETE FROM auditLog WHERE auditLog_actionData LIKE ?", [`%${marker}%`]);
    }
  });
});

/**
 * Training steps hold HTML and are printed unescaped, so every way of writing one has to purify it. Editing a
 * step does; creating a module (whose introduction step quotes its learning objectives, and is shown to every
 * learner) and adding a step have to as well.
 */
test.describe("training steps created through the API", () => {
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.addInitScript(() => {
      const w = window as unknown as { __xssRan: number[]; __xss: (n: number) => void };
      w.__xssRan = [];
      w.__xss = (n) => w.__xssRan.push(n);
    });
  });

  test("don't run script in the learner or editor view", async ({ page, asA, tenants: { a, password } }) => {
    const name = `e2e training xss ${Date.now()}`;
    const created = await asA.api("/api/modules/new.php", {
      formData: formData({ modules_name: name, modules_learningObjectives: "Read the safety notes\n<img src=x onerror=__xss(1)><script>__xss(1)</script>", modules_show: 1, modules_type: 1 }),
    });
    expect(succeeded(created), created.body.slice(0, 500)).toBe(true);
    const [module] = dbQuery<{ id: number }>("SELECT modules_id id FROM modules WHERE modules_name = ? AND instances_id = ?", [name, a.instanceId]);

    try {
      const step = await asA.api("/api/modules/steps/new.php", {
        formData: formData({ modules_id: module.id, modulesSteps_name: "Custom HTML by e2e", modulesSteps_type: 2, modulesSteps_order: 1, modulesSteps_content: "<p>Kept</p><img src=x onerror=__xss(2)><script>__xss(2)</script>" }),
      });
      expect(succeeded(step), step.body.slice(0, 500)).toBe(true);

      await login(page, a.users.full.email, password);
      for (const url of [`/training/module.php?id=${module.id}`, `/training/module.php?id=${module.id}&steps`]) {
        await page.goto(url, { waitUntil: "load" });
        await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
        const ran: number[] = await page.evaluate(() => (window as unknown as { __xssRan: number[] }).__xssRan);
        expect(ran, url).toEqual([]);
      }

      const steps = dbQuery<{ content: string }>("SELECT modulesSteps_content content FROM modulesSteps WHERE modules_id = ? ORDER BY modulesSteps_order", [module.id]);
      expect(steps).toHaveLength(2);
      for (const { content } of steps) {
        expect(content).not.toContain("<script");
        expect(content).not.toContain("<img src=x onerror");
      }
      expect(steps[0].content, "the learning objectives are still shown, as text").toContain("Read the safety notes<br />&lt;img src=x");
      expect(steps[1].content, "safe markup is kept").toContain("<p>Kept</p>");
    } finally {
      dbQuery("DELETE FROM modulesSteps WHERE modules_id = ?", [module.id]);
      dbQuery("DELETE FROM modules WHERE modules_id = ?", [module.id]);
    }
  });
});
