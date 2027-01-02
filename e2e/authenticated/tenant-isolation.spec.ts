import { test, expect, formData, mentions, newSession, seedTenants, snapshot, dbQuery, succeeded, Session, type Params, type Tenant } from "../tenants";
import { createHash } from "crypto";
import { BASE_URL, TEST_USER } from "../env";
import { withBeta } from "../betaFeatures";
import { startFakeS3, uploadFile, type FakeS3 } from "../s3";

/**
 * Tenant isolation: a user of business A must not be able to read or change business B's records by
 * passing B's IDs. Every case is sent twice as A's full-access user:
 *   - with B's IDs, asserting nothing of B's comes back / B's rows are unchanged, and
 *   - with A's own IDs (the control), asserting it does work — so a malformed request can't pass by doing nothing.
 * Controls change A's records, so the tenants are re-seeded after each one (setup/tenants.php resets them).
 *
 * A new case that finds a leak can be marked test.fixme (set `fixme` to a note saying how it leaks)
 * until the endpoint is fixed.
 */

type ReadCase = {
  endpoint: string;
  /** Tells apart cases for the same endpoint */
  label?: string;
  params: (t: Tenant) => Params;
  /** Text the control response must contain. Defaults to the business's marker. */
  shows?: (t: Tenant) => string;
  /** Text that means the target's data leaked. Defaults to the business's marker. */
  hides?: (t: Tenant) => string;
  /** Endpoints that read $_GET rather than $_POST */
  method?: "GET";
  fixme?: string;
  /** Turns on a setting the endpoint is behind for the caller's business, and `after` puts it back */
  before?: (a: Tenant) => void;
  after?: () => void;
};

type WriteCase = {
  endpoint: string;
  /** Tells apart cases for the same endpoint */
  label?: string;
  /** `target` owns the record being changed; `self` is the caller's own business (always A) */
  params: (target: Tenant, self: Tenant) => Params;
  /** false when the request is a no-op on A's seeded state (e.g. un-archiving something not archived) */
  control?: false;
  fixme?: string;
  /** SQL that undoes the request if it moved A's record into B, so later tests still find it */
  restore?: (a: Tenant) => [string, unknown[]];
  /** Turns on a setting the endpoint is behind for a business, and `after` puts it back */
  before?: (t: Tenant) => void;
  after?: () => void;
};

type LinkCase = {
  endpoint: string;
  /** Tells apart cases for the same endpoint */
  label?: string;
  /** Point one of `self`'s records at `target`'s record */
  params: (target: Tenant, self: Tenant) => Params;
  /** SQL counting rows in which A's data refers to B's record */
  linked: (b: Tenant, a: Tenant) => [string, unknown[]];
  fixme?: string;
};

type PageCase = { file: string; label?: string; url: (t: Tenant) => string; shows: (t: Tenant) => string; hides?: (t: Tenant) => string; fixme?: string; before?: (t: Tenant) => void; after?: () => void };

