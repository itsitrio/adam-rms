import type { Page } from "@playwright/test";
import { withBeta } from "./betaFeatures";
import type { Tenant } from "./tenants";

/**
 * Every page, with the records setup/tenants.php seeds for the IDs it needs: business pages (opened as business A's
 * full user) and server administration pages (opened as the super admin). Used by authenticated/theme-audit.spec.ts,
 * pages-render.spec.ts, sql-injection.spec.ts and xss.spec.ts. Add new pages here.
 */

/**
 * `fixme`: a note on a known bug that breaks the page, which marks its test test.fixme until it's fixed.
 * `before` and `after`: for a page behind a setting, what turns it on and puts it back (see prepared())
 */
export type PageCase = { url: (t: Tenant) => string; fixme?: string; before?: (t: Tenant) => void; after?: () => void };

/** Runs `open` with whatever the page needs set up, and puts it back afterwards */
export async function prepared<T>(c: PageCase, t: Tenant, open: () => Promise<T>): Promise<T> {
  c.before?.(t);
  try {
    return await open();
  } finally {
    c.after?.();
  }
}

export const businessPages: PageCase[] = [
  { url: () => "/" },
  { url: (t) => `/asset.php?id=${t.assetTypeId}` },
  { url: (t) => `/asset.php?id=${t.assetTypeId}&asset=${t.assetId}` },
  { url: () => "/assets.php" },
  { url: (t) => `/assets.php?project=${t.projectId}` },
  { url: () => "/assets.php?view=table" },
  { url: (t) => `/assets.php?project=${t.projectId}&view=table` },
  { url: () => "/clients.php" },
  { url: (t) => `/client.php?id=${t.clientId}` },
  { url: () => "/vendors.php" },
  { url: (t) => `/vendor.php?id=${t.vendorId}` },
  { url: () => "/purchaseOrders.php" },
  { url: () => "/documents.php?sort=number" }, // the seeded ones have the highest numbers
  { url: () => "/purchaseOrder.php" },
  { url: (t) => `/purchaseOrder.php?id=${t.purchaseOrderId}` },
  { url: (t) => `/purchaseOrder.php?id=${t.subrentalOrderId}` },
  { url: (t) => `/purchaseOrder.php?template=${t.purchaseOrderTemplateId}` },
  { url: (t) => `/purchaseOrderPdf.php?id=${t.purchaseOrderId}&preview=1` },
  { url: () => "/vendorBills.php" },
  { url: () => "/vendorBills.php?view=unbilled" },
  { url: () => "/vendorBills.php?view=payments" },
  { url: () => "/vendorBill.php" },
  { url: (t) => `/vendorBill.php?purchaseOrder=${t.subrentalOrderId}` },
  { url: (t) => `/vendorBill.php?id=${t.vendorBillId}` },
  { url: (t) => `/vendorBill.php?id=${t.approvedBillId}` },
  { url: () => "/payables.php" },
  { url: () => "/ledger.php" },
  { url: () => "/receivables.php" },
  { url: () => "/reports/" },
  { url: () => "/reports/expenses.php" },
  { url: () => "/reports/liabilities.php" },
  { url: (t) => `/reports/liability.php?id=${t.liabilityId}` },
  { url: () => "/reports/report.php?report=liabilities" },
  { url: () => "/reports/report.php?report=close-pack" },
  { url: () => "/reports/report.php?report=profit-and-loss" },
  { url: () => "/reports/report.php?report=project-profitability" },
  { url: () => "/reports/report.php?report=budget-vs-actual&status=all" },
  { url: () => "/reports/report.php?report=vendor-spend&year=2024" },
  { url: () => "/reports/report.php?report=1099-candidates&year=2024" },
  { url: () => "/reports/accounting.php" },
  { url: () => "/reports/report.php?report=revenue-trend" },
  { url: () => "/reports/report.php?report=expenses" },
  { url: () => "/reports/report.php?report=discounts" },
  { url: () => "/reports/report.php?report=cash-receipts" },
  { url: () => "/reports/report.php?report=aged-debtors" },
  { url: () => "/reports/report.php?report=billed-vs-collected" },
  { url: () => "/reports/report.php?report=write-offs" },
  { url: () => "/reports/report.php?report=client-statement" },
  { url: () => "/reports/report.php?report=client-league" },
  { url: () => "/reports/report.php?report=pipeline" },
  { url: () => "/reports/report.php?report=win-loss" },
  { url: () => "/reports/report.php?report=asset-roi" },
  { url: () => "/reports/report.php?report=utilisation" },
  { url: () => "/reports/report.php?report=dead-stock" },
  { url: () => "/reports/report.php?report=asset-register" },
  { url: () => "/reports/report.php?report=maintenance" },
  { url: () => "/reports/report.php?report=crew" },
  { url: (t) => `/reports/report.php?report=client-statement&client=${t.clientId}` },
  { url: () => "/reports/report.php?report=asset-register&detail=1" },
  { url: () => "/reports/report.php?report=profit-and-loss&format=print" },
  { url: () => "/reports/report.php?report=close-pack&format=print" },
  { url: () => "/manufacturers.php" },
  { url: () => "/newAsset.php" },
  { url: () => "/search.php?term=E2E_TENANT" },
  { url: () => "/search.php?term=9000000" }, // the seeded purchase order's number
  { url: (t) => `/user.php?id=${t.users.limited.id}` },
  { url: () => "/user.php" },
  { url: () => "/cms/customDashboards.php" },
  { url: (t) => `/cms/?p=${t.cmsPageId}` },
  { url: (t) => `/cms/edit.php?p=${t.cmsPageId}` },
  { url: () => "/cms/list.php" },
  { url: (t) => `/cms/log.php?p=${t.cmsPageId}` },
  { url: (t) => `/cms/stats.php?p=${t.cmsPageId}` },
  { url: () => "/instances/calendar.php" },
  { url: () => "/instances/calendarSettings.php" },
  { url: () => "/instances/configuration/asset-status.php" },
  { url: () => "/instances/configuration/barcodes.php" },
  { url: () => "/instances/configuration/finance.php" },
  { url: () => "/instances/configuration/invoices.php" },
  { url: () => "/instances/configuration/logo.php" },
  { url: () => "/instances/configuration/rate-card.php" },
  { url: () => "/instances/customCategories.php" },
  { url: () => "/instances/groups.php" },
  { url: () => "/instances/importAssets.php" },
  { url: () => "/instances/join.php" },
  { url: () => "/instances/navigation.php" },
  { url: () => "/instances/new.php" },
  { url: () => "/instances/permissions.php" },
  { url: () => "/instances/projectStatuses.php" },
  { url: (t) => `/instances/projectStatusEdit.php?id=${t.projectStatusIds.first}` },
  { url: () => "/instances/projectTypes.php" },
  { url: (t) => `/instances/projectTypeEdit.php?id=${t.projectTypeId}` },
  { url: () => "/instances/reprocessImages.php" },
  { url: () => "/instances/public.php" },
  { url: () => "/instances/security.php" },
  { url: () => "/instances/settings.php" },
  { url: () => "/instances/signupCodes.php" },
  { url: () => "/instances/stats.php" },
  { url: () => "/instances/trustedDomains.php" },
  { url: () => "/instances/users.php" },
  { url: () => "/location/" },
  { url: (t) => `/location/?id=${t.locationId}&files` },
  { url: (t) => `/location/barcode.php?location=${t.locationId}` },
  { url: () => "/maintenance/" },
  { url: () => "/maintenance/job.php" },
  { url: (t) => `/maintenance/job.php?id=${t.maintenanceJobId}` },
  { url: () => "/maintenance/barcode.php" },
  { url: () => "/maintenance/barcodeGenerator.php?all" },
  { url: (t) => `/maintenance/barcodePrint.php?ids=${t.assetId}` },
  { url: () => "/project/new.php" },
  { url: () => "/project/list.php?view=table" },
  { url: () => "/project/list.php?view=board" },
  { url: () => "/project/list.php?view=list" }, // Last, as the view opened is remembered
  { url: (t) => `/project/?id=${t.projectId}` },
  { url: (t) => `/project/?id=${t.projectId}&list` },
  { url: (t) => `/project/?id=${t.subProjectId}` },
  { url: (t) => `/project/builder.php?id=${t.projectId}`, ...withBeta("quote-builder") },
  { url: (t) => `/project/builder.php?id=${t.projectId}&lens=crew#crew`, ...withBeta("quote-builder") }, // "lens" only makes it another address, so that it loads again
  { url: (t) => `/project/builder.php?id=${t.projectId}&lens=gear#gear`, ...withBeta("quote-builder") },
  { url: (t) => `/project/builderPrint.php?id=${t.projectId}&type=quote`, ...withBeta("quote-builder") },
  { url: (t) => `/project/builderPrint.php?id=${t.projectId}&type=callSheet`, ...withBeta("quote-builder") },
  { url: (t) => `/project/builderPdf.php?id=${t.projectId}&type=quote`, ...withBeta("quote-builder") },
  { url: (t) => `/project/noteExport.php?id=${t.projectId}` },
  { url: (t) => `/project/projectInvoice.php?id=${t.projectId}` },
  { url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=quote` },
  { url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=deliveryNote` },
  { url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=changeOrder` },
  { url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=callSheet&vacancies=on&phones=on` },
  { url: () => "/project/crew/vacancies.php" },
  { url: (t) => `/project/crew/vacantCrew.php?id=${t.projectId}` },
  { url: (t) => `/project/crew/vacancy.php?id=${t.vacantRoleId}` },
  { url: (t) => `/project/crew/applications.php?id=${t.vacantRoleId}` },
  { url: () => "/training/" },
  { url: (t) => `/training/module.php?id=${t.moduleId}` },
  { url: (t) => `/training/module.php?id=${t.moduleId}&steps` },
  { url: (t) => `/training/module.php?id=${t.moduleId}&users` },
  { url: () => "/help/" },
  { url: () => "/help/?page=user-guide/assets/maintenance" },
  { url: () => "/help/?page=user-guide/assets/asset-import" },
];

