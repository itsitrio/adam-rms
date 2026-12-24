/**
 * Every screenshot the docs use, in one list. Adding a shot is adding a line: a file name (it is saved as
 * website/static/img/screenshots/<name>.png) and the page to open. `seed` holds the IDs of the demo records
 * (see seed.php's output), so a URL can name a project, client and so on.
 *
 * Options:
 *  - `loggedOut`: open it without logging in (the login page)
 *  - `clip`: a CSS selector to photograph instead of the whole window, e.g. ".content-wrapper" for the page without
 *    the menu, or a card
 *  - `fullPage`: the whole page however long, rather than the window (1440x900). Use sparingly: long pages make big files
 *  - `before`: something to do once the page has loaded, such as opening a modal
 */
import type { Page } from "@playwright/test";

export type Seed = {
  instanceId: number;
  users: Record<string, number>;
  projectTypes: Record<string, number>;
  statuses: Record<string, number>;
  projects: Record<string, number>;
  clients: Record<string, number>;
  vendors: Record<string, number>;
  assetTypes: Record<string, number>;
  assets: Record<string, number[]>;
  locations: Record<string, number>;
  maintenanceJobs: number[];
  vacancies: Record<string, number>;
  modules: number[];
  cmsPage: number;
};

export type Shot = {
  name: string;
  url: (seed: Seed) => string;
  loggedOut?: boolean;
  clip?: string;
  fullPage?: boolean;
  before?: (page: Page) => Promise<void>;
};

const project = (key: string, tab = "") => (s: Seed) => `/project/?id=${s.projects[key]}${tab}`;
/** Hides the sidebar with the menu button, for a table too wide to show its last column (the buttons) beside it */
const hideSidebar = async (page: Page) => {
  await page.locator('[data-widget="pushmenu"]').first().click();
  await page.mouse.move(720, 890); // Off the button
  await page.waitForTimeout(500);
};