const readCases: ReadCase[] = [
  { endpoint: "/api/projects/list.php", params: () => ({}) },
  { endpoint: "/api/projects/builder/quoteLens.php", params: (t) => ({ projects_id: t.projectId }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/builder/equipment.php", params: (t) => ({ projects_id: t.projectId, search: `${t.marker} asset type` }), shows: (t) => `${t.marker} asset type`, ...withBeta("quote-builder") },
  { endpoint: "/api/projects/data.php", params: (t) => ({ id: t.projectId }), shows: (t) => `${t.marker} project description` },
  { endpoint: "/api/projects/documents/compare.php", params: (t) => ({ projects_id: t.projectId, from: t.quoteDocumentId, to: "current" }), shows: (t) => `${t.marker} asset type` },
  { endpoint: "/api/projects/documents/imported.php", params: (t) => ({ documents_id: t.importedQuoteId }), shows: (t) => `${t.marker} project` },
  { endpoint: "/api/projects/documents/invoiceChoices.php", params: (t) => ({ projects_id: t.projectId }), shows: () => `"lines":[`, hides: () => `"lines":[` },
  { endpoint: "/api/projects/assets/statusList.php", params: (t) => ({ projects_id: t.projectId }), shows: (t) => `${t.marker} assignment comment` },
  { endpoint: "/api/projects/crew/crewRoles/list.php", params: (t) => ({ projects_id: t.projectId }), shows: (t) => `${t.marker} vacancy` },
  { endpoint: "/api/projects/crew/crewRoles/applicationList.php", params: (t) => ({ projectsVacantRoles_id: t.vacantRoleId }), shows: (t) => `${t.marker} application` },
  { endpoint: "/api/projects/crew/searchUser.php", params: (t) => ({ projects_id: t.projectId, term: "E2E_TENANT" }) },
  { endpoint: "/api/projects/crew/weekHours.php", params: (t) => ({ projects_id: t.projectId, crewAssignments_id: t.crewAssignmentId, crewAssignments_start: "2036-11-03 08:00" }), shows: () => `"hours":`, hides: () => `"hours":` },
  { endpoint: "/api/assets/list.php", params: (t) => ({ assetTypes_id: t.assetTypeId }), shows: (t) => `${t.marker} asset type` },
  { endpoint: "/api/assets/searchType.php", params: () => ({ term: "E2E_TENANT" }), shows: (t) => `${t.marker} asset type` },
  { endpoint: "/api/assets/barcodes/search.php", params: (t) => ({ text: t.barcodeValue, type: "CODE_128" }), shows: (t) => t.assetTag },
  { endpoint: "/api/barcodes/searchAsset.php", params: (t) => ({ term: t.assetTag }), shows: (t) => t.assetTag },
  { endpoint: "/api/maintenance/searchAsset.php", params: (t) => ({ term: t.assetTag }), shows: (t) => t.assetTag },
  { endpoint: "/api/maintenance/searchUser.php", params: () => ({ term: "E2E_TENANT" }) },
  { endpoint: "/api/groups/search.php", params: () => ({ term: "E2E_TENANT" }) },
  { endpoint: "/api/categories/search.php", params: () => ({ term: "E2E_TENANT" }) },
  { endpoint: "/api/manufacturer/search.php", params: () => ({ term: "E2E_TENANT" }) },
  { endpoint: "/api/search/search.php", params: () => ({ term: "E2E_TENANT" }), method: "GET" },
  { endpoint: "/api/assets/searchAssets.php", params: () => ({ term: "E2E_TENANT" }) },
  { endpoint: "/api/assets/export.php", params: () => ({ csv: 1 }) },
  { endpoint: "/api/assets/getAssetTypeData.php", params: (t) => ({ term: t.assetTypeId }), shows: (t) => `"assetTypes_id":${t.assetTypeId}`, hides: (t) => `"assetTypes_id":${t.assetTypeId}` },
  { endpoint: "/api/assets/substitutions.php", params: (t) => ({ assetsAssignments_id: t.assignmentId }), shows: (t) => t.spareAssetTag, hides: (t) => t.spareAssetTag },
  { endpoint: "/api/cms/get.php", params: (t) => ({ p: t.cmsPageId }), shows: (t) => `${t.marker} page content` },
  { endpoint: "/api/cms/list.php", params: () => ({}), shows: (t) => `${t.marker} page` },
  { endpoint: "/api/instances/users.php", params: () => ({}), method: "GET", shows: (t) => t.users.limited.email },
  { endpoint: "/api/instances/list.php", params: () => ({}), shows: (t) => `${t.marker} Ltd` },
  { endpoint: "/api/projects/getComments.php", params: (t) => ({ projects_id: t.projectId }), shows: (t) => `${t.marker} quick comment` },
  { endpoint: "/api/instances/crewRates/list.php", params: () => ({}), shows: (t) => `${t.marker} rate card role` },
  { endpoint: "/api/clients/brands/list.php", params: (t) => ({ clients_id: t.clientId }), shows: (t) => `${t.marker} brand` },
  { endpoint: "/api/purchaseOrders/list.php", params: () => ({}), shows: (t) => `${t.marker} payee` },
  { endpoint: "/api/purchaseOrders/list.php", label: "id", params: (t) => ({ id: t.purchaseOrderId }), shows: (t) => `${t.marker} payee` },
  { endpoint: "/api/vendors/payee.php", params: (t) => ({ vendors_id: t.vendorId }), shows: (t) => `${t.marker} vendor` },
  { endpoint: "/api/vendors/search.php", params: () => ({ term: "E2E_TENANT" }), shows: (t) => `${t.marker} vendor` },
];

const pageCases: PageCase[] = [
  { file: "project/index.php", url: (t) => `/project/?id=${t.projectId}`, shows: (t) => `${t.marker} project description` },
  { file: "project/builder.php", url: (t) => `/project/builder.php?id=${t.projectId}`, shows: (t) => `${t.marker} project`, ...withBeta("quote-builder") },
  { file: "project/builderPrint.php", url: (t) => `/project/builderPrint.php?id=${t.projectId}`, shows: (t) => `${t.marker} project`, ...withBeta("quote-builder") },
  { file: "project/builderPdf.php", url: (t) => `/project/builderPdf.php?id=${t.projectId}&type=quote&preview=1`, shows: (t) => `${t.marker}\\u0020project`, ...withBeta("quote-builder") },
  { file: "project/noteExport.php", url: (t) => `/project/noteExport.php?id=${t.projectId}`, shows: (t) => `${t.marker} note` },
  { file: "project/projectInvoice.php", url: (t) => `/project/projectInvoice.php?id=${t.projectId}`, shows: (t) => `${t.marker}\\u0020project` }, // the PDF data is JS-escaped
  { file: "project/projectInvoice.php", label: "preview", url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=quote&preview=1`, shows: (t) => `${t.marker}\\u0020project` },
  { file: "project/projectInvoice.php", label: "call sheet", url: (t) => `/project/projectInvoice.php?id=${t.projectId}&type=callSheet`, shows: (t) => `${t.marker} call sheet notes` },
  { file: "project/crew/vacantCrew.php", url: (t) => `/project/crew/vacantCrew.php?id=${t.projectId}`, shows: (t) => `${t.marker} vacancy` },
  { file: "project/crew/vacancy.php", url: (t) => `/project/crew/vacancy.php?id=${t.vacantRoleId}`, shows: (t) => `${t.marker} vacancy` },
  { file: "project/crew/applications.php", url: (t) => `/project/crew/applications.php?id=${t.vacantRoleId}`, shows: (t) => `${t.marker} application` },
  { file: "project/list.php", url: () => `/project/list.php`, shows: (t) => `${t.marker} project` },
  // Narrowed to the other business's client, status or manager. The name's link is only in the list, not the sidebar
  ...(["client", "status", "manager"] as const).map((filter) => ({
    file: "project/list.php", label: filter,
    url: (t: Tenant) => `/project/list.php?${filter}=${{ client: t.clientId, status: t.projectStatusIds.first, manager: t.users.full.id }[filter]}&view=list&pageLimit=1000`,
    shows: (t: Tenant) => `/project/?id=${t.projectId}" class="projectName`,
  })),
  { file: "project/list.php", label: "saved view", url: (t) => `/project/list.php?view=list&saved=${t.sharedListViewId}`, shows: (t) => `${t.marker} shared view` },
  { file: "asset.php", url: (t) => `/asset.php?id=${t.assetTypeId}`, shows: (t) => `${t.marker} asset type` },
  { file: "assets.php", url: () => `/assets.php`, shows: (t) => `${t.marker} asset type` },
  { file: "assets.php", label: "location", url: (t) => `/assets.php?location=${t.locationId}`, shows: (t) => `${t.marker} location` },
  { file: "clients.php", url: () => `/clients.php`, shows: (t) => `${t.marker} client` },
  { file: "client.php", url: (t) => `/client.php?id=${t.clientId}`, shows: (t) => `${t.marker} brand` },
  { file: "vendors.php", url: () => `/vendors.php`, shows: (t) => `${t.marker} vendor` },
  { file: "vendor.php", url: (t) => `/vendor.php?id=${t.vendorId}`, shows: (t) => `${t.marker} vendor notes` },
  { file: "purchaseOrders.php", url: () => `/purchaseOrders.php`, shows: (t) => `${t.marker} payee` },
  { file: "purchaseOrder.php", url: (t) => `/purchaseOrder.php?id=${t.purchaseOrderId}`, shows: (t) => `${t.marker} purchase order line` },
  { file: "purchaseOrder.php", label: "receipts", url: (t) => `/purchaseOrder.php?id=${t.subrentalOrderId}`, shows: (t) => `${t.marker} receipt note` },
  { file: "purchaseOrder.php", label: "template", url: (t) => `/purchaseOrder.php?template=${t.purchaseOrderTemplateId}`, shows: (t) => `${t.marker} template line` },
  { file: "purchaseOrderPdf.php", url: (t) => `/purchaseOrderPdf.php?id=${t.purchaseOrderId}&preview=1`, shows: (t) => `${t.marker} purchase order line` },
  { file: "documents.php", label: "number", url: () => `/documents.php?q=9000000`, shows: (t) => `${t.marker} payee` }, // both have one with this number
  { file: "documents.php", label: "quote number", url: () => `/documents.php?q=9000001`, shows: (t) => `${t.marker} project` },
  { file: "documents.php", label: "CSV", url: () => `/documents.php?sort=number&format=csv`, shows: (t) => `${t.marker} payee` },
  { file: "search.php", label: "document number", url: () => `/search.php?term=9000000`, shows: (t) => `${t.marker} payee` },
  { file: "vendorBill.php", url: (t) => `/vendorBill.php?id=${t.vendorBillId}`, shows: (t) => `${t.marker} invoice note` },
  { file: "location/index.php", url: () => `/location/`, shows: (t) => `${t.marker} location` },
  { file: "maintenance/index.php", url: () => `/maintenance/`, shows: (t) => `${t.marker} maintenance job` },
  { file: "maintenance/job.php", url: (t) => `/maintenance/job.php?id=${t.maintenanceJobId}`, shows: (t) => `${t.marker} maintenance job` },
  { file: "reports/liability.php", url: (t) => `/reports/liability.php?id=${t.liabilityId}`, shows: (t) => `${t.marker} loan` },
  { file: "cms/index.php", url: (t) => `/cms/?p=${t.cmsPageId}`, shows: (t) => `${t.marker} page` },
  { file: "training/module.php", url: (t) => `/training/module.php?id=${t.moduleId}`, shows: (t) => `${t.marker} training module` },
  { file: "user.php", url: (t) => `/user.php?id=${t.users.limited.id}`, shows: (t) => t.users.limited.email },
  { file: "manufacturers.php", url: () => `/manufacturers.php`, shows: (t) => `${t.marker} manufacturer` },
  { file: "manufacturers.php", label: "search", url: () => `/manufacturers.php?q=E2E_TENANT`, shows: (t) => `${t.marker} manufacturer` },
  { file: "instances/importAssets.php", url: () => `/instances/importAssets.php`, shows: (t) => `${t.marker} category` },
  { file: "project/crew/vacancies.php", url: () => `/project/crew/vacancies.php`, shows: (t) => `${t.marker} vacancy` },
  { file: "location/barcode.php", url: (t) => `/location/barcode.php?location=${t.locationId}`, shows: (t) => t.locationBarcodeValue, hides: (t) => t.locationBarcodeValue },
  { file: "maintenance/barcodeGenerator.php", url: (t) => `/maintenance/barcodeGenerator.php?type=${t.assetTypeId}&category=${t.categoryId}&manufacturer=${t.manufacturerId}`, shows: (t) => t.assetTag, hides: (t) => t.assetTag },
  { file: "maintenance/barcodeGenerator.php", label: "all", url: () => `/maintenance/barcodeGenerator.php?all`, shows: (t) => t.assetTag, hides: (t) => t.assetTag },
  { file: "maintenance/barcodePrint.php", url: (t) => `/maintenance/barcodePrint.php?ids=${t.assetId}&groups=${t.assetGroupId}`, shows: (t) => t.assetTag, hides: (t) => t.assetTag },
  { file: "cms/list.php", url: () => `/cms/list.php`, shows: (t) => `${t.marker} page` },
  { file: "cms/customDashboards.php", url: () => `/cms/customDashboards.php`, shows: (t) => `${t.marker} page` },
  { file: "cms/edit.php", url: (t) => `/cms/edit.php?p=${t.cmsPageId}`, shows: (t) => `${t.marker} page` },
  { file: "cms/log.php", url: (t) => `/cms/log.php?p=${t.cmsPageId}`, shows: (t) => `${t.marker} user` },
  { file: "cms/stats.php", url: (t) => `/cms/stats.php?p=${t.cmsPageId}`, shows: (t) => `${t.marker} user` },
  { file: "training/index.php", url: () => `/training/`, shows: (t) => `${t.marker} training module` },
  { file: "index.php", url: () => `/`, shows: (t) => `${t.marker} Ltd` },
  // Business settings: the sidebar lists the business's projects, so every page shows its marker
  ...[
    "instances/calendar.php", "instances/calendarSettings.php", "instances/configuration/barcodes.php",
    "instances/configuration/invoices.php", "instances/configuration/logo.php", "instances/join.php", "instances/navigation.php",
    "instances/new.php", "instances/public.php", "instances/stats.php", "instances/trustedDomains.php",
    "instances/configuration/finance.php", "instances/security.php",
  ].map((file) => ({ file, url: () => `/${file}`, shows: (t: Tenant) => `${t.marker} Ltd` })),
  { file: "instances/configuration/asset-status.php", url: () => `/instances/configuration/asset-status.php`, shows: (t) => `${t.marker} picked` },
  { file: "instances/configuration/rate-card.php", url: () => `/instances/configuration/rate-card.php`, shows: (t) => `${t.marker} rate card role` },
  { file: "instances/customCategories.php", url: () => `/instances/customCategories.php`, shows: (t) => `${t.marker} category` },
  { file: "instances/groups.php", url: () => `/instances/groups.php`, shows: (t) => `${t.marker} asset group` },
  { file: "instances/projectStatuses.php", url: () => `/instances/projectStatuses.php`, shows: (t) => `${t.marker} status second` },
  { file: "instances/projectStatusEdit.php", url: (t) => `/instances/projectStatusEdit.php?id=${t.projectStatusIds.second}`, shows: (t) => `${t.marker} status second` },
  { file: "instances/projectTypes.php", url: () => `/instances/projectTypes.php`, shows: (t) => `${t.marker} project type` },
  { file: "instances/projectTypeEdit.php", url: (t) => `/instances/projectTypeEdit.php?id=${t.projectTypeId}`, shows: (t) => `${t.marker} project type` },
  { file: "instances/signupCodes.php", url: () => `/instances/signupCodes.php`, shows: (t) => `${t.marker} signup code` },
  { file: "search.php", url: () => `/search.php?term=E2E_TENANT`, shows: (t) => `${t.marker} project` },
  // The page repeats what was searched for, so this looks for the link to the vendor rather than its name
  { file: "search.php", label: "vendor", url: (t) => `/search.php?term=${encodeURIComponent(`${t.marker} vendor`)}`, shows: (t) => `/vendor.php?id=${t.vendorId}"`, hides: (t) => `/vendor.php?id=${t.vendorId}"` },
  { file: "instances/settings.php", url: () => `/instances/settings.php`, shows: (t) => `${t.marker} warehouse` },
  // The search box finds the business's records, and a search with a quote in it stays a search rather than ending
  // the LIKE '...' and adding an OR that drops the business filter
  ...([
    ["project/list.php", "project"], ["location/index.php", "location"], ["clients.php", "client"], ["vendors.php", "vendor"], ["purchaseOrders.php", "payee"], ["documents.php", "project"],
    ["instances/signupCodes.php", "signup code"], ["instances/projectTypes.php", "project type"],
  ] as const).flatMap(([file, record]) => [
    { file, label: "search", url: () => `/${file.replace(/index\.php$/, "")}?q=E2E_TENANT`, shows: (t: Tenant) => `${t.marker} ${record}` },
    {
      file, label: "search with a quote",
      url: () => `/${file.replace(/index\.php$/, "")}?q=${encodeURIComponent("zzz%') OR 1=1 OR ('")}`,
      shows: (t: Tenant) => `${t.marker} Ltd`,
    },
  ]),
];

const writeCases: WriteCase[] = [
  // Projects
  { endpoint: "/api/projects/changeName.php", params: (t) => ({ projects_id: t.projectId, projects_name: "Renamed by e2e" }) },
  { endpoint: "/api/projects/changePaymentCollection.php", params: (t) => ({ projects_id: t.projectId, projects_collectionStatus: "WRITTEN_OFF", projects_paymentDueDate: "2030-02-01" }) },
  { endpoint: "/api/projects/changeInvoiceDueDate.php", params: (t) => ({ projects_id: t.projectId, action: "lock", projects_invoiceDueDate: "2030-02-01" }) },
  { endpoint: "/api/projects/changePublishedNames.php", params: (t) => ({ projects_id: t.projectId, projects_publishedNames: 1 }) },
  { endpoint: "/api/projects/changeDescription.php", params: (t) => ({ projects_id: t.projectId, projects_description: "Changed by e2e" }) },
  { endpoint: "/api/projects/changeDeliveryNotes.php", params: (t) => ({ projects_id: t.projectId, projects_deliveryNotes: "Changed by e2e" }) },
  { endpoint: "/api/projects/changeCallSheetNotes.php", params: (t) => ({ projects_id: t.projectId, projects_callSheetNotes: "Changed by e2e" }) },
  { endpoint: "/api/projects/documents/setStatus.php", params: (t) => ({ documents_id: t.quoteDocumentId, status: "accepted", date: "2030-01-05", name: "Accepted by e2e" }) },
  { endpoint: "/api/projects/documents/saveImported.php", params: (t) => ({ documents_id: t.importedQuoteId, date: "2020-02-01", total: "5.00" }) },
  { endpoint: "/api/projects/documents/lockImported.php", params: (t) => ({ documents_id: t.importedQuoteId }) },
  { endpoint: "/api/projects/documents/deleteImported.php", params: (t) => ({ documents_id: t.importedQuoteId }) },
  { endpoint: "/api/projects/documents/setInvoiceStatus.php", params: (t) => ({ documents_id: t.invoiceDocumentId, status: "void", reason: "Voided by e2e" }) },
  { endpoint: "/api/projects/changeInvoiceNotes.php", params: (t) => ({ projects_id: t.projectId, projects_invoiceNotes: "Changed by e2e" }) },
  { endpoint: "/api/projects/changeProjectDates.php", params: (t) => ({ projects_id: t.projectId, projects_dates_use_start: "2031-01-01 09:00", projects_dates_use_end: "2031-01-02 09:00" }) },
  { endpoint: "/api/projects/archive.php", params: (t) => ({ projects_id: t.projectId }) },
  { endpoint: "/api/projects/unArchive.php", params: (t) => ({ projects_id: t.projectId }), control: false },
  { endpoint: "/api/projects/delete.php", params: (t) => ({ projects_id: t.projectId }) },
  { endpoint: "/api/projects/listViews/save.php", params: (t) => ({ projectsListViews_id: t.sharedListViewId, name: "Renamed by e2e", params: '{"view":"board"}', shared: 0 }) },
  { endpoint: "/api/projects/listViews/delete.php", params: (t) => ({ projectsListViews_id: t.sharedListViewId }) },
  { endpoint: "/api/projects/changeStatus.php", params: (t) => ({ projects_id: t.projectId, projectsStatuses_id: t.projectStatusIds.second }) },
  { endpoint: "/api/projects/changeSubProject.php", params: (t) => ({ projects_id: t.subProjectId, projects_parent_project_id: -1 }) },
  // Valid references from the caller's own business, applied to the target's project
  { endpoint: "/api/projects/changeProjectManager.php", params: (t, self) => ({ projects_id: t.projectId, users_userid: self.users.full.id }) },
  { endpoint: "/api/projects/changeClient.php", params: (t, self) => ({ projects_id: t.projectId, clients_id: self.clientId }) },
  { endpoint: "/api/projects/changeVenue.php", params: (t, self) => ({ projects_id: t.projectId, locations_id: self.locationId }) },
  { endpoint: "/api/projects/changeProjectType.php", params: (t, self) => ({ projects_id: t.projectId, projectsTypes_id: self.projectTypeId }) },
  { endpoint: "/api/projects/followParentStatus.php", params: (t) => ({ projects_id: t.subProjectId, follow: "true" }) },
  { endpoint: "/api/projects/newNote.php", params: (t) => ({ projects_id: t.projectId, projectsNotes_title: "Note by e2e" }) },
  { endpoint: "/api/projects/editNote.php", params: (t) => ({ projects_id: t.projectId, projectsNotes_id: t.noteId, projectsNotes_text: "Changed by e2e" }) },
  { endpoint: "/api/projects/newPayment.php", params: (t) => ({ formData: formData({ projects_id: t.projectId, payments_amount: "1.00", payments_type: 1, payments_date: "2024-02-01" }) }) },
  { endpoint: "/api/projects/newPayment.php", label: "discount", params: (t) => ({ formData: formData({ projects_id: t.projectId, payments_amount: "1.00", payments_type: 3, payments_date: "2024-02-01", payments_discount: "10" }) }) },
  { endpoint: "/api/projects/deletePayment.php", params: (t) => ({ payments_id: t.paymentId }) },
  { endpoint: "/api/projects/editPayment.php", params: (t) => ({ formData: formData({ payments_id: t.paymentId, payments_amount: "99.00" }) }) },
  { endpoint: "/api/reports/expenses/save.php", params: (t) => ({ expenses_id: t.expenseId, expenses_date: "2024-02-01", expenses_category: "Changed by e2e", expenses_amount: "1.00" }) },
  { endpoint: "/api/reports/expenses/delete.php", params: (t) => ({ expenses_id: t.expenseId }) },
  { endpoint: "/api/reports/liabilities/save.php", params: (t) => ({ liabilities_id: t.liabilityId, liabilities_name: "Changed by e2e", liabilities_type: "LOAN", liabilities_amount: "5.00", liabilities_startDate: "2024-01-01" }) },
  { endpoint: "/api/reports/liabilities/delete.php", params: (t) => ({ liabilities_id: t.liabilityId }) },
  { endpoint: "/api/reports/liabilities/transaction.php", params: (t) => ({ liabilities_id: t.liabilityId, liabilityTransactions_type: "CHARGE", liabilityTransactions_date: "2024-03-01", liabilityTransactions_amount: "1.00" }) },
  { endpoint: "/api/reports/liabilities/deleteTransaction.php", params: (t) => ({ liabilityTransactions_id: t.liabilityTransactionId }) },
  { endpoint: "/api/reports/liabilities/asset.php", params: (t, self) => ({ assets_id: t.assetId, liabilities_id: self.liabilityId }) },
  { endpoint: "/api/maintenance/job/changeCost.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_cost: "1.00" }) },
  { endpoint: "/api/projects/newQuickComment.php", params: (t) => ({ projects_id: t.projectId, text: "Comment by e2e" }) },
  { endpoint: "/api/projects/assets/setComment.php", params: (t) => ({ assetsAssignments: [t.assignmentId], assetsAssignments_comment: "Changed by e2e" }) },
  { endpoint: "/api/projects/assets/setDiscount.php", params: (t) => ({ assetsAssignments: [t.assignmentId], assetsAssignments_discount: 10 }) },
  { endpoint: "/api/projects/assets/setPrice.php", params: (t) => ({ assetsAssignments: [t.assignmentId], assetsAssignments_customPrice: "5.00" }) },
  { endpoint: "/api/projects/assets/setHidden.php", params: (t) => ({ assetsAssignments: [t.assignmentId], assetsAssignments_hidden: 1, assetsAssignments_excludedFromTotals: 1 }) },
  { endpoint: "/api/projects/assets/refreshRates.php", params: (t) => ({ projects_id: t.projectId }) },
  { endpoint: "/api/projects/assets/setPublishedName.php", params: (t) => ({ assetsAssignments: [t.assignmentId], assetsAssignments_publishedName: 1 }) },
  { endpoint: "/api/projects/assets/setStatus.php", params: (t) => ({ assetsAssignments_id: t.assignmentId, assetsAssignments_status: t.assignmentStatusId }) },
  { endpoint: "/api/projects/assets/unassign.php", params: (t) => ({ assetsAssignments: [t.assignmentId] }) },
  { endpoint: "/api/projects/crew/edit.php", params: (t) => ({ crewAssignments_id: t.crewAssignmentId, crewAssignments_comment: "Changed by e2e", crewAssignments_quantity: "8", crewAssignments_price: "35.00" }) },
  { endpoint: "/api/projects/builder/crew/addRole.php", params: (t) => ({ formData: formData({ projects_id: t.projectId, crewAssignments_role: "Role by e2e" }) }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/crew/unassign.php", params: (t) => ({ crewAssignments_id: t.crewAssignmentId }) },
  {
    endpoint: "/api/projects/crew/crewRoles/edit.php",
    // The project must be the caller's own; the vacancy is the target's
    params: (t, self) => ({ formData: formData({ projects_id: self.projectId, projectsVacantRoles_id: t.vacantRoleId, projectsVacantRoles_name: "Renamed by e2e" }) }),
  },
  { endpoint: "/api/projects/crew/crewRoles/accept.php", params: (t) => ({ projectsVacantRolesApplications_id: t.vacancyApplicationId }) },
  { endpoint: "/api/projects/crew/crewRoles/reject.php", params: (t) => ({ projectsVacantRolesApplications_id: t.vacancyApplicationId }) },
  { endpoint: "/api/projects/crew/crewRoles/apply.php", params: (t) => ({ formData: formData({ projectsVacantRoles_id: t.vacantRoleId, projectsVacantRolesApplications_applicantComment: "Applied by e2e" }) }) },
  { endpoint: "/api/projects/crew/sortRank.php", params: (t) => ({ projects_id: t.projectId, order: [t.crewAssignmentId] }) },
  { endpoint: "/api/projects/changeProjectDeliverDates.php", params: (t) => ({ projects_id: t.projectId, projects_dates_deliver_start: "2031-01-01 09:00", projects_dates_deliver_end: "2031-01-05 09:00" }) },
  { endpoint: "/api/projects/changeProjectFinanceDurationMaths.php", params: (t) => ({ projects_id: t.projectId, projects_dates_finances_days: 3, projects_dates_finances_weeks: 1 }) },
  { endpoint: "/api/projects/assets/setStatusByTag.php", params: (t) => ({ projects_id: t.projectId, text: t.assetTag, assetsAssignments_status: t.assignmentStatusId }) },
  { endpoint: "/api/projects/assets/setStatusBarcode.php", params: (t) => ({ projects_id: t.projectId, text: t.barcodeValue, type: "CODE_128", assetsAssignments_status: t.assignmentStatusId }) },
  { endpoint: "/api/projects/assets/assign.php", params: (t, self) => ({ projects_id: t.projectId, assets_id: self.spareAssetId }) },
  { endpoint: "/api/projects/assets/swap.php", params: (t) => ({ assetsAssignments_id: t.assignmentId, assets_id: t.spareAssetId }) },
  { endpoint: "/api/projects/quote/newSection.php", params: (t) => ({ projects_id: t.projectId, projectsQuoteSections_name: "Section by e2e" }) },
  { endpoint: "/api/projects/quote/editSection.php", params: (t) => ({ projectsQuoteSections_id: t.quoteSectionId, projectsQuoteSections_name: "Renamed by e2e" }) },
  { endpoint: "/api/projects/quote/deleteSection.php", params: (t) => ({ projectsQuoteSections_id: t.quoteSectionId }) },
  { endpoint: "/api/projects/quote/newLine.php", params: (t) => ({ projects_id: t.projectId, projectsQuoteLines_text: "Line by e2e", projectsQuoteLines_price: "5.00" }) },
  { endpoint: "/api/projects/quote/editLine.php", params: (t) => ({ projectsQuoteLines_id: t.quoteLineId, projectsQuoteLines_text: "Changed by e2e", projectsQuoteLines_price: "9.00" }) },
  { endpoint: "/api/projects/quote/deleteLine.php", params: (t) => ({ projectsQuoteLines_id: t.quoteLineId }) },
  { endpoint: "/api/projects/quote/allocate.php", params: (t) => ({ assetsAssignments: [t.assignmentId], projectsQuoteSections_id: t.quoteSectionId }) },
  { endpoint: "/api/projects/quote/place.php", params: (t) => ({ projects_id: t.projectId, projectsQuoteSections_id: t.quoteSectionId, items: `asset:${t.assignmentId},crew:${t.crewAssignmentId}`, order: `note:${t.quoteLineId}|asset:${t.assignmentId}` }) },
  ...([
    ["newGroup", (t: Tenant) => ({ projects_id: t.projectId, projectsQuoteGroups_name: "Group by e2e" })],
    ["editGroup", (t: Tenant) => ({ projectsQuoteGroups_id: t.quoteGroupId, projectsQuoteGroups_name: "Renamed by e2e" })],
    ["deleteGroup", (t: Tenant) => ({ projectsQuoteGroups_id: t.quoteGroupId, deleteSections: 1 })],
    ["arrange", (t: Tenant) => ({ projects_id: t.projectId, order: `0:${t.quoteSectionId}|${t.quoteGroupId}:` })],
    ["newSection", (t: Tenant) => ({ projectsQuoteGroups_id: t.quoteGroupId, projectsQuoteSections_name: "Section by e2e" })],
    ["newGroupTemplate", (t: Tenant) => ({ projectsQuoteGroups_id: t.quoteGroupId, projectsQuoteGroupTemplates_name: "Template by e2e" })],
    ["deleteGroupTemplate", (t: Tenant) => ({ projectsQuoteGroupTemplates_id: t.quoteGroupTemplateId })],
  ] as const).map(([name, params]) => ({ endpoint: `/api/projects/builder/${name}.php`, params, ...withBeta("quote-builder") })),
  { endpoint: "/api/projects/builder/addEquipment.php", params: (t) => ({ projects_id: t.projectId, assetTypes_id: t.assetTypeId, assets_ids: String(t.spareAssetId) }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/builder/addEquipment.php", label: "note what is short", params: (t, self) => ({ projects_id: t.projectId, assetTypes_id: self.assetTypeId, quantity: 100000, noteShort: 1 }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/builder/addEquipment.php", label: "chosen asset", params: (t, self) => ({ projects_id: self.projectId, assetTypes_id: t.assetTypeId, assets_ids: String(t.spareAssetId) }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/builder/editDemand.php", params: (t) => ({ projectsQuoteDemand_id: t.quoteDemandId, projectsQuoteDemand_quantity: 0 }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/quote/orderSections.php", params: (t) => ({ projects_id: t.projectId, order: String(t.quoteSectionId) }) },
  // Assets
  { endpoint: "/api/assets/editAsset.php", params: (t) => ({ assets_id: t.assetId, assets_notes: "Changed by e2e", assets_value: "9999.00" }) },
  { endpoint: "/api/assets/archive.php", params: (t) => ({ assets_id: t.assetId, reason: "e2e", date: "2024-02-01" }) },
  { endpoint: "/api/assets/delete.php", params: (t) => ({ assets_id: t.assetId }) },
  { endpoint: "/api/assets/editAssetType.php", params: (t) => ({ formData: formData({ assetTypes_id: t.assetTypeId, assetTypes_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/assets/editAssetTypeDefinableFields.php", params: (t) => ({ formData: formData({ assetTypes_id: t.assetTypeId, asset_definableFields_1: "e2e field" }) }) },
  { endpoint: "/api/assets/barcodes/assign.php", params: (t) => ({ id: t.assetId, text: `E2E${Date.now()}`, type: "CODE_128" }) },
  { endpoint: "/api/assets/barcodes/delete.php", params: (t) => ({ barcodes_id: t.barcodeId }) },
  { endpoint: "/api/groups/edit.php", params: (t) => ({ formData: formData({ assetGroups_id: t.assetGroupId, assetGroups_name: "Renamed by e2e" }) }) },
  // The target's asset, the caller's own group
  { endpoint: "/api/groups/addAsset.php", params: (t, self) => ({ assets_id: t.spareAssetId, assetGroups_id: self.assetGroupId }) },
  { endpoint: "/api/groups/removeAsset.php", params: (t) => ({ assetGroups_id: t.assetGroupId, assets_id: t.assetId }) },
  { endpoint: "/api/categories/edit.php", params: (t) => ({ formData: formData({ assetCategories_id: t.categoryId, assetCategories_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/categories/groups/edit.php", params: (t) => ({ formData: formData({ assetCategoriesGroups_id: t.categoryGroupId, assetCategoriesGroups_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/manufacturer/edit.php", params: (t) => ({ formData: formData({ manufacturers_id: t.manufacturerId, manufacturers_name: "Renamed by e2e" }) }) },
  // A isn't a member of B, so there's nowhere for the control to transfer A's asset to
  { endpoint: "/api/assets/transfer.php", params: (t, self) => ({ assets_id: self.assetId, new_instances_id: t.instanceId, assetTypes_id: t.assetTypeId }), control: false },
  // CMS
  { endpoint: "/api/cms/editPageConfig.php", params: (t) => ({ formData: formData({ cmsPages_id: t.cmsPageId, cmsPages_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/cms/editPageContent.php", params: (t) => ({ cmsPages_id: t.cmsPageId, pageData: { cards: [{ content: "<p>Changed by e2e</p>" }] }, changelog: "e2e" }) },
  { endpoint: "/api/cms/editPageContent-rollback.php", params: (t) => ({ cmsPages_id: t.cmsPageId, change: t.cmsPageDraftId }) },
  { endpoint: "/api/cms/editPageRank.php", params: (t) => ({ order: [t.cmsPageId] }) },
  { endpoint: "/api/cms/setCustomDashboard.php", params: (t) => ({ instancePositions_id: t.positions.limited, cmsPages_id: t.cmsPageId }) },
  // Training
  { endpoint: "/api/modules/edit.php", params: (t) => ({ formData: formData({ modules_id: t.moduleId, modules_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/modules/steps/edit.php", params: (t) => ({ formData: formData({ modulesSteps_id: t.moduleStepId, modulesSteps_name: "Renamed by e2e", modulesSteps_content: "Changed by e2e" }) }) },
  { endpoint: "/api/modules/steps/new.php", params: (t) => ({ formData: formData({ modules_id: t.moduleId, modulesSteps_name: "Step by e2e", modulesSteps_type: 1, modulesSteps_order: 50, modulesSteps_locked: 0 }) }) },
  { endpoint: "/api/modules/steps/sortRank.php", params: (t) => ({ order: [t.moduleStepId] }) },
  { endpoint: "/api/training/certify.php", params: (t) => ({ userid: t.users.limited.id, modules_id: t.moduleId, comment: "Certified by e2e" }) },
  { endpoint: "/api/training/revokeAll.php", params: (t) => ({ userid: t.users.limited.id, modules_id: t.moduleId }) },
  { endpoint: "/api/training/completeStep.php", params: (t) => ({ id: t.moduleStepId }) },
  // Files
  { endpoint: "/api/file/rename.php", params: (t) => ({ s3files_id: t.fileId, s3files_name: "Renamed by e2e" }) },
  { endpoint: "/api/file/delete.php", params: (t) => ({ s3files_id: t.fileId }) },
  { endpoint: "/api/file/share.php", params: (t) => ({ s3files_id: t.fileId }) },
  // The seeded file isn't shared, so there's no share for the control to remove
  { endpoint: "/api/file/removeShare.php", params: (t) => ({ s3files_id: t.fileId }), control: false },
  // Business settings
  { endpoint: "/api/instances/assetAssignmentStatus/edit.php", params: (t) => ({ statusId: t.assignmentStatusId, statusName: "Renamed by e2e" }) },
  { endpoint: "/api/instances/assetAssignmentStatus/delete.php", params: (t) => ({ statusId: t.unusedAssignmentStatusId }) },
  { endpoint: "/api/instances/assetAssignmentStatus/reorder.php", params: (t) => ({ order: ["", t.unusedAssignmentStatusId, t.assignmentStatusId] }) },
  { endpoint: "/api/instances/projectStatus/edit.php", params: (t) => ({ formData: formData({ projectsStatuses_id: t.projectStatusIds.first, projectsStatuses_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/instances/projectStatus/edit.php", label: "delete", params: (t) => ({ formData: formData({ projectsStatuses_id: t.projectStatusIds.spare, projectsStatuses_deleted: 1 }) }) },
  { endpoint: "/api/instances/projectStatus/editPageRank.php", params: (t) => ({ order: ["", "", t.projectStatusIds.first] }) },
  { endpoint: "/api/instances/projectTypes/edit.php", params: (t) => ({ formData: formData({ projectsTypes_id: t.projectTypeId, projectsTypes_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/instances/archiveUser.php", params: (t) => ({ userid: t.users.limited.id }) },
  { endpoint: "/api/instances/removeUser.php", params: (t) => ({ userid: t.users.limited.id }) },
  // A's deleted account is put in the target's role: the position must be the caller's own
  { endpoint: "/api/instances/addUser.php", params: (t, self) => ({ rolegroup: t.positions.limited, rolename: "e2e", users: [self.users.deleted.id] }) },
  // The dashboard default for one of the business's roles
  { endpoint: "/api/instances/dashboardDefault.php", params: (t) => ({ layout: JSON.stringify([{ widget: "myCalendar", width: "full" }]), instancePositions_id: t.positions.limited }) },
  { endpoint: "/api/instances/sidebarDefault.php", params: (t) => ({ layout: JSON.stringify({ sections: [{ name: "Mine", items: [{ link: "assets" }] }] }), instancePositions_id: t.positions.limited }) },
  { endpoint: "/api/instances/betaFeature.php", label: "roles", params: (t) => ({ beta: "quote-builder", mode: "offer", to: "roles", ids: [t.positions.limited] }), ...withBeta("quote-builder") },
  { endpoint: "/api/instances/betaFeature.php", label: "people", params: (t) => ({ beta: "quote-builder", mode: "offer", to: "people", ids: [t.users.limited.id] }), ...withBeta("quote-builder") },
  { endpoint: "/api/instances/crewRates/save.php", params: (t) => ({ crewRates_id: t.crewRateId, crewRates_name: "Renamed by e2e", crewRates_priceHour: "1.00" }) },
  { endpoint: "/api/instances/crewRates/delete.php", params: (t) => ({ crewRates_id: t.crewRateId }) },
  { endpoint: "/api/instances/crewRates/sort.php", params: (t) => ({ order: ["", t.crewRateId] }) },
  // These only ever change the caller's own business, whatever is sent
  { endpoint: "/api/instances/crewRates/overtime.php", params: (t) => ({ overtime: JSON.stringify({ minimumHours: t.marker.endsWith("A_SECRET") ? 4 : 5 }), instances_id: t.instanceId }) },
  { endpoint: "/api/instances/editInstance.php", params: () => ({ formData: formData({ instances_phone: "01234 567890", instances_config_region: "US" }) }) },
  { endpoint: "/api/instances/editInstanceMfaPolicy.php", params: (t) => ({ instances_mfaRequired: 1, instances_mfaRememberDays: 0, instances_id: t.instanceId }) },
  { endpoint: "/api/instances/editCalendarSettings.php", params: () => ({ formData: formData({ defaultView: "timeGridWeek" }) }) },
  { endpoint: "/api/projects/documentDefaults.php", params: (t) => ({ defaultsType: "quote", defaults: { venue: t.marker.endsWith("A_SECRET") ? "true" : "false" } }) },
  { endpoint: "/api/instances/editInstanceDocuments.php", params: (t) => ({ footerText: `Changed by e2e for ${t.marker}` }) },
  { endpoint: "/api/instances/editInstancePublicSite.php", params: () => ({ formData: formData({ enabled: "on" }) }) },
  { endpoint: "/api/permissions/newInstancePosition.php", params: () => ({ name: "Role by e2e" }) },
  // A role is deleted, and its people moved to another, only within the caller's own business
  { endpoint: "/api/permissions/deleteInstancePosition.php", params: (t) => ({ position: t.positions.limited, moveTo: t.positions.full }) },
  // Maintenance jobs read fields from the top level of the request too, as the app sends them
  { endpoint: "/api/maintenance/newJob.php", params: (t, self) => ({ formData: formData({ maintenanceJobs_title: "Job by e2e", maintenanceJobs_assets: String(self.assetId) }), instances_id: t.instanceId }) },
  // Clients
  { endpoint: "/api/clients/edit.php", params: (t) => ({ formData: formData({ clients_id: t.clientId, clients_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/clients/archive.php", params: (t) => ({ clients_id: t.clientId }) },
  { endpoint: "/api/clients/unarchive.php", params: (t) => ({ clients_id: t.clientId }), control: false },
  { endpoint: "/api/clients/brands/new.php", params: (t) => ({ clients_id: t.clientId, clientsBrands_name: "Brand by e2e" }) },
  { endpoint: "/api/clients/brands/edit.php", params: (t) => ({ clients_id: t.clientId, clientsBrands_id: t.clientBrandId, clientsBrands_name: "Renamed by e2e" }) },
  { endpoint: "/api/clients/brands/delete.php", params: (t) => ({ clients_id: t.clientId, clientsBrands_id: t.clientBrandId }) },
  // An empty brand removes the project's brand
  { endpoint: "/api/projects/changeBrand.php", params: (t) => ({ projects_id: t.projectId, clientsBrands_id: "" }) },
  // Purchase orders
  { endpoint: "/api/purchaseOrders/edit.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId, purchaseOrders_terms: "Edited by e2e" }) },
  { endpoint: "/api/purchaseOrders/lines.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId, lines: JSON.stringify([{ description: "Line by e2e" }]) }) },
  { endpoint: "/api/purchaseOrders/status.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId, status: "issued" }) },
  { endpoint: "/api/purchaseOrders/receive.php", params: (t) => ({ purchaseOrders_id: t.subrentalOrderId, date: "2026-01-02", lines: JSON.stringify([{ line: t.subrentalLineId, quantity: "1" }]) }) },
  { endpoint: "/api/purchaseOrders/returnToVendor.php", params: (t) => ({ purchaseOrders_id: t.subrentalOrderId, date: "2026-01-02", lines: JSON.stringify([{ line: t.subrentalLineId, quantity: "1" }]) }) },
  { endpoint: "/api/purchaseOrders/reverseReceipt.php", params: (t) => ({ purchaseOrderReceipts_id: t.purchaseOrderReceiptId, reason: "Reversed by e2e" }) },
  { endpoint: "/api/purchaseOrders/delete.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId }) },
  { endpoint: "/api/purchaseOrders/createFromLines.php", params: (t) => ({ projects_id: t.projectId, sources: JSON.stringify([`crew:${t.crewAssignmentId}`]), payee: "Payee by e2e" }) },
  { endpoint: "/api/purchaseOrders/chooseQuote.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId }), control: false },
  { endpoint: "/api/purchaseOrders/updateFromLines.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId }), control: false },
  { endpoint: "/api/projects/setMuted.php", params: (t) => ({ projects_id: t.projectId, sources: JSON.stringify([`crew:${t.crewAssignmentId}`]), muted: "1" }) },
  { endpoint: "/api/purchaseOrders/addToProject.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId, type: "labor", projectsQuoteSections_id: t.quoteSectionId, lines: JSON.stringify([{ id: t.purchaseOrderLineId, price: "5" }]) }) },
  { endpoint: "/api/purchaseOrders/duplicate.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId }) },
  { endpoint: "/api/purchaseOrders/newTemplate.php", params: (t) => ({ purchaseOrders_id: t.purchaseOrderId, name: "Template by e2e" }) },
  { endpoint: "/api/purchaseOrders/editTemplate.php", params: (t) => ({ purchaseOrderTemplates_id: t.purchaseOrderTemplateId, name: "Renamed by e2e" }) },
  { endpoint: "/api/purchaseOrders/deleteTemplate.php", params: (t) => ({ purchaseOrderTemplates_id: t.purchaseOrderTemplateId }) },
  // Vendor bills
  { endpoint: "/api/vendorBills/save.php", params: (t) => ({ vendorBills_id: t.vendorBillId, number: "Edited by e2e" }) },
  { endpoint: "/api/vendorBills/status.php", params: (t) => ({ vendorBills_id: t.vendorBillId, action: "approve" }) },
  { endpoint: "/api/vendorBills/addFile.php", params: (t) => ({ vendorBills_id: t.vendorBillId }), control: false },
  { endpoint: "/api/vendorBills/deleteFile.php", params: (t) => ({ vendorBills_id: t.vendorBillId, s3files_id: t.fileId }), control: false },
  { endpoint: "/api/vendorBills/pay.php", params: (t) => ({ date: "2026-01-02", amount: "5", bills: JSON.stringify([{ bill: t.approvedBillId, amount: "5" }]) }) },
  { endpoint: "/api/vendorBills/applyCredit.php", params: (t) => ({ vendorPayments_id: t.vendorCreditId, bills: JSON.stringify([{ bill: t.approvedBillId, amount: "5" }]) }) },
  { endpoint: "/api/vendorBills/voidPayment.php", params: (t) => ({ vendorPayments_id: t.vendorCreditId, reason: "By e2e" }) },
  // Vendors
  { endpoint: "/api/vendors/edit.php", params: (t) => ({ vendors_id: t.vendorId, vendors_name: "Renamed by e2e" }) },
  { endpoint: "/api/vendors/archive.php", params: (t) => ({ vendors_id: t.vendorId }) },
  { endpoint: "/api/vendors/unarchive.php", params: (t) => ({ vendors_id: t.vendorId }), control: false },
  // B's vendor and client: the link would be between two of B's own records. unlink.php is in vendors.spec.ts, as the seeded vendor has no link
  { endpoint: "/api/vendors/link.php", params: (t) => ({ vendors_id: t.vendorId, clients_id: t.clientId }) },
  { endpoint: "/api/vendors/copyFromClient.php", params: (t) => ({ clients_id: t.clientId }) },
  { endpoint: "/api/vendors/copyToClient.php", params: (t) => ({ vendors_id: t.vendorId }) },
  { endpoint: "/api/projects/changeShipping.php", params: (t) => ({ projects_id: t.projectId, shipToClients_id: "", carrierClients_id: "", projects_trackingReference: "Changed by e2e" }) },
  // Locations
  { endpoint: "/api/locations/edit.php", params: (t) => ({ formData: formData({ locations_id: t.locationId, locations_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/locations/archive.php", params: (t) => ({ locations_id: t.locationId }) },
  { endpoint: "/api/locations/unarchive.php", params: (t) => ({ locations_id: t.locationId }), control: false },
  // Maintenance
  { endpoint: "/api/maintenance/job/changeName.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_title: "Renamed by e2e" }) },
  { endpoint: "/api/maintenance/job/changePriority.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_priority: 1 }) },
  { endpoint: "/api/maintenance/job/changeDueDate.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_timestamp_due: "2031-01-01" }) },
  { endpoint: "/api/maintenance/job/changeFlag.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_flagAssets: 1 }) },
  { endpoint: "/api/maintenance/job/changeBlock.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_blockAssets: 1 }) },
  { endpoint: "/api/maintenance/job/changeDispatchHold.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_dispatchMode: "BLOCK" }) },
  { endpoint: "/api/assets/holds/save.php", params: (t) => ({ assetHolds_id: t.holdId, assetHolds_dispatchMode: "BLOCK" }) },
  { endpoint: "/api/assets/holds/delete.php", params: (t) => ({ assetHolds_id: t.holdId }) },
  { endpoint: "/api/assets/purchaseBatches/save.php", params: (t) => ({ assetsPurchaseBatches_id: t.purchaseBatchId, assetsPurchaseBatches_quantity: 3 }) },
  { endpoint: "/api/assets/purchaseBatches/delete.php", params: (t) => ({ assetsPurchaseBatches_id: t.purchaseBatchId }) },
  { endpoint: "/api/maintenance/job/changeJobStatus.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobsStatuses_id: 2 }) },
  { endpoint: "/api/maintenance/job/removeAsset.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, assets_id: t.assetId }) },
  { endpoint: "/api/maintenance/job/sendMessage.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobsMessages_text: "Message by e2e" }) },
  { endpoint: "/api/maintenance/job/changeJobAssigned.php", params: (t, self) => ({ maintenanceJobs_id: t.maintenanceJobId, users_userid: self.users.full.id }) },
  { endpoint: "/api/maintenance/job/tagUser.php", params: (t, self) => ({ maintenanceJobs_id: t.maintenanceJobId, users_userid: self.users.limited.id }) },
  // The seeded job has nobody tagged, so there's nothing for the control to untag
  { endpoint: "/api/maintenance/job/unTagUser.php", params: (t, self) => ({ maintenanceJobs_id: t.maintenanceJobId, users_userid: self.users.limited.id }), control: false },
  { endpoint: "/api/maintenance/job/addAsset.php", params: (t, self) => ({ maintenanceJobs_id: t.maintenanceJobId, maintenanceJobs_assets: [self.assetId] }) },
  { endpoint: "/api/maintenance/job/deleteJob.php", params: (t) => ({ maintenanceJobs_id: t.maintenanceJobId }) },
  // The business's addresses besides its main one
  { endpoint: "/api/instances/addresses/edit.php", params: (t) => ({ instancesAddresses_id: t.businessAddressId, instancesAddresses_name: "Renamed by e2e", instancesAddresses_address: "Changed by e2e" }) },
  { endpoint: "/api/instances/addresses/delete.php", params: (t) => ({ instancesAddresses_id: t.businessAddressId }) },
];

// Endpoints that save the submitted form fields as they are: can a user move their own record into another business?
const moveCases: WriteCase[] = (
  [
    ["/api/clients/edit.php", "clients", "clients_id", "clientId"],
    ["/api/locations/edit.php", "locations", "locations_id", "locationId"],
    ["/api/groups/edit.php", "assetGroups", "assetGroups_id", "assetGroupId"],
    ["/api/categories/edit.php", "assetCategories", "assetCategories_id", "categoryId"],
    ["/api/categories/groups/edit.php", "assetCategoriesGroups", "assetCategoriesGroups_id", "categoryGroupId"],
    ["/api/cms/editPageConfig.php", "cmsPages", "cmsPages_id", "cmsPageId"],
    ["/api/modules/edit.php", "modules", "modules_id", "moduleId"],
    ["/api/instances/projectTypes/edit.php", "projectsTypes", "projectsTypes_id", "projectTypeId"],
  ] as const
).map(([endpoint, table, field, key]) => ({
  endpoint,
  params: (t: Tenant, self: Tenant) => ({ formData: formData({ [field]: self[key], instances_id: t.instanceId }) }),
  control: false as const,
  restore: (a: Tenant) => [`UPDATE ${table} SET instances_id = ? WHERE ${field} = ?`, [a.instanceId, a[key]]],
}));
moveCases.push({
  endpoint: "/api/vendors/edit.php",
  params: (t, self) => ({ vendors_id: self.vendorId, vendors_name: "Moved by e2e", instances_id: t.instanceId, clients_id: t.clientId }),
  control: false,
  restore: (a) => ["UPDATE vendors SET instances_id = ?, clients_id = NULL WHERE vendors_id = ?", [a.instanceId, a.vendorId]],
}, {
  endpoint: "/api/purchaseOrders/edit.php",
  params: (t, self) => ({ purchaseOrders_id: self.purchaseOrderId, purchaseOrders_terms: "Moved by e2e", instances_id: t.instanceId, documents_id: t.purchaseOrderDocumentId }),
  control: false,
  restore: (a) => ["UPDATE purchaseOrders SET instances_id = ?, documents_id = ? WHERE purchaseOrders_id = ?", [a.instanceId, a.purchaseOrderDocumentId, a.purchaseOrderId]],
}, {
  endpoint: "/api/instances/projectStatus/edit.php",
  params: (t, self) => ({ formData: formData({ projectsStatuses_id: self.projectStatusIds.first, instances_id: t.instanceId }) }),
  control: false,
  restore: (a) => ["UPDATE projectsStatuses SET instances_id = ? WHERE projectsStatuses_id = ?", [a.instanceId, a.projectStatusIds.first]],
});

const count = ([sql, params]: [string, unknown[]]) => Number(dbQuery<{ n: number }>(sql, params)[0].n);
const linkCases: LinkCase[] = [
  { endpoint: "/api/projects/quote/place.php", label: "heading", params: (t, a) => ({ projects_id: a.projectId, projectsQuoteSections_id: t.quoteSectionId, items: `asset:${a.assignmentId}` }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsQuoteAllocations WHERE assetsAssignments_id = ? AND projectsQuoteSections_id = ?", [a.assignmentId, b.quoteSectionId]] },
  { endpoint: "/api/projects/quote/place.php", label: "line", params: (t, a) => ({ projects_id: a.projectId, projectsQuoteSections_id: a.quoteSectionId, items: `crew:${t.crewAssignmentId}` }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsQuotePlacements WHERE crewAssignments_id = ? AND projectsQuoteSections_id = ?", [b.crewAssignmentId, a.quoteSectionId]] },
  { endpoint: "/api/projects/quote/allocate.php", params: (t, a) => ({ assetsAssignments: [a.assignmentId], projectsQuoteSections_id: t.quoteSectionId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsQuoteAllocations WHERE assetsAssignments_id = ? AND projectsQuoteSections_id = ?", [a.assignmentId, b.quoteSectionId]] },
  { endpoint: "/api/projects/quote/newLine.php", params: (t, a) => ({ projects_id: a.projectId, projectsQuoteLines_text: "Line by e2e", projectsQuoteSections_id: t.quoteSectionId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsQuoteLines WHERE projects_id = ? AND projectsQuoteSections_id = ? AND projectsQuoteLines_deleted = 0", [a.projectId, b.quoteSectionId]] },
  { endpoint: "/api/projects/quote/editLine.php", params: (t, a) => ({ projectsQuoteLines_id: a.quoteLineId, projectsQuoteSections_id: t.quoteSectionId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsQuoteLines WHERE projectsQuoteLines_id = ? AND projectsQuoteSections_id = ?", [a.quoteLineId, b.quoteSectionId]] },
  { endpoint: "/api/projects/changeClient.php", params: (t, a) => ({ projects_id: a.projectId, clients_id: t.clientId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND clients_id = ?", [a.projectId, b.clientId]] },
  { endpoint: "/api/projects/changeShipping.php", params: (t, a) => ({ projects_id: a.projectId, shipToClients_id: t.clientId }), label: "ship-to", linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND shipToClients_id = ?", [a.projectId, b.clientId]] },
  { endpoint: "/api/projects/changeBrand.php", params: (t, a) => ({ projects_id: a.projectId, clientsBrands_id: t.clientBrandId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND clientsBrands_id = ?", [a.projectId, b.clientBrandId]] },
  { endpoint: "/api/clients/brands/new.php", params: (t) => ({ clients_id: t.clientId, clientsBrands_name: "Brand by e2e" }), linked: (b, a) => ["SELECT COUNT(*) n FROM clientsBrands WHERE instances_id = ? AND clients_id = ?", [a.instanceId, b.clientId]] },
  { endpoint: "/api/vendors/linkUser.php", label: "user", params: (t, a) => ({ vendors_id: a.vendorId, users_userid: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM vendors WHERE vendors_id = ? AND users_userid = ?", [a.vendorId, b.users.full.id]] },
  { endpoint: "/api/vendors/linkUser.php", label: "vendor", params: (t, a) => ({ vendors_id: t.vendorId, users_userid: a.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM vendors WHERE vendors_id = ? AND users_userid = ?", [b.vendorId, a.users.full.id]] },
  { endpoint: "/api/vendors/link.php", label: "client", params: (t, a) => ({ vendors_id: a.vendorId, clients_id: t.clientId }), linked: (b, a) => ["SELECT COUNT(*) n FROM vendors WHERE vendors_id = ? AND clients_id = ?", [a.vendorId, b.clientId]] },
  { endpoint: "/api/vendors/link.php", label: "vendor", params: (t, a) => ({ vendors_id: t.vendorId, clients_id: a.clientId }), linked: (b, a) => ["SELECT COUNT(*) n FROM vendors WHERE vendors_id = ? AND clients_id = ?", [b.vendorId, a.clientId]] },
  { endpoint: "/api/purchaseOrders/edit.php", label: "vendor", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, vendors_id: t.vendorId }), linked: (b, a) => ["SELECT COUNT(*) n FROM purchaseOrders WHERE purchaseOrders_id = ? AND vendors_id = ?", [a.purchaseOrderId, b.vendorId]] },
  { endpoint: "/api/purchaseOrders/edit.php", label: "project", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, projects_id: t.projectId }), linked: (b, a) => ["SELECT COUNT(*) n FROM purchaseOrders WHERE purchaseOrders_id = ? AND projects_id = ?", [a.purchaseOrderId, b.projectId]] },
  { endpoint: "/api/purchaseOrders/edit.php", label: "location", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, locations_id: t.locationId }), linked: (b, a) => ["SELECT COUNT(*) n FROM purchaseOrders WHERE purchaseOrders_id = ? AND locations_id = ?", [a.purchaseOrderId, b.locationId]] },
  { endpoint: "/api/purchaseOrders/edit.php", label: "user", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, purchaseOrders_payeeUser: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM purchaseOrders WHERE purchaseOrders_id = ? AND purchaseOrders_payeeUser = ?", [a.purchaseOrderId, b.users.full.id]] },
  { endpoint: "/api/purchaseOrders/edit.php", label: "manager", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, purchaseOrders_accountManager: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM purchaseOrders WHERE purchaseOrders_id = ? AND purchaseOrders_accountManager = ?", [a.purchaseOrderId, b.users.full.id]] },
  { endpoint: "/api/cms/editPageConfig.php", label: "role", params: (t, a) => ({ formData: formData({ cmsPages_id: a.cmsPageId, cmsPages_name: "Renamed by e2e", cmsPages_visibleToGroups: t.positions.full }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM cmsPages WHERE cmsPages_id = ? AND FIND_IN_SET(?, cmsPages_visibleToGroups)", [a.cmsPageId, b.positions.full]] },
  { endpoint: "/api/cms/editPageConfig.php", label: "parent page", params: (t) => ({ formData: formData({ cmsPages_id: "NEW", cmsPages_name: "Page by e2e", cmsPages_subOf: t.cmsPageId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM cmsPages WHERE instances_id = ? AND cmsPages_subOf = ?", [a.instanceId, b.cmsPageId]] },
  { endpoint: "/api/projects/changeVenue.php", params: (t, a) => ({ projects_id: a.projectId, locations_id: t.locationId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND locations_id = ?", [a.projectId, b.locationId]] },
  { endpoint: "/api/projects/changeProjectType.php", params: (t, a) => ({ projects_id: a.projectId, projectsTypes_id: t.projectTypeId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND projectsTypes_id = ?", [a.projectId, b.projectTypeId]] },
  { endpoint: "/api/instances/projectTypes/edit.php", label: "start status", params: (t, a) => ({ formData: formData({ projectsTypes_id: a.projectTypeId, projectsTypes_startStatus: t.projectStatusIds.second }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsTypes WHERE projectsTypes_id = ? AND projectsTypes_startStatus = ?", [a.projectTypeId, b.projectStatusIds.second]] },
  { endpoint: "/api/instances/projectStatus/edit.php", label: "parent", params: (t, a) => ({ formData: formData({ projectsStatuses_id: a.projectStatusIds.first, projectsStatuses_parent: t.projectStatusIds.spare }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM projectsStatuses WHERE projectsStatuses_id = ? AND projectsStatuses_parent = ?", [a.projectStatusIds.first, b.projectStatusIds.spare]] },
  { endpoint: "/api/projects/changeStatus.php", params: (t, a) => ({ projects_id: a.projectId, projectsStatuses_id: t.projectStatusIds.second }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND projectsStatuses_id = ?", [a.projectId, b.projectStatusIds.second]] },
  { endpoint: "/api/projects/changeSubProject.php", params: (t, a) => ({ projects_id: a.subProjectId, projects_parent_project_id: t.projectId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND projects_parent_project_id = ?", [a.subProjectId, b.projectId]] },
  { endpoint: "/api/projects/changeProjectManager.php", params: (t, a) => ({ projects_id: a.projectId, users_userid: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND projects_manager = ?", [a.projectId, b.users.full.id]] },
  { endpoint: "/api/projects/new.php", params: (t, a) => ({ projects_name: "New by e2e", projects_manager: a.users.full.id, projectsType_id: t.projectTypeId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE instances_id = ? AND projectsTypes_id = ?", [a.instanceId, b.projectTypeId]] },
  { endpoint: "/api/projects/crew/assign.php", params: (t, a) => ({ formData: formData({ projects_id: a.projectId, crewAssignments_role: "e2e role" }), users: [t.users.limited.id] }), linked: (b, a) => ["SELECT COUNT(*) n FROM crewAssignments WHERE projects_id = ? AND users_userid = ? AND crewAssignments_deleted = 0", [a.projectId, b.users.limited.id]] },
  { endpoint: "/api/projects/crew/assign.php", label: "rate card role", params: (t, a) => ({ formData: formData({ projects_id: a.projectId, crewAssignments_role: "e2e role", crewAssignments_comment: "", crewRates_id: t.crewRateId, crewAssignments_quantity: 8 }), users: ["e2e person"] }), linked: (b, a) => ["SELECT COUNT(*) n FROM crewAssignments WHERE projects_id = ? AND (crewRates_id = ? OR crewAssignments_price = 3000) AND crewAssignments_deleted = 0", [a.projectId, b.crewRateId]] },
  { endpoint: "/api/projects/crew/edit.php", label: "vendor", params: (t, a) => ({ crewAssignments_id: a.crewAssignmentId, vendors_id: t.vendorId }), linked: (b, a) => ["SELECT COUNT(*) n FROM crewAssignments WHERE crewAssignments_id = ? AND vendors_id = ?", [a.crewAssignmentId, b.vendorId]] },
  { endpoint: "/api/purchaseOrders/duplicate.php", label: "project", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, projects_id: t.projectId }), linked: (b) => ["SELECT COUNT(*) - 1 n FROM purchaseOrders WHERE projects_id = ?", [b.projectId]] },
  { endpoint: "/api/purchaseOrders/addToProject.php", label: "heading", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, type: "labor", projectsQuoteSections_id: t.quoteSectionId, lines: JSON.stringify([{ id: a.purchaseOrderLineId }]) }), linked: (b) => ["SELECT COUNT(*) n FROM projectsQuotePlacements WHERE projectsQuoteSections_id = ?", [b.quoteSectionId]] },
  { endpoint: "/api/purchaseOrders/addToProject.php", label: "line", params: (t, a) => ({ purchaseOrders_id: a.purchaseOrderId, type: "labor", lines: JSON.stringify([{ id: t.purchaseOrderLineId }]) }), linked: (b) => ["SELECT COUNT(*) n FROM purchaseOrderLines WHERE purchaseOrderLines_id = ? AND purchaseOrderLines_sourceId IS NOT NULL", [b.purchaseOrderLineId]] },
  { endpoint: "/api/purchaseOrders/receive.php", label: "line", params: (t, a) => ({ purchaseOrders_id: a.subrentalOrderId, date: "2026-01-02", lines: JSON.stringify([{ line: t.subrentalLineId, quantity: "1" }]) }), linked: (b) => ["SELECT COUNT(*) - 1 n FROM purchaseOrderReceiptLines WHERE purchaseOrderLines_id = ?", [b.subrentalLineId]] },
  { endpoint: "/api/vendorBills/save.php", label: "vendor", params: (t) => ({ vendors_id: t.vendorId, number: "Linked by e2e", date: "2026-01-02", amount: "5", lines: JSON.stringify([{ description: "Expense by e2e" }]) }), linked: (b) => ["SELECT COUNT(*) n FROM vendorBills WHERE vendors_id = ?", [b.vendorId]] },
  { endpoint: "/api/vendorBills/save.php", label: "purchase order", params: (t) => ({ payeeName: `${t.marker} rental house`, number: "Linked by e2e", date: "2026-01-02", amount: "5", lines: JSON.stringify([{ purchaseOrder: t.subrentalOrderId }]) }), linked: (b) => ["SELECT COUNT(*) - 1 n FROM vendorBillLines WHERE purchaseOrders_id = ?", [b.subrentalOrderId]] },
  { endpoint: "/api/vendorBills/save.php", label: "project", params: (t) => ({ payeeName: "Linked by e2e", number: "Linked by e2e", date: "2026-01-02", amount: "5", lines: JSON.stringify([{ description: "Expense by e2e", project: t.projectId }]) }), linked: (b) => ["SELECT COUNT(*) n FROM vendorBillLines WHERE projects_id = ?", [b.projectId]] },
  { endpoint: "/api/vendorBills/applyCredit.php", label: "bill", params: (t, a) => ({ vendorPayments_id: a.vendorCreditId, bills: JSON.stringify([{ bill: t.approvedBillId, amount: "5" }]) }), linked: (b) => ["SELECT COUNT(*) n FROM vendorPaymentAllocations WHERE vendorBills_id = ?", [b.approvedBillId]] },
  { endpoint: "/api/vendorBills/credit.php", label: "vendor", params: (t) => ({ vendors_id: t.vendorId, date: "2026-01-02", amount: "5" }), linked: (b) => ["SELECT COUNT(*) n FROM vendorPayments WHERE vendors_id = ?", [b.vendorId]] },
  { endpoint: "/api/purchaseOrders/createFromLines.php", label: "crew", params: (t, a) => ({ projects_id: a.projectId, sources: JSON.stringify([`crew:${t.crewAssignmentId}`]), payee: "Payee by e2e" }), linked: (b) => ["SELECT COUNT(*) n FROM purchaseOrderLines WHERE purchaseOrderLines_sourceType = 'crew' AND purchaseOrderLines_sourceId = ? AND purchaseOrderLines_deleted = 0", [b.crewAssignmentId]] },
  { endpoint: "/api/projects/crew/edit.php", label: "rate card role", params: (t, a) => ({ crewAssignments_id: a.crewAssignmentId, crewRates_id: t.crewRateId }), linked: (b, a) => ["SELECT COUNT(*) n FROM crewAssignments WHERE crewAssignments_id = ? AND crewRates_id = ?", [a.crewAssignmentId, b.crewRateId]] },
  // Assets are shared only between businesses the user belongs to, and A's user isn't in B
  { endpoint: "/api/projects/assets/assign.php", params: (t, a) => ({ projects_id: a.projectId, assets_id: t === a ? a.spareAssetId : t.assetId }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [a.projectId, b.assetId]] },
  { endpoint: "/api/assets/editAsset.php", params: (t, a) => ({ assets_id: a.assetId, assetTypes_id: t.assetTypeId }), linked: (b, a) => ["SELECT COUNT(*) n FROM assets WHERE assets_id = ? AND assetTypes_id = ?", [a.assetId, b.assetTypeId]] },
  { endpoint: "/api/assets/editAssetType.php", params: (t, a) => ({ formData: formData({ assetTypes_id: a.assetTypeId, assetTypes_name: `${a.marker} asset type`, manufacturers_id: t.manufacturerId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetTypes WHERE assetTypes_id = ? AND manufacturers_id = ?", [a.assetTypeId, b.manufacturerId]] },
  { endpoint: "/api/categories/edit.php", params: (t, a) => ({ formData: formData({ assetCategories_id: a.categoryId, assetCategoriesGroups_id: t.categoryGroupId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetCategories WHERE assetCategories_id = ? AND assetCategoriesGroups_id = ?", [a.categoryId, b.categoryGroupId]] },
  { endpoint: "/api/groups/addAsset.php", params: (t, a) => ({ assets_id: a.assetId, assetGroups_id: t.assetGroupId }), linked: (b, a) => ["SELECT COUNT(*) n FROM assets WHERE assets_id = ? AND FIND_IN_SET(?, assets_assetGroups)", [a.assetId, b.assetGroupId]] },
  { endpoint: "/api/locations/edit.php", params: (t, a) => ({ formData: formData({ locations_id: a.locationId, clients_id: t.clientId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM locations WHERE locations_id = ? AND clients_id = ?", [a.locationId, b.clientId]] },
  { endpoint: "/api/locations/new.php", label: "client", params: (t) => ({ formData: formData({ locations_name: "Location by e2e", clients_id: t.clientId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM locations WHERE instances_id = ? AND clients_id = ?", [a.instanceId, b.clientId]] },
  { endpoint: "/api/locations/new.php", label: "parent location", params: (t) => ({ formData: formData({ locations_name: "Location by e2e", locations_subOf: t.locationId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM locations WHERE instances_id = ? AND locations_subOf = ?", [a.instanceId, b.locationId]] },
  { endpoint: "/api/maintenance/newJob.php", params: (t) => ({ formData: formData({ maintenanceJobs_title: "Job by e2e", maintenanceJobs_assets: String(t.assetId) }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM maintenanceJobs WHERE instances_id = ? AND FIND_IN_SET(?, maintenanceJobs_assets)", [a.instanceId, b.assetId]] },
  { endpoint: "/api/maintenance/job/addAsset.php", params: (t, a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobs_assets: [t.assetId] }), linked: (b, a) => ["SELECT COUNT(*) n FROM maintenanceJobs WHERE maintenanceJobs_id = ? AND FIND_IN_SET(?, maintenanceJobs_assets)", [a.maintenanceJobId, b.assetId]] },
  { endpoint: "/api/maintenance/job/tagUser.php", params: (t, a) => ({ maintenanceJobs_id: a.maintenanceJobId, users_userid: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM maintenanceJobs WHERE maintenanceJobs_id = ? AND FIND_IN_SET(?, maintenanceJobs_user_tagged)", [a.maintenanceJobId, b.users.full.id]] },
  { endpoint: "/api/maintenance/job/changeJobAssigned.php", params: (t, a) => ({ maintenanceJobs_id: a.maintenanceJobId, users_userid: t.users.full.id }), linked: (b, a) => ["SELECT COUNT(*) n FROM maintenanceJobs WHERE maintenanceJobs_id = ? AND maintenanceJobs_user_assignedTo = ?", [a.maintenanceJobId, b.users.full.id]] },
  // The job page shows an attached file's name, so a message must not point at another business's file
  { endpoint: "/api/maintenance/job/sendMessage.php", label: "file", params: (t, a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobsMessages_file: t.fileId }), linked: (b, a) => ["SELECT COUNT(*) n FROM maintenanceJobsMessages WHERE maintenanceJobs_id = ? AND maintenanceJobsMessages_file = ?", [a.maintenanceJobId, b.fileId]] },
  { endpoint: "/api/assets/newAssetType.php", label: "manufacturer", params: (t, a) => ({ formData: formData({ assetTypes_name: "Type by e2e", manufacturers_id: t.manufacturerId, assetCategories_id: a.categoryId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetTypes WHERE instances_id = ? AND manufacturers_id = ?", [a.instanceId, b.manufacturerId]] },
  { endpoint: "/api/assets/newAssetType.php", label: "category", params: (t, a) => ({ formData: formData({ assetTypes_name: "Type by e2e", manufacturers_id: a.manufacturerId, assetCategories_id: t.categoryId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetTypes WHERE instances_id = ? AND assetCategories_id = ?", [a.instanceId, b.categoryId]] },
  { endpoint: "/api/categories/new.php", params: (t) => ({ formData: formData({ assetCategories_name: "Category by e2e", assetCategoriesGroups_id: t.categoryGroupId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM assetCategories WHERE instances_id = ? AND assetCategoriesGroups_id = ?", [a.instanceId, b.categoryGroupId]] },
  { endpoint: "/api/modules/steps/edit.php", params: (t, a) => ({ formData: formData({ modulesSteps_id: a.moduleStepId, modules_id: t.moduleId }) }), linked: (b, a) => ["SELECT COUNT(*) n FROM modulesSteps WHERE modulesSteps_id = ? AND modules_id = ?", [a.moduleStepId, b.moduleId]] },
  // Watchers are notified when assets are added to or removed from the group
  { endpoint: "/api/groups/watch.php", params: (t) => ({ assetGroups_id: t.assetGroupId }), linked: (b, a) => ["SELECT COUNT(*) n FROM users WHERE users_userid = ? AND FIND_IN_SET(?, users_assetGroupsWatching)", [a.users.full.id, b.assetGroupId]] },
  { endpoint: "/api/projects/changeBusinessAddress.php", params: (t, a) => ({ projects_id: a.projectId, instancesAddresses_id: t.businessAddressId }), linked: (b, a) => ["SELECT COUNT(*) n FROM projects WHERE projects_id = ? AND instancesAddresses_id = ?", [a.projectId, b.businessAddressId]] },
  { endpoint: "/api/instances/editInstanceDocuments.php", label: "mail payments to", params: (t) => ({ mailPaymentsTo: t.businessAddressId }), linked: (b, a) => ["SELECT COUNT(*) n FROM instances WHERE instances_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(instances_config_documents, '$.mailPaymentsTo')) = ?", [a.instanceId, b.businessAddressId]] },
];

const maybeFixme = (fixme: string | undefined) => (fixme ? test.fixme : test);

test.describe("reading another business's records", () => {
  for (const c of readCases) {
    maybeFixme(c.fixme)(`${c.endpoint} returns nothing of B's${c.label ? ` (${c.label})` : ""}`, async ({ asA, tenants: { a, b } }) => {
      c.before?.(a);
      const control = await asA.api(c.endpoint, c.params(a), c.method);
      const response = await asA.api(c.endpoint, c.params(b), c.method);
      c.after?.();
      expect(mentions(control, (c.shows ?? ((t) => t.marker))(a)), `control: A's own data\n${control.body.slice(0, 500)}`).toBe(true);
      expect(mentions(response, (c.hides ?? ((t) => t.marker))(b)), response.body.slice(0, 1000)).toBe(false);
    });
  }
  for (const c of pageCases) {
    maybeFixme(c.fixme)(`page ${c.file}${c.label ? ` (${c.label})` : ""} shows nothing of B's`, async ({ asA, tenants: { a, b } }) => {
      c.before?.(a);
      const control = await asA.page(c.url(a));
      const response = await asA.page(c.url(b));
      c.after?.();
      expect(mentions(control, c.shows(a)), `control: A's own page`).toBe(true);
      expect(mentions(response, (c.hides ?? ((t) => t.marker))(b))).toBe(false);
    });
  }
});