// server/index.php and server/analytics/ only redirect to one of these: authenticated/server-admin.spec.ts checks them
export const serverPages: string[] = [
  "/server/analytics/pageViews.php",
  "/server/analytics/tables.php",
  "/server/auditLog.php",
  "/server/branding.php",
  "/server/brandingPreview.php",
  "/server/config.php",
  "/server/betaFeatures.php",
  "/server/fileStorage.php",
  "/server/files.php",
  "/server/importDocuments.php?id=1",
  "/server/instances.php",
  "/server/permissions.php",
  "/server/users.php",
  "/help/?page=hosting/intro",
];

/** A Tenant whose IDs are their own names, to title each test with its URL: /project/?id={projectId} */
export const placeholders = new Proxy({} as Tenant, {
  get: (_, key): unknown => (key === "users" ? { limited: { id: "{users.limited.id}" } } : `{${String(key)}}`),
});

/** Opens `url` and returns everything that shows the page is broken */
export async function problemsOpening(page: Page, url: string) {
  const problems: string[] = [];
  const onError = (error: Error) => problems.push(`JavaScript error: ${error.message}`);
  page.on("pageerror", onError);
  const response = await page.goto(url, { waitUntil: "load" });
  // Let scripts that run on document ready or after a first AJAX call finish
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
  page.off("pageerror", onError);

  const status = response?.status() ?? 0;
  if (status >= 500) problems.push(`HTTP ${status}`);
  const html = await page.content();
  for (const text of ["Fatal error", "Uncaught ", "Parse error", "Oops! Page not found."]) {
    if (html.includes(text)) problems.push(`page contains "${text}"`);
  }
  return problems;
}