export const shots: Shot[] = [
  // Getting in
  { name: "login", url: () => "/login/", loggedOut: true },
  { name: "dashboard", url: () => "/" },
  // The dashboard ready to rearrange: each widget gets its handle, arrows, width and remove buttons
  { name: "dashboard-edit", url: () => "/", before: async (page) => { await page.locator("#dashboardEditButton").click(); await page.waitForTimeout(300); } },
  // The sidebar turned into its editor, and the box that adds a link of your own to it
  { name: "sidebar-edit", url: () => "/", before: async (page) => { await page.locator("#sidebarEditButton").click(); await page.locator("#sidebarEditorSave").waitFor(); await page.waitForTimeout(300); } },
  // The same in a narrow window, where it stays in the sidebar
  {
    name: "sidebar-edit-compact",
    url: () => "/",
    clip: ".main-sidebar",
    before: async (page) => {
      await page.setViewportSize({ width: 900, height: 800 });
      await page.locator('[data-widget="pushmenu"]').first().click();
      await page.locator("#sidebarEditButton").click();
      await page.locator("#sidebarEditorSave").waitFor();
      await page.waitForTimeout(500);
    },
  },
  {
    name: "sidebar-link",
    url: () => "/",
    before: async (page) => {
      await page.locator("#sidebarEditButton").click();
      await page.locator("#sidebarEditorAddLink").click();
      await page.locator("#sidebarLinkName").fill("Truss in stock");
      await page.locator("#sidebarLinkUrl").fill("/assets.php?q=truss");
      await page.locator('.sidebarLinkIcon[data-icon="fas fa-search"]').click();
      await page.waitForTimeout(400);
    },
  },
  { name: "search", url: () => "/search.php?term=Christmas" },

  // Assets
  // The filters are a column beside the results, so the assets themselves are in the picture
  { name: "assets-list", url: () => "/assets.php" },
  { name: "assets-table", url: () => "/assets.php?view=table" },
  {
    name: "asset-type",
    url: (s) => `/asset.php?id=${s.assetTypes.t1}`,
    // The type page opens on its calendar; the docs want the list of assets
    before: async (page) => {
      await page.locator('a.nav-link[href="#assets"]').click();
      await page.waitForTimeout(400);
    },
  },
  { name: "asset", url: (s) => `/asset.php?id=${s.assetTypes.t1}&asset=${s.assets.t1[2]}` },
  {
    name: "asset-edit",
    url: (s) => `/asset.php?id=${s.assetTypes.t1}&asset=${s.assets.t1[2]}`,
    before: async (page) => {
      await page.locator('a[href="#editAsset"]').click();
      await page.waitForTimeout(600);
    },
  },
  { name: "asset-unserialised", url: (s) => `/asset.php?id=${s.assetTypes.sm58}&asset=${s.assets.sm58[0]}` },
  { name: "asset-new", url: () => "/newAsset.php" },
  { name: "assets-search", url: () => "/assets.php" },
  { name: "asset-import", url: () => "/instances/importAssets.php" },
  { name: "asset-groups", url: () => "/instances/groups.php" },
  { name: "manufacturers", url: () => "/manufacturers.php" },
  { name: "locations", url: () => "/location/" },

  // Projects
  { name: "projects-list", url: () => "/project/list.php" },
  { name: "project-new", url: () => "/project/new.php" },
  { name: "project-overview", url: project("carol") },
  {
    name: "project-assets",
    url: project("carol", "#assets-view"),
    // The list opens on its totals; show the business's own kit
    before: async (page) => {
      await page.locator("#asset-list-tab-thisinstance").click();
      await page.waitForTimeout(600);
      await page.locator("#expandAll").click();
      await page.waitForTimeout(800);
    },
  },
  { name: "project-dispatch", url: project("pirates", "#assets-board") },
  { name: "project-quote-layout", url: project("oliver", "#quote-layout") },
  { name: "project-finance", url: project("carol", "#payments-view") },
  { name: "project-crew", url: project("pirates", "#crew-view") },
  { name: "project-files-notes", url: project("carol", "#file-view") },
  { name: "project-comments", url: project("carol", "#log-view") },
  { name: "project-sub-projects", url: project("carol", "#calendar-view") },
  { name: "project-add-assets", url: (s) => `/assets.php?project=${s.projects.party}&project_referer=${s.projects.party}` },
  { name: "calendar", url: () => "/instances/calendar.php" },

  // Crew
  { name: "crew-vacancies", url: () => "/project/crew/vacancies.php" },
  { name: "crew-vacancy-applications", url: (s) => `/project/crew/applications.php?id=${s.vacancies.party}` },

  // Clients and money
  { name: "clients-list", url: () => "/clients.php", before: hideSidebar },
  { name: "client", url: (s) => `/client.php?id=${s.clients.harbourside}` },
  { name: "vendors-list", url: () => "/vendors.php", before: hideSidebar },
  { name: "vendor", url: (s) => `/vendor.php?id=${s.vendors.kessler}` },
  { name: "receivables", url: () => "/receivables.php" },
  { name: "ledger", url: () => "/ledger.php" },
  { name: "reports", url: () => "/reports/" },

  // Maintenance
  { name: "maintenance-list", url: () => "/maintenance/" },
  { name: "maintenance-job", url: (s) => `/maintenance/job.php?id=${s.maintenanceJobs[0]}` },
  { name: "barcode-scanner", url: () => "/maintenance/barcode.php" },
  { name: "barcode-generator", url: () => "/maintenance/barcodeGenerator.php" },

  // Training
  { name: "training-list", url: () => "/training/" },
  { name: "training-module", url: (s) => `/training/module.php?id=${s.modules[0]}` },
  { name: "training-module-users", url: (s) => `/training/module.php?id=${s.modules[0]}&users` },
  { name: "training-module-steps", url: (s) => `/training/module.php?id=${s.modules[0]}&steps` },
  // The radio mics module is hybrid, so its user list has certifications
  { name: "training-certifications", url: (s) => `/training/module.php?id=${s.modules[1]}&users` },
  {
    name: "training-module-edit",
    url: () => "/training/",
    before: async (page) => {
      await page.locator('button[title="Edit"]').first().click();
      await page.waitForTimeout(600);
    },
  },

  // Pages and the public site
  { name: "cms-pages", url: () => "/cms/list.php" },
  {
    name: "cms-page-settings",
    url: () => "/cms/list.php",
    before: async (page) => {
      await page.locator('#pageListSortable [data-target^="#editModal"]').first().click();
      await page.waitForTimeout(600);
    },
  },
  { name: "cms-page", url: (s) => `/cms/?p=${s.cmsPage}` },
  { name: "cms-page-edit", url: (s) => `/cms/edit.php?p=${s.cmsPage}` },
  { name: "cms-page-stats", url: (s) => `/cms/stats.php?p=${s.cmsPage}` },
  { name: "dashboards-by-role", url: () => "/cms/customDashboards.php" },
  { name: "public-site-settings", url: () => "/instances/public.php" },
  { name: "public-site-vacancies", url: (s) => `/public/embed/jobs.php?i=${s.instanceId}`, loggedOut: true },

  // Business settings
  { name: "business-settings", url: () => "/instances/settings.php" },
  { name: "business-users", url: () => "/instances/users.php" },
  { name: "business-roles", url: () => "/instances/permissions.php" },
  { name: "business-project-statuses", url: () => "/instances/projectStatuses.php" },
  { name: "business-project-status-edit", url: (s) => `/instances/projectStatusEdit.php?id=${s.statuses["Quote Sent"]}`, fullPage: true },
  { name: "business-project-types", url: () => "/instances/projectTypes.php" },
  { name: "business-project-type-edit", url: (s) => `/instances/projectTypeEdit.php?id=${s.projectTypes.dry}`, fullPage: true },
  { name: "business-asset-statuses", url: () => "/instances/configuration/asset-status.php" },
  { name: "business-signup-codes", url: () => "/instances/signupCodes.php" },
  { name: "business-stats", url: () => "/instances/stats.php" },

  // Your account
  { name: "account", url: () => "/user.php" },
  { name: "account-theme", url: () => "/user.php#theme" },
  { name: "account-security", url: () => "/user.php#passwordsocial" },

  // Server administration
  { name: "server-users", url: () => "/server/users.php" },
  { name: "server-businesses", url: () => "/server/instances.php" },
  { name: "server-config", url: () => "/server/config.php" },
  { name: "server-branding", url: () => "/server/branding.php" },
  { name: "server-permissions", url: () => "/server/permissions.php" },
  {
    name: "server-business-edit",
    url: () => "/server/instances.php",
    clip: ".modal.show .modal-content",
    before: async (page) => {
      await page.getByRole("button", { name: "More actions" }).first().click();
      await page.locator('[data-target^="#editModal"]').first().click();
      await page.locator(".modal.show .modal-content").waitFor();
      await page.waitForTimeout(500);
    },
  },
  { name: "server-audit-log", url: () => "/server/auditLog.php" },
];