test.describe("changing another business's records", () => {
  for (const c of [...writeCases, ...moveCases.map((m) => ({ ...m, move: true }))]) {
    const name = "move" in c ? `${c.endpoint} can't move A's record into B` : `${c.endpoint} leaves B's records alone${c.label ? ` (${c.label})` : ""}`;
    maybeFixme(c.fixme)(name, async ({ asA, tenants: { a, b } }) => {
      if ("before" in c) for (const t of [a, b]) c.before?.(t);
      const before = snapshot(b.instanceId);
      await asA.api(c.endpoint, c.params(b, a));
      const after = snapshot(b.instanceId);
      if (c.restore) dbQuery(...c.restore(a));
      expect(after.data).toEqual(before.data);

      if (c.control !== false) {
        const ownBefore = snapshot(a.instanceId);
        await asA.api(c.endpoint, c.params(a, a));
        expect(snapshot(a.instanceId), "control: the same request changes A's own records").not.toEqual(ownBefore);
      }
      if ("after" in c) c.after?.();
      seedTenants();
    });
  }
});

test.describe("pointing A's records at B's", () => {
  for (const c of linkCases) {
    maybeFixme(c.fixme)(`${c.endpoint} won't link A's data to B's${c.label ? ` (${c.label})` : ""}`, async ({ asA, tenants: { a, b } }) => {
      const before = count(c.linked(b, a));
      await asA.api(c.endpoint, c.params(b, a));
      expect(count(c.linked(b, a))).toBe(before);

      const control = await asA.api(c.endpoint, c.params(a, a));
      expect(succeeded(control), `control: A's own records are accepted\n${control.body.slice(0, 500)}`).toBe(true);
      seedTenants();
    });
  }
});