/**
 * Opens every modal on the page and returns what's wrong with any of them: one written inside an element that scrolls
 * (such as a table's .table-responsive), where iOS Safari can draw a modal beneath its backdrop and leave it unusable
 * on an iPhone, or one whose content isn't the topmost thing where it's drawn once open. Write a modal after the table or list
 * it belongs to instead. Modals open without their animation, to keep this quick.
 */
export async function modalProblems(page: Page) {
  return page.evaluate(() => {
    const $ = (window as any).jQuery;
    const problems: string[] = [];
    const modals = Array.from(document.querySelectorAll<HTMLElement>(".modal")).filter((m) => !m.parentElement?.closest(".modal"));
    for (const [i, modal] of modals.entries()) {
      const name = modal.id ? `#${modal.id}` : `modal ${i + 1}`;
      for (let e = modal.parentElement; e && e !== document.body; e = e.parentElement) {
        if (getComputedStyle(e).overflow !== "visible") {
          problems.push(`${name} is inside ${e.tagName.toLowerCase()}.${e.className.trim().split(/\s+/).join(".")}, which scrolls`);
          break;
        }
      }
      // One in a part of the page that's hidden, such as a tab that isn't open, is opened from that part once it's shown
      if (!modal.parentElement?.getClientRects().length) continue;
      const fade = modal.classList.contains("fade");
      modal.classList.remove("fade");
      $(modal).modal("show");
      const content = modal.querySelector(".modal-content")?.getBoundingClientRect();
      if (content) {
        const hit = document.elementFromPoint(content.left + Math.min(content.width / 2, 100), content.top + Math.min(content.height / 2, 30));
        if (!hit || !modal.contains(hit)) problems.push(`${name} is covered by ${hit ? hit.tagName.toLowerCase() + "." + hit.className : "nothing"}`);
      }
      $(modal).modal("hide");
      if (fade) modal.classList.add("fade");
    }
    return problems;
  });
}

