import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, formData, mentions, type Result, succeeded, type Tenant, test } from "../tenants";

/**
 * How a user finds their way around: the sidebar, which lists what the business does day to day, and the business
 * settings menu (settingsMenu() in src/common/libs/bCMS/bCMS.php), which every settings page shows down its left.
 * Both offer only what the user may open. The account page has a menu like the settings one for its sections.
 */

// Every section of the settings menu, as the full-access user sees it without file storage: [name, page]
const sections: [string, string][] = [
  ["Business profile", "/instances/settings.php"],
  ["Public site", "/instances/public.php"],
  ["Billing & usage", "/instances/billing.php"],
  ["Users", "/instances/users.php"],
  ["Roles & permissions", "/instances/permissions.php"],
  ["Security", "/instances/security.php"],
  ["Joining", "/instances/signupCodes.php"],
  ["Project types", "/instances/projectTypes.php"],
  ["Project statuses", "/instances/projectStatuses.php"],
  ["Asset statuses", "/instances/configuration/asset-status.php"],
  ["Calendar", "/instances/calendarSettings.php"],
  ["Finance", "/instances/configuration/finance.php"],
  ["Documents", "/instances/configuration/invoices.php"],
  ["Categories", "/instances/customCategories.php"],
  ["Manufacturers", "/manufacturers.php"],
  ["Cable colours", "/instances/configuration/barcodes.php"],
  ["CMS pages", "/cms/list.php"],
  ["Dashboards by role", "/cms/customDashboards.php"],
];

const decode = (html: string) => html.replace(/&amp;/g, "&").trim();
/** The sidebar's headings and links, in order: [text, href] with a heading's href empty */
function sidebar(page: Result): [string, string][] {
  const start = page.body.indexOf("nav-sidebar flex-column");
  const menu = page.body.slice(start, page.body.indexOf("</nav>", start));
  const found: [string, string][] = [];
  for (const match of menu.matchAll(/<li class="nav-header">([^<]+)<\/li>|<a href="([^"]*)"[^>]*class="nav-link[^"]*"[^>]*>\s*<i[^>]*><\/i>\s*<p[^>]*>\s*([^<]+?)\s*</g)) {
    found.push(match[1] ? [decode(match[1]), ""] : [decode(match[3]), match[2].replace(/^https?:\/\/[^/]+/, "")]);
  }
  return found;
}
/** The settings menu a page shows: the sections it lists, and the one it marks as being viewed */
function settingsMenu(page: Result) {
  const start = page.body.indexOf('id="settingsMenu"');
  if (start === -1) return null;
  const menu = page.body.slice(start, page.body.indexOf("</nav>", start));
  const links = [...menu.matchAll(/<a class="nav-link py-1( active)?" href="([^"]*)"><i[^>]*><\/i>([^<]+)<\/a>/g)];
  return {
    names: links.map((link) => decode(link[3])),
    viewing: links.filter((link) => link[1]).map((link) => decode(link[3])),
    groups: [...menu.matchAll(/settingsMenuGroupName[^>]*>([^<]+)</g)].map((group) => decode(group[1])),
    // The drop-down a phone gets lists the same sections
    options: [...menu.matchAll(/<option value="[^"]+"\s*(?:selected)?\s*>([^<]+)</g)].map((option) => decode(option[1])),
  };
}
const settingsLink = (page: Result) => /<a href="([^"]*)" class="nav-link( active)?" id="settingsLink">/.exec(page.body);

/** Gives business A's limited role these permissions on top of its own for the length of `during` */
async function withPermissions(a: Tenant, permissions: string[], during: () => Promise<void>) {
  const before = dbQuery<{ a: string }>("SELECT instancePositions_actions a FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].a;
  dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[before, ...permissions].join(","), a.positions.limited]);
  try {
    await during();
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [before, a.positions.limited]);
  }
}