test.describe("a maintenance job message that already points at B's file", () => {
  test("doesn't show B's file name on A's job page", async ({ asA, tenants: { a, b } }) => {
    dbQuery("INSERT INTO maintenanceJobsMessages (maintenanceJobs_id, users_userid, maintenanceJobsMessages_timestamp, maintenanceJobsMessages_deleted, maintenanceJobsMessages_file) VALUES (?, ?, '2024-01-02 00:00:00', 0, ?)", [a.maintenanceJobId, a.users.full.id, b.fileId]);
    const page = await asA.page(`/maintenance/job.php?id=${a.maintenanceJobId}`);
    dbQuery("UPDATE maintenanceJobsMessages SET maintenanceJobsMessages_deleted = 1 WHERE maintenanceJobs_id = ? AND maintenanceJobsMessages_file = ?", [a.maintenanceJobId, b.fileId]);
    expect(mentions(page, `${a.marker} maintenance job`), "control: A's own page").toBe(true);
    expect(mentions(page, b.marker)).toBe(false);
  });
});

// Not isolation as such, but the same membership check (bCMS::userIsInInstance) guards it
test.describe("a deleted account that is still a member", () => {
  test("can't be made a project manager or assigned a maintenance job", async ({ asA, tenants: { a } }) => {
    const deleted = a.users.deleted.id;
    await asA.api("/api/projects/changeProjectManager.php", { projects_id: a.projectId, users_userid: deleted });
    await asA.api("/api/maintenance/job/changeJobAssigned.php", { maintenanceJobs_id: a.maintenanceJobId, users_userid: deleted });
    expect(dbQuery("SELECT projects_manager FROM projects WHERE projects_id = ?", [a.projectId])[0].projects_manager).not.toBe(deleted);
    expect(dbQuery("SELECT maintenanceJobs_user_assignedTo FROM maintenanceJobs WHERE maintenanceJobs_id = ?", [a.maintenanceJobId])[0].maintenanceJobs_user_assignedTo).not.toBe(deleted);
    seedTenants();
  });

  test("can't be made crew, directly or by accepting their application", async ({ asA, tenants: { a } }) => {
    const deleted = a.users.deleted.id;
    const crew = (userId: number) => dbQuery("SELECT crewAssignments_id FROM crewAssignments WHERE projects_id = ? AND users_userid = ? AND crewAssignments_deleted = 0", [a.projectId, userId]).length;
    const deletedBefore = crew(deleted);
    await asA.api("/api/projects/crew/assign.php", { formData: formData({ projects_id: a.projectId, crewAssignments_role: "e2e role" }), users: [deleted] });
    dbQuery("INSERT INTO projectsVacantRolesApplications (projectsVacantRoles_id, users_userid, projectsVacantRolesApplications_submitted, projectsVacantRolesApplications_deleted, projectsVacantRolesApplications_withdrawn, projectsVacantRolesApplications_status) VALUES (?, ?, NOW(), 0, 0, 0)", [a.vacantRoleId, deleted]);
    const [{ id }] = dbQuery<{ id: number }>("SELECT MAX(projectsVacantRolesApplications_id) id FROM projectsVacantRolesApplications WHERE users_userid = ?", [deleted]);
    await asA.api("/api/projects/crew/crewRoles/accept.php", { projectsVacantRolesApplications_id: id });
    expect(crew(deleted)).toBe(deletedBefore);

    // Control: the limited user's seeded application
    const before = crew(a.users.limited.id);
    expect(succeeded(await asA.api("/api/projects/crew/crewRoles/accept.php", { projectsVacantRolesApplications_id: a.vacancyApplicationId }))).toBe(true);
    expect(crew(a.users.limited.id)).toBe(before + 1);
    seedTenants();
  });
});