/** A phone's screen, for the check that no page scrolls sideways on one */
export const PHONE = { width: 390, height: 844 };

/**
 * Pages that are wider than a phone's screen today, so they scroll sideways (by their URL as its test is titled). The
 * check in authenticated/pages-render.spec.ts fails on a page that does and isn't listed here, and on a listed page
 * that no longer does: take it off the list once it's fixed.
 */
export const knownOverflow: string[] = [
  // Pages made to be printed, with no layout for a screen: a few pixels over
  "/location/barcode.php?location={locationId}",
  "/project/noteExport.php?id={projectId}",
];

/** Opens each of `urls` at a phone's width with a touch screen, in one page, and returns the ones that scroll sideways */
export async function overflowingPages(page: Page, urls: { title: string; url: string }[]) {
  const overflowing: string[] = [];
  for (const { title, url } of urls) {
    await page.goto(url, { waitUntil: "load" });
    // Lists and tables that load by AJAX can widen the page once they arrive. Waiting for jQuery's requests to finish
    // is much quicker than waiting for the network to go quiet, which costs at least half a second a page
    await page.waitForFunction(() => !(window as any).jQuery || (window as any).jQuery.active === 0, null, { timeout: 5_000 }).catch(() => {});
    const widest = await page.evaluate(() => {
      const width = window.innerWidth;
      if (document.documentElement.scrollWidth <= width + 1) return null;
      // Name the element that reaches furthest right, to say where to look
      let found = "";
      let right = width + 1;
      for (const e of Array.from(document.body.querySelectorAll<HTMLElement>("*"))) {
        const r = e.getBoundingClientRect().right;
        if (r > right) {
          right = r;
          found = `${e.tagName.toLowerCase()}${e.id ? "#" + e.id : ""}${typeof e.className === "string" && e.className.trim() ? "." + e.className.trim().split(/\s+/).join(".") : ""}`;
        }
      }
      return `${document.documentElement.scrollWidth}px wide (${found} reaches ${Math.round(right)}px)`;
    });
    if (widest) {
      overflowing.push(title);
      console.log(`${title} scrolls sideways at ${PHONE.width}px: ${widest}`);
    }
  }
  return overflowing;
}