test("the sidebar lists the business's work by area, with settings behind one link", async ({ asA }) => {
  const dashboard = await asA.page("/");
  const links = sidebar(dashboard);
  const headings = links.filter(([, href]) => href === "").map(([text]) => text);
  expect(headings.slice(0, 4)).toEqual(["ASSETS", "BUSINESS", "TEAM", "PROJECTS"]);

  const under = (heading: string) => {
    const from = links.findIndex(([text, href]) => href === "" && text === heading);
    const rest = links.slice(from + 1);
    const to = rest.findIndex(([, href]) => href === "");
    return rest.slice(0, to === -1 ? undefined : to).map(([text]) => text);
  };
  expect(links.slice(0, 2).map(([text]) => text)).toEqual(["Dashboard", "Calendar"]);
  expect(under("ASSETS")).toEqual(["Assets", "New Asset", "Import Assets", "Groups", "Locations", "Maintenance", "Barcode Scanner"]);
  expect(under("BUSINESS")).toEqual(["Clients", "Payments", "Receivables", "Reports", "Stats", "Settings"]);
  expect(under("TEAM")).toEqual(["Crew Vacancies", "Training"]);
  // The links to make and list projects come before the projects themselves, however many there are
  expect(under("PROJECTS").slice(0, 2)).toEqual(["New Project", "All Projects"]);

  // What is set up once and then left is in the settings menu, not here
  const hrefs = links.map(([, href]) => href);
  for (const moved of ["/manufacturers.php", "/cms/list.php", "/instances/billing.php", "/instances/navigation.php"]) expect(hrefs, moved).not.toContain(moved);
  expect(settingsLink(dashboard)?.[1]).toMatch(/\/instances\/settings\.php$/);
  expect(settingsLink(dashboard)?.[2], "not lit away from the settings pages").toBeUndefined();
  expect(settingsMenu(dashboard), "the dashboard has no settings menu").toBeNull();
});

test("settings opens on its first section, and every section shows the menu with itself marked", async ({ asA, tenants: { a } }) => {
  // The old landing page's address still works
  const landing = await asA.page("/instances/navigation.php");
  expect(settingsMenu(landing)?.viewing).toEqual(["Business profile"]);

  const pages = new Map<string, Result>();
  for (const [name, url] of sections) {
    const page = await asA.page(url);
    pages.set(url, page);
    const menu = settingsMenu(page);
    expect(menu, `${url} has the settings menu`).not.toBeNull();
    expect(menu!.names, url).toEqual(sections.map(([section]) => section));
    expect(menu!.options, `${url} drop-down`).toEqual(menu!.names);
    expect(menu!.viewing, url).toEqual([name]);
    expect(menu!.groups, url).toEqual(["Business", "People & access", "Projects", "Money & documents", "Assets", "Pages"]);
    expect(settingsLink(page)?.[2], `${url} lights Settings in the sidebar`).toBe(" active");
    expect(page.body, `${url} has no tab bar of its own`).not.toContain("Back to Settings");
  }

  // Two-step verification for the business has a section of its own, out of the business profile
  expect(pages.get("/instances/security.php")!.body).toContain('id="mfaPolicy"');
  expect(pages.get("/instances/settings.php")!.body).not.toContain('id="mfaPolicy"');
  expect(pages.get("/instances/settings.php")!.body).toContain('id="basicSettings"');
  // Joining is the sign-up codes with the trusted domains below them
  const joining = pages.get("/instances/signupCodes.php")!;
  expect(mentions(joining, `${a.marker} signup code`)).toBe(true);
  expect(joining.body).toContain('name="domains"');
});

test("the trusted domains page's address leads to Joining", async ({ asA }) => {
  const response = await asA.request.get("/instances/trustedDomains.php", { maxRedirects: 0 });
  expect(response.status()).toBe(302);
  expect(response.headers()["location"]).toMatch(/\/instances\/signupCodes\.php$/);
});