test.describe("a member whose role has been deleted", () => {
  test("can't be made a project manager", async ({ asA, tenants: { a } }) => {
    // An earlier spec can leave the shared project with another manager, so start from the seeded one
    dbQuery("UPDATE projects SET projects_manager = ? WHERE projects_id = ?", [a.users.full.id, a.projectId]);
    dbQuery("UPDATE instancePositions SET instancePositions_deleted = 1 WHERE instancePositions_id = ?", [a.positions.limited]);
    await asA.api("/api/projects/changeProjectManager.php", { projects_id: a.projectId, users_userid: a.users.limited.id });
    const [project] = dbQuery<{ projects_manager: number }>("SELECT projects_manager FROM projects WHERE projects_id = ?", [a.projectId]);
    seedTenants();
    expect(project.projects_manager).toBe(a.users.full.id);
  });
});

// The project-asset endpoints check the permission in the selected business, so the project must be in that business too
test.describe("a user with full access to A and a limited role in B", () => {
  test("can't use A's permissions to change the assets on B's projects", async ({ asA, tenants: { a, b } }) => {
    dbQuery("INSERT INTO userInstances (users_userid, instancePositions_id, userInstances_deleted, userInstances_label) VALUES (?, ?, 0, ?)", [a.users.full.id, b.positions.limited, "e2e limited in B"]);
    const self = { instances_id: a.instanceId };
    const before = snapshot(b.instanceId);
    await asA.api("/api/projects/assets/setPrice.php", { ...self, assetsAssignments: [b.assignmentId], assetsAssignments_customPrice: "0.01" });
    await asA.api("/api/projects/assets/setDiscount.php", { ...self, assetsAssignments: [b.assignmentId], assetsAssignments_discount: 99 });
    await asA.api("/api/projects/assets/assign.php", { ...self, projects_id: b.projectId, assets_id: b.spareAssetId });
    await asA.api("/api/projects/assets/unassign.php", { ...self, assetsAssignments: [b.assignmentId] });
    const after = snapshot(b.instanceId);

    // Control: assigning B's asset to A's own project, which members of both businesses can do (cross-business sub-hire)
    const control = await asA.api("/api/projects/assets/assign.php", { ...self, projects_id: a.projectId, assets_id: b.spareAssetId });
    seedTenants();
    expect(after.data).toEqual(before.data);
    expect(succeeded(control), `control: B's asset can still go on A's project\n${control.body.slice(0, 500)}`).toBe(true);
  });
});

test.describe("watching asset groups", () => {
  test("drops groups outside the user's businesses the next time they change what they watch", async ({ asA, tenants: { a, b } }) => {
    // As it could be left by the time before watch.php checked the group
    dbQuery("UPDATE users SET users_assetGroupsWatching = ? WHERE users_userid = ?", [String(b.assetGroupId), a.users.full.id]);
    expect(succeeded(await asA.api("/api/groups/watch.php", { assetGroups_id: a.assetGroupId }))).toBe(true);
    const [row] = dbQuery<{ users_assetGroupsWatching: string }>("SELECT users_assetGroupsWatching FROM users WHERE users_userid = ?", [a.users.full.id]);
    seedTenants();
    expect(row.users_assetGroupsWatching.split(",")).toEqual([String(a.assetGroupId)]);
  });
});

test.describe("a sub-project of a project whose manager has since joined another business", () => {
  test("is managed by its creator, not the other business's user", async ({ asA, tenants: { a, b } }) => {
    dbQuery("UPDATE projects SET projects_manager = ? WHERE projects_id = ?", [b.users.full.id, a.projectId]);
    // What the project page's "new sub-project" button sends
    const response = await asA.api("/api/projects/new.php", { projects_name: "Sub-project by e2e", projectsType_id: a.projectTypeId, projects_manager: b.users.full.id, projects_parent_project_id: a.projectId });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    const [project] = dbQuery<{ projects_manager: number }>("SELECT projects_manager FROM projects WHERE projects_id = ?", [response.json.response.projects_id]);
    expect(project.projects_manager).toBe(a.users.full.id);
    seedTenants();
  });
});