test("Finance and Documents each save only their own settings", async ({ asA, tenants: { a } }) => {
  const stored = () => dbQuery<Record<string, string | number | null>>("SELECT instances_quoteTerms, instances_termsAndPayment, instances_config_paymentDueDays, instances_config_financialYearStart, instances_config_depreciationMonths FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  /** The fields a page's Save sends to editInstance.php: its script from `start` to the reload */
  const saves = (page: Result, start: string) => {
    const from = page.body.indexOf(start);
    expect(from, start).toBeGreaterThan(-1);
    const script = page.body.slice(from, page.body.indexOf("location.reload", from));
    return [...script.matchAll(/'name': '([^']+)'/g)].map((match) => match[1]);
  };
  const finance = ["instances_config_paymentDueDays", "instances_config_financialYearStart", "instances_config_depreciationMonths"];
  const footers = ["instances_termsAndPayment", "instances_quoteTerms"];
  const financePage = await asA.page("/instances/configuration/finance.php");
  const documentsPage = await asA.page("/instances/configuration/invoices.php");
  expect(saves(financePage, "$('#saveFinance').on('click'")).toEqual(finance);
  // Documents has one Save for the whole page, which sends the footers to editInstance.php on their own, in its only call there
  expect(documentsPage.body.split("instances/editInstance.php").length - 1, "calls to editInstance.php on the Documents page").toBe(1);
  expect(saves(documentsPage, 'ajaxcall("instances/editInstance.php"')).toEqual(footers);
  for (const field of finance) {
    expect(financePage.body, field).toContain(`id="${field}"`);
    expect(documentsPage.body, field).not.toContain(`id="${field}"`);
  }
  for (const field of footers) {
    expect(documentsPage.body, field).toContain(`id="${field}"`);
    expect(financePage.body, field).not.toContain(`id="${field}"`);
  }

  // What each sends changes those settings and leaves the other page's alone
  const before = stored();
  const send = (fields: Record<string, string>) => asA.api("/api/instances/editInstance.php", { instances_id: a.instanceId, formData: formData(fields) });
  try {
    dbQuery("UPDATE instances SET instances_quoteTerms = 'E2E quote footer', instances_termsAndPayment = 'E2E invoice footer' WHERE instances_id = ?", [a.instanceId]);
    expect(succeeded(await send({ instances_config_paymentDueDays: "21", instances_config_financialYearStart: "4", instances_config_depreciationMonths: "36" }))).toBe(true);
    expect(stored()).toEqual({ instances_quoteTerms: "E2E quote footer", instances_termsAndPayment: "E2E invoice footer", instances_config_paymentDueDays: 21, instances_config_financialYearStart: 4, instances_config_depreciationMonths: 36 });
    expect(succeeded(await send({ instances_termsAndPayment: "New invoice footer", instances_quoteTerms: "New quote footer" }))).toBe(true);
    expect(stored()).toEqual({ instances_quoteTerms: "New quote footer", instances_termsAndPayment: "New invoice footer", instances_config_paymentDueDays: 21, instances_config_financialYearStart: 4, instances_config_depreciationMonths: 36 });
  } finally {
    dbQuery("UPDATE instances SET instances_quoteTerms = ?, instances_termsAndPayment = ?, instances_config_paymentDueDays = ?, instances_config_financialYearStart = ?, instances_config_depreciationMonths = ? WHERE instances_id = ?",
      [before.instances_quoteTerms, before.instances_termsAndPayment, before.instances_config_paymentDueDays, before.instances_config_financialYearStart, before.instances_config_depreciationMonths, a.instanceId]);
  }
});

test("Joining offers whichever of sign-up codes and trusted domains a user may set", async ({ asLimitedA, tenants: { a } }) => {
  // Trusted domains alone: Joining is the trusted domains page, marked in the menu
  await withPermissions(a, ["BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS"], async () => {
    expect(settingsLink(await asLimitedA.page("/"))?.[1]).toMatch(/\/instances\/trustedDomains\.php$/);
    const page = await asLimitedA.page("/instances/trustedDomains.php");
    expect(settingsMenu(page)).toMatchObject({ names: ["Joining"], viewing: ["Joining"], groups: ["People & access"] });
    expect(page.body).toContain('name="domains"');
    expect(mentions(await asLimitedA.page("/instances/signupCodes.php"), "Page not found")).toBe(true);
  });
  // Sign-up codes alone: Joining is those, without the trusted domains
  await withPermissions(a, ["BUSINESS:USER_SIGNUP_CODES:VIEW"], async () => {
    const page = await asLimitedA.page("/instances/signupCodes.php");
    expect(settingsMenu(page)).toMatchObject({ names: ["Joining"], viewing: ["Joining"] });
    expect(mentions(page, `${a.marker} signup code`)).toBe(true);
    expect(page.body).not.toContain('name="domains"');
    expect(mentions(await asLimitedA.page("/instances/trustedDomains.php"), "Page not found")).toBe(true);
  });
});

test("the menu and the sidebar offer only what a user may open", async ({ asLimitedA, tenants: { a } }) => {
  // No settings permission at all: no link, no menu, and the old landing page is not found
  const dashboard = await asLimitedA.page("/");
  expect(settingsLink(dashboard)).toBeNull();
  expect(sidebar(dashboard).map(([text]) => text)).not.toContain("Import Assets");
  expect(mentions(await asLimitedA.page("/instances/navigation.php"), "Page not found")).toBe(true);

  // Anyone may look at the manufacturers; without a hand in keeping them the page stands alone
  const manufacturers = await asLimitedA.page("/manufacturers.php");
  expect(mentions(manufacturers, `${a.marker} manufacturer`)).toBe(true);
  expect(settingsMenu(manufacturers)).toBeNull();

  // One permission: settings is that one section, and the link goes straight to it
  await withPermissions(a, ["ASSETS:ASSET_CATEGORIES:VIEW"], async () => {
    expect(settingsLink(await asLimitedA.page("/"))?.[1]).toMatch(/\/instances\/customCategories\.php$/);
    const landing = await asLimitedA.page("/instances/navigation.php");
    expect(settingsMenu(landing)).toMatchObject({ names: ["Categories"], viewing: ["Categories"], groups: ["Assets"] });
    // A page they can open that isn't in their menu marks nothing
    expect(settingsMenu(await asLimitedA.page("/manufacturers.php"))).toMatchObject({ names: ["Categories"], viewing: [] });
  });
  await withPermissions(a, ["ASSETS:MANUFACTURERS:EDIT"], async () => {
    expect(settingsMenu(await asLimitedA.page("/manufacturers.php"))).toMatchObject({ names: ["Manufacturers"], viewing: ["Manufacturers"] });
  });

  // Importing assets is a job, not a setting: it is in the sidebar for those who may, with or without any settings
  await withPermissions(a, ["ASSETS:IMPORT"], async () => {
    const page = await asLimitedA.page("/");
    expect(sidebar(page)).toContainEqual(["Import Assets", "/instances/importAssets.php"]);
    expect(settingsLink(page)).toBeNull();
  });
});

test("whoever pays for the business reaches billing through settings", async ({ asLimitedA, tenants: { a } }) => {
  const before = dbQuery<{ u: number | null }>("SELECT instances_billingUser u FROM instances WHERE instances_id = ?", [a.instanceId])[0].u;
  dbQuery("UPDATE instances SET instances_billingUser = ? WHERE instances_id = ?", [a.users.limited.id, a.instanceId]);
  try {
    expect(settingsLink(await asLimitedA.page("/"))?.[1]).toMatch(/\/instances\/billing\.php$/);
    expect(settingsMenu(await asLimitedA.page("/instances/billing.php"))).toMatchObject({ names: ["Billing & usage"], viewing: ["Billing & usage"] });
  } finally {
    dbQuery("UPDATE instances SET instances_billingUser = ? WHERE instances_id = ?", [before, a.instanceId]);
  }
});

test.describe("in the browser", () => {
  test.beforeEach(async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
  });

  test("the settings menu finds a section by name, and is a drop-down on a phone", async ({ page }) => {
    await page.goto("/instances/settings.php");
    const menu = page.locator("#settingsMenu");
    await expect(menu.locator("a.nav-link:visible")).toHaveCount(sections.length);
    await expect(menu.locator("#settingsMenuSelect")).toBeHidden();
    // The sidebar keeps Settings lit, and the menu marks the page being viewed
    await expect(page.locator("#settingsLink")).toHaveClass(/active/);
    await expect(menu.locator("a.nav-link.active")).toHaveText("Business profile");

    // Typing narrows the menu, hiding the groups left with nothing in them
    await menu.locator("#settingsMenuFind").fill("status");
    await expect(menu.locator("a.nav-link:visible")).toHaveText(["Project statuses", "Asset statuses"]);
    await expect(menu.locator(".settingsMenuGroupName:visible")).toHaveText(["Projects"]);
    await menu.locator("#settingsMenuFind").fill("no such setting");
    await expect(menu.locator("#settingsMenuNone")).toBeVisible();
    // Enter opens the first match
    await menu.locator("#settingsMenuFind").fill("cable");
    await menu.locator("#settingsMenuFind").press("Enter");
    await page.waitForURL("**/instances/configuration/barcodes.php");
    await expect(menu.locator("a.nav-link.active")).toHaveText("Cable colours");

    // On a phone there is no room beside the page: the menu is a drop-down above it
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(menu.locator("a.nav-link:visible")).toHaveCount(0);
    const select = menu.locator("#settingsMenuSelect");
    await expect(select).toHaveValue(/\/instances\/configuration\/barcodes\.php$/);
    await select.selectOption({ label: "Users" });
    await page.waitForURL("**/instances/users.php");
    await expect(menu.locator("#settingsMenuSelect option:checked")).toHaveText("Users");
  });

  test("the account page's menu shows one section at a time, names it in the address, and is a drop-down on a phone", async ({ page }) => {
    // An address naming a section opens it
    await page.goto("/user.php#personas");
    const menu = page.locator("#accountMenu");
    await expect(page.locator("#personas")).toBeVisible();
    await expect(menu.locator("a.nav-link.active")).toHaveText("Personas");
    await expect(menu.locator("#accountMenuSelect")).toBeHidden();

    // Choosing another shows it in place: the address names it, and the page doesn't jump
    // (dispatched, as a click() would scroll the link into view first)
    await page.evaluate(() => window.scrollTo(0, 0));
    await menu.getByRole("link", { name: "Calendar sync" }).dispatchEvent("click");
    await expect(page.locator("#export")).toBeVisible();
    await expect(page.locator("#personas")).toBeHidden();
    await expect(menu.locator("a.nav-link.active")).toHaveText("Calendar sync");
    await expect(page).toHaveURL(/\/user\.php#export$/);
    expect(await page.evaluate(() => window.scrollY)).toBe(0);

    // The profile picture's old address lands on Profile, which has the picture under the details
    await page.evaluate(() => history.replaceState(null, "", "#profilepicture"));
    await page.reload();
    await expect(page.locator("#account #profilepicture")).toBeVisible();
    await expect(menu.locator("a.nav-link.active")).toHaveText("Profile");

    // On a phone the menu is a drop-down, and choosing from it shows that section
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(menu.locator("a.nav-link:visible")).toHaveCount(0);
    const select = menu.locator("#accountMenuSelect");
    await expect(select).toHaveValue("#account");
    await select.selectOption({ label: "Notifications" });
    await expect(page.locator("#notifications")).toBeVisible();
    await expect(page.locator("#account")).toBeHidden();
    await expect(page).toHaveURL(/\/user\.php#notifications$/);
  });
});