test.describe("a custom dashboard set to another business's page", () => {
  test("can't be set, and isn't shown", async ({ asA, tenants: { a, b } }) => {
    await asA.api("/api/cms/setCustomDashboard.php", { instancePositions_id: a.positions.full, cmsPages_id: b.cmsPageId });
    expect(dbQuery("SELECT cmsPages_id FROM instancePositions WHERE instancePositions_id = ?", [a.positions.full])[0]).toEqual({ cmsPages_id: null });
    const control = await asA.api("/api/cms/setCustomDashboard.php", { instancePositions_id: a.positions.limited, cmsPages_id: a.cmsPageId });
    expect(succeeded(control)).toBe(true);
    expect(dbQuery("SELECT cmsPages_id FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0]).toEqual({ cmsPages_id: a.cmsPageId });
    expect(mentions(await asA.page("/"), b.marker)).toBe(false);
    seedTenants();
  });
});

test("api/cms/editPageConfig.php saves only the fields its form has", async ({ asA, tenants: { a } }) => {
  // It used to save every field sent, so a page could be deleted (nothing else deletes one) or given a made-up date
  const response = await asA.api("/api/cms/editPageConfig.php", { formData: formData({ cmsPages_id: a.cmsPageId, cmsPages_name: "Renamed by e2e", cmsPages_deleted: 1, cmsPages_added: "2001-01-01 00:00:00" }) });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  expect(dbQuery("SELECT cmsPages_name name, cmsPages_deleted deleted, YEAR(cmsPages_added) = 2001 backdated FROM cmsPages WHERE cmsPages_id = ?", [a.cmsPageId])).toEqual([{ name: "Renamed by e2e", deleted: 0, backdated: 0 }]);
  seedTenants();
});

test("api/cms/editPageConfig.php keeps a page's roles and navigation setting when it is archived and unarchived", async ({ asA, tenants: { a } }) => {
  dbQuery("UPDATE cmsPages SET cmsPages_visibleToGroups = ?, cmsPages_showNav = 1 WHERE cmsPages_id = ?", [String(a.positions.full), a.cmsPageId]);
  // What the archive and unarchive buttons on the pages list send
  for (const archived of [1, 0]) {
    const response = await asA.api("/api/cms/editPageConfig.php", { formData: formData({ cmsPages_id: a.cmsPageId, cmsPages_archived: archived }) });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    expect(dbQuery("SELECT cmsPages_archived archived, cmsPages_visibleToGroups roles, cmsPages_showNav showNav FROM cmsPages WHERE cmsPages_id = ?", [a.cmsPageId])).toEqual([{ archived, roles: String(a.positions.full), showNav: 1 }]);
  }
  seedTenants();
});

test.describe("files", () => {
  test("api/file/index.php won't give out a link to another business's file", async ({ asA, tenants: { a, b } }) => {
    // No S3 is configured, so there's no link to check for A's own file: s3URL returns false before it gets that far for B's
    const own = await asA.api("/api/file/index.php", { f: a.fileId });
    const other = await asA.api("/api/file/index.php", { f: b.fileId });
    expect(other.json, other.body.slice(0, 500)).toMatchObject({ result: false });
    expect(own.json?.response?.url ?? own.body).not.toEqual(other.json?.response?.url);
  });

  test("api/file/index.php won't accept a share key for a file that hasn't been shared", async ({ playwright, asA, tenants: { a, b } }) => {
    // An unshared file has a NULL s3files_shareKey, so its "key" would be sha256("|" + id), which anyone can work out
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const anonymous = new Session(request);
    try {
      const forged = (id: number) => createHash("sha256").update(`|${id}`).digest("hex");
      for (const t of [a, b]) {
        const response = await anonymous.api("/api/file/index.php", { f: t.fileId, key: forged(t.fileId) });
        expect(response.json, response.body.slice(0, 500)).toMatchObject({ result: false });
      }
      // Control: once shared, the key share.php hands out does work without logging in. No S3 is configured, so
      // there's no link to check: s3URL gets past the access checks and then fails building it
      const share = await asA.api("/api/file/share.php", { s3files_id: a.fileId });
      expect(succeeded(share), share.body.slice(0, 500)).toBe(true);
      const shared = await anonymous.api("/api/file/index.php", { f: a.fileId, key: share.json.response.s3files_shareKey });
      expect(shared.body).not.toContain("File not found");
    } finally {
      await request.dispose();
      seedTenants();
    }
  });

  test("a shared file's sharing dialog gets the key share.php hands out, not the stored one", async ({ asA, tenants: { a } }) => {
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled')");
    try {
      const share = await asA.api("/api/file/share.php", { s3files_id: a.fileId });
      expect(succeeded(share), share.body.slice(0, 500)).toBe(true);
      const [{ s3files_shareKey: stored }] = dbQuery<{ s3files_shareKey: string }>("SELECT s3files_shareKey FROM s3files WHERE s3files_id = ?", [a.fileId]);
      const page = await asA.page(`/asset.php?id=${a.assetTypeId}`);
      const key = page.body.match(new RegExp(`data-s3fileid="${a.fileId}" data-s3filesharekey="([^"]*)"`))?.[1];
      expect(key).toBe(share.json.response.s3files_shareKey);
      expect(page.body).not.toContain(stored);
    } finally {
      dbQuery("DELETE FROM config WHERE config_key = 'FILES_ENABLED'");
      seedTenants();
    }
  });

  test("api/s3files/uploadSuccess.php won't attach a file to another business's record", async ({ asA, tenants: { a, b } }) => {
    // s3List (which asset.php uses) doesn't filter by business, so a file attached to B's asset type would be listed on B's page
    const s3 = await startFakeS3();
    try {
      await uploadFile(asA, s3, { typeid: 3, subtype: b.assetTypeId });
      expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_meta_type = 3 AND s3files_meta_subType = ? AND instances_id != ?", [b.assetTypeId, b.instanceId])).toHaveLength(0);
      const control = await uploadFile(asA, s3, { typeid: 3, subtype: a.assetTypeId });
      expect(succeeded(control), `control: A's own asset type\n${control.body.slice(0, 300)}`).toBe(true);
      // Every other kind of record: B's is refused, A's accepted
      for (const [typeid, own, other] of [
        [2, a.assetTypeId, b.assetTypeId], [4, a.assetId, b.assetId], [5, a.instanceId, b.instanceId], [7, a.projectId, b.projectId],
        [8, a.maintenanceJobId, b.maintenanceJobId], [9, a.users.full.id, b.users.full.id], [10, a.instanceId, b.instanceId],
        [11, a.locationId, b.locationId], [12, a.moduleId, b.moduleId], [13, a.moduleStepId, b.moduleStepId], [14, a.paymentId, b.paymentId],
        [15, a.instanceId, b.instanceId], [16, a.instanceId, b.instanceId], [17, a.instanceId, b.instanceId], [18, a.vacantRoleId, b.vacantRoleId],
        [19, a.cmsPageId, b.cmsPageId], [20, a.projectId, b.projectId], [21, a.projectId, b.projectId], [22, a.projectId, b.projectId],
      ]) {
        const upload = (subtype: number) => uploadFile(asA, s3, { typeid, subtype });
        expect(succeeded(await upload(other)), `type ${typeid}, B's record`).toBe(false);
        expect(succeeded(await upload(own)), `type ${typeid}, A's record`).toBe(true);
      }
      expect(succeeded(await uploadFile(asA, s3, { typeid: 99, subtype: a.projectId })), "unknown type").toBe(false);
      expect(succeeded(await uploadFile(asA, s3, { typeid: 99, subtype: "" })), "unknown type, not attached").toBe(false);
      expect(succeeded(await uploadFile(asA, s3, { typeid: 12, subtype: "" })), "known type, not attached").toBe(true);
      // Shared (catalogue) asset types belong to no business, and every business can attach files to them
      dbQuery("INSERT INTO assetTypes (assetTypes_name, instances_id, manufacturers_id, assetCategories_id, assetTypes_inserted) VALUES ('E2E shared upload type', NULL, ?, ?, NOW())", [a.manufacturerId, a.categoryId]);
      const [shared] = dbQuery<{ assetTypes_id: number }>("SELECT assetTypes_id FROM assetTypes WHERE assetTypes_name = 'E2E shared upload type' AND instances_id IS NULL");
      try {
        const upload = await uploadFile(asA, s3, { typeid: 3, subtype: shared.assetTypes_id });
        expect(succeeded(upload), `shared asset type\n${upload.body.slice(0, 300)}`).toBe(true);
      } finally {
        dbQuery("DELETE FROM assetTypes WHERE assetTypes_name = 'E2E shared upload type'");
      }
    } finally {
      await s3.stop();
      dbQuery("DELETE FROM s3files WHERE s3files_original_name = 'Uploaded_by_e2e.pdf' OR s3files_name = 'Uploaded by e2e'");
    }
  });

  test("uploads are refused while file storage is disabled", async ({ asA, tenants: { a } }) => {
    for (const endpoint of ["/api/s3files/uploadSuccess.php", "/api/s3files/generateSignatureUppy.php", "/api/s3files/appUploader.php", "/api/s3files/uploadProjectInvoice.php", "/api/s3files/upload.php"]) {
      const response = await asA.api(endpoint, { id: a.projectId, name: "uploads/e2e/e2e.pdf", size: 1, typeid: 7, subtype: a.projectId, originalName: "e2e.pdf", public: 0 });
      expect(succeeded(response), `${endpoint}\n${response.body.slice(0, 300)}`).toBe(false);
    }
    expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_filename = 'e2e' AND s3files_path = 'uploads/e2e'")).toHaveLength(0);
  });

  test("api/file/avatarGen.php draws initials for any user", async ({ asA, tenants: { a, b } }) => {
    // Only the initials, so this is allowed: user pages across businesses show avatars
    for (const user of [a.users.full, b.users.full]) {
      const response = await asA.api("/api/file/avatarGen.php", { users_userid: user.id }, "GET");
      expect(response.body).toContain("<svg");
      expect(mentions(response, "E2E_TENANT")).toBe(false);
    }
  });
});

test.describe("the public vacancies embed", () => {
  test("lists only the business's own public vacancies, and only when it has turned the embed on", async ({ request, tenants: { a, b } }) => {
    const publicConfig = JSON.stringify({ enabled: true, enableVacancies: true });
    dbQuery("UPDATE instances SET instances_publicConfig = ? WHERE instances_id IN (?, ?)", [publicConfig, a.instanceId, b.instanceId]);
    dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_showPublic = 1 WHERE projectsVacantRoles_id IN (?, ?)", [a.vacantRoleId, b.vacantRoleId]);
    const own = await (await request.get(`/public/embed/jobs.php?i=${a.instanceId}`)).text();
    dbQuery("UPDATE instances SET instances_publicConfig = NULL WHERE instances_id = ?", [a.instanceId]);
    const disabled = await (await request.get(`/public/embed/jobs.php?i=${a.instanceId}`)).text();
    seedTenants();

    expect(own).toContain(`${a.marker} vacancy`);
    expect(own).not.toContain(b.marker);
    expect(disabled).toContain("Disabled by AnthroRMS administrator");
    expect(disabled).not.toContain(a.marker);
  });
});

test.describe("importing assets", () => {
  // The columns import.php expects, in order (see $CSVHEADERS there)
  const headers = ["assetTypes_name", "assetTypes_description", "assetTypes_productLink", "assetTypes_mass", "assetTypes_dayRate", "assetTypes_weekRate", "assetTypes_value", "assetCategories_name", "manufacturers_name", "assets_tag", "assets_notes", "assets_storageLocation", "assets_dayRate", "assets_WeekRate", "assets_value", "assets_mass", ...Array.from({ length: 10 }, (_, i) => `assetType_definableFieldsName_${i + 1}`), ...Array.from({ length: 10 }, (_, i) => `asset_definableFields_${i + 1}`)];
  const csv = (row: Record<string, string>) => Buffer.from([headers.join(","), headers.map((h) => row[h] ?? "").join(",")].join("\n") + "\n");
  const upload = (tag: string, typeName: string, manufacturerName: string, categoryName: string) => ({
    csvFile: { name: "assets.csv", mimeType: "text/csv", buffer: csv({ assetTypes_name: typeName, assetCategories_name: categoryName, manufacturers_name: manufacturerName, assets_tag: tag }) },
  });

  test("matches types, manufacturers and categories by name only within the business", async ({ asA, tenants: { a, b } }) => {
    const tag = `E2E-IMPORT-${Date.now()}`;
    // B's names, apart from the category: an unknown category fails the row, and so should B's
    const typeName = `Imported ${Date.now()}`;
    dbQuery("UPDATE assetTypes SET assetTypes_name = ? WHERE assetTypes_id = ?", [typeName, b.assetTypeId]);
    const manufacturerName = `Imported manufacturer ${Date.now()}`;
    dbQuery("UPDATE manufacturers SET manufacturers_name = ? WHERE manufacturers_id = ?", [manufacturerName, b.manufacturerId]);
    const response = await asA.upload("/api/assets/import.php", upload(tag, typeName, manufacturerName, `${a.marker} category`));
    const [asset] = dbQuery<{ instances_id: number; assetTypes_id: number; manufacturers_id: number }>(
      "SELECT assets.instances_id, assets.assetTypes_id, assetTypes.manufacturers_id FROM assets JOIN assetTypes USING (assetTypes_id) WHERE assets_tag = ?", [tag]);
    const withBCategory = await asA.upload("/api/assets/import.php", upload(`${tag}-B`, `${typeName} 2`, manufacturerName, `${b.marker} category`)); // A new type, so the category is looked up
    const withBCategoryImported = dbQuery("SELECT assets_id FROM assets WHERE assets_tag = ?", [`${tag}-B`]).length;
    // Tidy up before asserting: the new type and manufacturer are named like B's
    dbQuery("DELETE FROM assets WHERE assets_tag LIKE ?", [`${tag}%`]);
    dbQuery("DELETE FROM assetTypes WHERE assetTypes_name IN (?, ?) AND instances_id = ?", [typeName, `${typeName} 2`, a.instanceId]);
    dbQuery("DELETE FROM manufacturers WHERE manufacturers_name = ? AND instances_id = ?", [manufacturerName, a.instanceId]);
    seedTenants();

    expect(asset, response.body.slice(0, 500)).toBeDefined();
    expect(asset.instances_id).toBe(a.instanceId);
    expect(asset.assetTypes_id).not.toBe(b.assetTypeId);
    expect(asset.manufacturers_id).not.toBe(b.manufacturerId);
    expect(withBCategoryImported, withBCategory.body.slice(0, 500)).toBe(0);
  });

  test("needs ASSETS:IMPORT", async ({ asLimitedA, tenants: { a } }) => {
    const tag = `E2E-IMPORT-${Date.now()}`;
    const response = await asLimitedA.upload("/api/assets/import.php", upload(tag, `${a.marker} asset type`, `${a.marker} manufacturer`, `${a.marker} category`));
    expect(succeeded(response)).toBe(false);
    expect(dbQuery("SELECT assets_id FROM assets WHERE assets_tag = ?", [tag])).toHaveLength(0);
  });
});

test.describe("a server admin with ASSETS:EDIT:ANY_ASSET_TYPE", () => {
  test("can edit another business's asset type and keep its own manufacturer", async ({ playwright, tenants: { b } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const admin = await newSession(request, TEST_USER.email, TEST_USER.password);
    await admin.page("/"); // A server admin with no business of their own is put in the first one on the server, which isn't B
    const current = (await admin.api("/api/instances/list.php")).json.response.find((instance: { this: boolean }) => instance.this);
    expect(current?.instances_id, "the super admin is working in another business").not.toBe(b.instanceId);
    const response = await admin.api("/api/assets/editAssetType.php", {
      formData: formData({ assetTypes_id: b.assetTypeId, assetTypes_name: `${b.marker} asset type`, manufacturers_id: b.manufacturerId, assetCategories_id: b.categoryId }),
    });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    await request.dispose();
    seedTenants();
  });
});

test.describe("reprocessing pictures", () => {
  // A 1x1 PNG
  const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
  /** Stores a picture attached to the business's asset type, as uploaded by its full user. Returns its id. */
  function storePicture(s3: FakeS3, t: Tenant, name: string, uploaded: string) {
    const filename = `e2e-isolation-${name}-${Date.now()}`;
    s3.objects.set(`uploads/E2E-ISOLATION/${filename}.png`, PNG);
    dbQuery(`INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size, s3files_meta_public,
      s3files_meta_type, s3files_meta_subType, s3files_meta_uploaded, users_userid, s3files_meta_physicallyStored) VALUES (?, 'uploads/E2E-ISOLATION', ?, ?, 'png', ?, ?, 0, 2, ?, ?, ?, 1)`,
    [t.instanceId, `e2e-isolation-${name}`, filename, `e2e-isolation-${name}.png`, PNG.length, t.assetTypeId, uploaded, t.users.full.id]);
    return dbQuery<{ id: number }>("SELECT s3files_id AS id FROM s3files WHERE s3files_filename = ?", [filename])[0].id;
  }
  const retired = (id: number) => dbQuery<{ d: string | null }>("SELECT s3files_meta_deleteOn AS d FROM s3files WHERE s3files_id = ?", [id])[0].d !== null;

  test("api/file/original.php, dimensions.php and replace.php won't read or replace another business's picture", async ({ asA, tenants: { a, b } }) => {
    const s3 = await startFakeS3();
    try {
      const own = storePicture(s3, a, "a-original", "2020-01-01 10:00:00");
      const ownReplacement = storePicture(s3, a, "a-replacement", "2030-01-01 10:00:00");
      const other = storePicture(s3, b, "b-original", "2020-01-01 10:00:00");
      const otherReplacement = storePicture(s3, b, "b-replacement", "2030-01-01 10:00:00");

      // Reading the stored picture
      const read = (id: number) => asA.request.get(`/api/file/original.php?s3files_id=${id}`);
      const ownRead = await read(own);
      expect(ownRead.status(), "control: A's own picture").toBe(200);
      expect((await ownRead.body()).equals(PNG)).toBe(true);
      const otherRead = await read(other);
      expect(otherRead.status()).not.toBe(200);
      expect((await otherRead.body()).equals(PNG)).toBe(false);

      // Its dimensions
      const dimensions = await asA.api("/api/file/dimensions.php", { s3files_ids: [own, other] });
      expect(dimensions.json.response.dimensions, dimensions.body.slice(0, 300)).toEqual({ [own]: { width: 1, height: 1 } });

      // Replacing: B's picture with A's upload, and A's picture with B's upload
      expect(succeeded(await asA.api("/api/file/replace.php", { s3files_id: other, replacement: ownReplacement }))).toBe(false);
      expect(succeeded(await asA.api("/api/file/replace.php", { s3files_id: own, replacement: otherReplacement }))).toBe(false);
      expect(succeeded(await asA.api("/api/file/replace.php", { s3files_id: other, replacement: otherReplacement }))).toBe(false);
      for (const id of [own, ownReplacement, other, otherReplacement]) expect(retired(id), `file ${id}`).toBe(false);
      expect(dbQuery("SELECT s3files_meta_uploaded AS u FROM s3files WHERE s3files_id = ?", [otherReplacement])[0].u).toBe("2030-01-01 10:00:00");

      const control = await asA.api("/api/file/replace.php", { s3files_id: own, replacement: ownReplacement });
      expect(succeeded(control), `control: A's own picture\n${control.body.slice(0, 300)}`).toBe(true);
      expect(retired(own)).toBe(true);
    } finally {
      await s3.stop();
      dbQuery("DELETE FROM s3files WHERE s3files_name LIKE 'e2e-isolation-%'");
    }
  });
});
