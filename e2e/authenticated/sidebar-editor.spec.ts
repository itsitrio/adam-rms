import type { Page } from "@playwright/test";
import { test, expect, dbQuery, newSession, seedTenants, succeeded, type Result, type Session } from "../tenants";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { cacheCdn } from "../cdn";
import { newProject } from "../projects";

/**
 * The sidebar people arrange for themselves (src/common/libs/Sidebar/Sidebar.php): each person's own in each
 * business, the business's default for everyone or for one role, links of their own, how the list of projects is
 * shown, and the places in the bar at the bottom on phones. A link only ever shows to someone who may open its page.
 */

const decode = (html: string) => html.replace(/&amp;/g, "&").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&#039;/g, "'").trim();
/** The sidebar's headings and links, in order: [text, href] with a heading's href empty */
function sidebar(page: Result): [string, string][] {
  const start = page.body.indexOf("nav-sidebar flex-column");
  const menu = page.body.slice(start, page.body.indexOf("</nav>", start));
  const found: [string, string][] = [];
  for (const match of menu.matchAll(/<li class="nav-header[^"]*"[^>]*>([^<]+)<|<a href="([^"]*)"[^>]*class="nav-link[^"]*"[^>]*>\s*<i[^>]*><\/i>\s*<p[^>]*>\s*([^<]+?)\s*</g)) {
    found.push(match[1] ? [decode(match[1]), ""] : [decode(match[3]), decode(match[2]).replace(/^https?:\/\/127\.0\.0\.1(:\d+)?/, "")]);
  }
  return found;
}
const names = async (session: Session, url = "/") => sidebar(await session.page(url)).map(([text]) => text);
/** The links under a heading, up to the next one */
function under(links: [string, string][], heading: string) {
  const from = links.findIndex(([text, href]) => href === "" && text === heading);
  if (from === -1) return null;
  const rest = links.slice(from + 1);
  const to = rest.findIndex(([, href]) => href === "");
  return rest.slice(0, to === -1 ? undefined : to).map(([text]) => text);
}
/** The phone's bottom bar: the names of its places, More included */
const bottomBar = (page: Result) => [...page.body.matchAll(/class="bottom-bar-item"[^>]*>\s*<i[^>]*><\/i><span>([^<]+)<\/span>/g)].map((match) => decode(match[1]));

type Item = { link: string } | { custom: { name: string; icon?: string; url: string; newTab?: boolean } };
type Section = { id?: string | null; name?: string | null; collapsed?: boolean; items: Item[] };
const links = (...keys: string[]): Item[] => keys.map((link) => ({ link }));
const layout = (sections: Section[], rest: Record<string, unknown> = {}) => JSON.stringify({ sections, ...rest });
const save = (session: Session, sections: Section[], rest: Record<string, unknown> = {}) => session.api("/api/account/sidebarLayout.php", { layout: layout(sections, rest) });
const saveDefault = (session: Session, sections: Section[], role: number | "" = "", rest: Record<string, unknown> = {}) =>
  session.api("/api/instances/sidebarDefault.php", { layout: layout(sections, rest), instancePositions_id: role });
/** Every built-in link not named in `shown`, so a saved layout says where each link is and nothing is added to it */
const ALL = ["dashboard", "calendar", "assets", "newAsset", "importAssets", "groups", "locations", "maintenance", "barcode", "clients", "vendors", "purchaseOrders", "documents", "vendorBills", "payables",
  "ledger", "receivables", "reports", "stats", "settings", "crewVacancies", "training", "newProject", "allProjects", "projectList", "cmsPages", "help", "support", "serverAdmin"];
const hideRest = (...shown: string[]) => ({ hidden: ALL.filter((key) => !shown.includes(key)) });

test.beforeEach(() => {
  seedTenants();
});

test("someone with no sidebar of their own gets the built-in one, and what its editor needs", async ({ asA, asLimitedA }) => {
  const page = await asA.page("/");
  expect(page.body).toContain('id="sidebarEditButton"');
  const editor = (await asA.api("/api/account/sidebarLayout.php")).json.response;
  expect(editor.source).toBe("builtIn");
  expect(editor.layout.sections.map((section: Section) => section.id)).toEqual(["main", "assets", "business", "team", "projects", "pages", "help", "server"]);
  expect(editor.layout.sections.flatMap((section: Section) => section.items.map((item) => (item as { link: string }).link))).toEqual(ALL);
  expect(editor.layout.bottomBar).toEqual(["dashboard", "assets", "allProjects", "barcode"]);
  expect(editor.canSetDefault).toBe(true);
  expect(bottomBar(page)).toEqual(["Dashboard", "Assets", "Projects", "Scan", "More"]);

  // The limited user is told which links they may not see, and can't set a default
  const limited = (await asLimitedA.api("/api/account/sidebarLayout.php")).json.response;
  expect(limited.canSetDefault).toBe(false);
  expect(limited.roles).toBeUndefined();
  expect(limited.links.clients.permitted).toBe(true);
  expect(limited.links.stats.permitted).toBe(false);
  expect(limited.links.settings.permitted).toBe(false);
  expect(bottomBar(await asLimitedA.page("/"))).toEqual(["Dashboard", "Assets", "Projects", "More"]);
});

test("the sidebars to start from each name every link once, shown or hidden, and are layouts as they stand", async ({ asA }) => {
  const presets = (await asA.api("/api/account/sidebarLayout.php")).json.response.presets;
  expect(Object.keys(presets)).toEqual(["builtIn", "warehouse", "crew", "projectManager", "office"]);
  expect(Object.values(presets).map((preset) => (preset as { name: string }).name)).toEqual(["Everything", "Warehouse", "Crew", "Project manager", "Office and finance"]);
  for (const [key, preset] of Object.entries(presets) as [string, { layout: { sections: Section[]; hidden: string[]; bottomBar: string[] } }][]) {
    const placed = preset.layout.sections.flatMap((section) => section.items.map((item) => (item as { link: string }).link));
    expect([...placed, ...preset.layout.hidden].sort(), key).toEqual([...ALL].sort());
    expect(preset.layout.sections.every((section) => section.items.length > 0), key).toBe(true);
    expect(preset.layout.bottomBar, key).toHaveLength(4);
    // Saved as it is, it comes back the same: nothing in it is dropped or moved by the checks
    expect((await asA.api("/api/account/sidebarLayout.php", { layout: JSON.stringify(preset.layout) })).json.response.layout, key).toEqual(preset.layout);
  }
});

test("sections, their names and order, hidden links and links of one's own are saved, for that person in that business only", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const before = await names(asLimitedA);
  const saved = await save(
    asA,
    [
      { id: "main", name: null, items: [...links("dashboard", "clients"), { custom: { name: "Truss in stock", icon: "fas fa-search", url: "/assets.php?q=truss" } }] },
      { id: null, name: "Warehouse", items: links("barcode", "assets") },
      { id: "help", name: "Find out", items: [...links("help"), { custom: { name: "Rigging wiki", icon: "fas fa-external-link-alt", url: "https://example.com/wiki?a=1&b=2", newTab: true } }] },
    ],
    hideRest("dashboard", "clients", "barcode", "assets", "help"),
  );
  expect(succeeded(saved)).toBe(true);

  const page = await asA.page("/assets.php");
  expect(sidebar(page)).toEqual([
    ["Dashboard", "/"],
    ["Clients", "/clients.php"],
    ["Truss in stock", "/assets.php?q=truss"],
    ["Warehouse", ""],
    ["Barcode Scanner", "/maintenance/barcode.php"],
    ["Assets", "/assets.php"],
    ["Find out", ""],
    ["Help", "/help/"],
    ["Rigging wiki", "https://example.com/wiki?a=1&b=2"],
  ]);
  // A link to another site opens in a new tab without handing it this window
  expect(page.body).toMatch(/<a href="https:\/\/example\.com\/wiki\?a=1&amp;b=2" target="_blank" rel="noopener" class="nav-link">/);
  expect((await asA.api("/api/account/sidebarLayout.php")).json.response.source).toBe("own");

  // Nobody else's sidebar changed, in this business or the other
  expect(await names(asLimitedA)).toEqual(before);
  expect(dbQuery("SELECT users_userid, instancePositions_id FROM sidebarLayouts WHERE sidebarLayouts_deleted = 0")).toEqual([{ users_userid: a.users.full.id, instancePositions_id: null }]);
  expect(dbQuery("SELECT * FROM sidebarLayouts WHERE instances_id = ?", [b.instanceId])).toHaveLength(0);

  // A hidden link's page still opens: the sidebar never decides what someone may see
  expect((await asA.page("/vendors.php")).body).not.toContain("Oops! Page not found.");

  // Resetting brings the built-in sidebar back
  expect(succeeded(await asA.api("/api/account/sidebarLayout.php", { reset: 1 }))).toBe(true);
  const reset = sidebar(await asA.page("/"));
  expect(under(reset, "ASSETS")).toEqual(["Assets", "New Asset", "Import Assets", "Groups", "Locations", "Maintenance", "Barcode Scanner"]);
  expect(reset.map(([text]) => text)).not.toContain("Truss in stock");
});

test("a link shows only to someone who may open it, wherever a layout puts it", async ({ asA, asLimitedA }) => {
  // The limited user's own layout names pages they can't open
  await save(asLimitedA, [{ name: "Mine", items: links("stats", "settings", "vendors", "clients", "serverAdmin", "newProject") }], hideRest("stats", "settings", "vendors", "clients", "serverAdmin", "newProject"));
  expect(sidebar(await asLimitedA.page("/"))).toEqual([["Mine", ""], ["Clients", "/clients.php"]]);
  expect((await asLimitedA.page("/instances/stats.php")).body).toContain("Oops! Page not found.");

  // A section with nothing in it for them has no heading either
  await save(asLimitedA, [{ name: "Money", items: links("ledger", "stats") }, { name: "Work", items: links("assets") }], hideRest("ledger", "stats", "assets"));
  expect(await names(asLimitedA)).toEqual(["Work", "Assets"]);
  expect(await names(asA)).toContain("Stats");
});

test("a business's default is for those without their own, and a role's comes before it", async ({ asA, asLimitedA, tenants: { a } }) => {
  expect(succeeded(await saveDefault(asA, [{ name: "Everyone", items: links("assets", "clients", "stats") }], "", hideRest("assets", "clients", "stats")))).toBe(true);
  expect(await names(asLimitedA)).toEqual(["Everyone", "Assets", "Clients"]);
  expect(await names(asA)).toEqual(["Everyone", "Assets", "Clients", "Stats"]);
  expect((await asLimitedA.api("/api/account/sidebarLayout.php")).json.response.source).toBe("business");

  expect(succeeded(await saveDefault(asA, [{ name: "Crew", items: links("clients", "assets") }], a.positions.limited, hideRest("assets", "clients")))).toBe(true);
  expect(await names(asLimitedA)).toEqual(["Crew", "Clients", "Assets"]);
  expect(await names(asA), "the full-access role has no default of its own").toEqual(["Everyone", "Assets", "Clients", "Stats"]);
  expect((await asA.api("/api/account/sidebarLayout.php")).json.response.defaults.sort()).toEqual(["", String(a.positions.limited)].sort());

  // Their own comes before both
  await save(asLimitedA, [{ name: "Mine", items: links("assets") }], hideRest("assets"));
  expect(await names(asLimitedA)).toEqual(["Mine", "Assets"]);
  await asLimitedA.api("/api/account/sidebarLayout.php", { reset: 1 });

  expect(succeeded(await asA.api("/api/instances/sidebarDefault.php", { remove: 1, instancePositions_id: a.positions.limited }))).toBe(true);
  expect(await names(asLimitedA)).toEqual(["Everyone", "Assets", "Clients"]);
  expect(succeeded(await asA.api("/api/instances/sidebarDefault.php", { remove: 1, instancePositions_id: "" }))).toBe(true);
  expect(under(sidebar(await asLimitedA.page("/")), "ASSETS")).toEqual(["Assets", "Groups", "Locations", "Maintenance"]);
});

test("only someone who may edit the business's settings can set its default, and only for its own roles", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  expect(succeeded(await saveDefault(asLimitedA, [{ name: "Mine", items: links("assets") }]))).toBe(false);
  expect(succeeded(await saveDefault(asA, [{ name: "Mine", items: links("assets") }], b.positions.limited))).toBe(false);
  expect(dbQuery("SELECT * FROM sidebarLayouts WHERE instances_id IN (?, ?)", [a.instanceId, b.instanceId])).toHaveLength(0);
});

test("a layout is checked: unknown links, repeats and unsafe addresses are dropped, and names are shown as text", async ({ asA }) => {
  const payload = '"><script>alert(1)</script>';
  const saved = await save(
    asA,
    [
      {
        id: "nope", name: payload, collapsed: true,
        items: [
          ...links("assets", "assets", "nope"),
          { custom: { name: payload, icon: 'fas fa-star" onmouseover="alert(1)', url: "/assets.php" } },
          { custom: { name: "Script", url: "javascript:alert(1)" } },
          { custom: { name: "Elsewhere", url: "//evil.example/" } },
          { custom: { name: "Data", url: "data:text/html,hi" } },
          { custom: { name: "", url: "/assets.php" } },
          { custom: { name: "Quote", url: '/assets.php?q="><b>' } },
        ],
      },
    ],
    { ...hideRest("assets"), projects: { show: "theirs", limit: 100000 }, bottomBar: ["assets", "assets", "projectList", "nope", "clients", "vendors", "help", "stats"] },
  );
  expect(succeeded(saved)).toBe(true);
  const kept = saved.json.response.layout;
  expect(kept.sections).toHaveLength(1);
  expect(kept.sections[0].id).toBeNull();
  expect(kept.sections[0].items).toEqual([{ link: "assets" }, { custom: { name: payload, icon: "fas fa-link", url: "/assets.php", newTab: false } }]);
  expect(kept.projects).toEqual({ show: "all", limit: 100 });
  expect(kept.bottomBar).toEqual(["assets", "clients", "vendors", "help"]);

  const page = await asA.page("/");
  expect(page.body).not.toContain("<script>alert(1)</script>");
  expect(sidebar(page)).toEqual([[payload, ""], ["Assets", "/assets.php"], [payload, "/assets.php"]]);

  for (const bad of ["not json", "[]", '{"sections":"no"}']) expect(succeeded(await asA.api("/api/account/sidebarLayout.php", { layout: bad })), bad).toBe(false);
});

test("a link added since a sidebar was saved joins its section, which comes back if it had gone", async ({ asA }) => {
  // As if Vendors and Training were added after this was saved: it names neither, shown or hidden
  const rest = hideRest("assets", "clients", "vendors", "training");
  rest.hidden = rest.hidden.filter((key) => key !== "vendors" && key !== "training");
  await save(asA, [{ id: "business", name: "Office", items: links("clients") }, { id: "assets", name: "Kit", items: links("assets") }], rest);
  expect(sidebar(await asA.page("/")).map(([text]) => text)).toEqual(["Office", "Clients", "Vendors", "Kit", "Assets", "TEAM", "Training"]);
});

test("the list of projects can be only one's own, and capped", async ({ asA, asLimitedA, tenants: { a } }) => {
  const mine = await newProject(asA, a, a.users.limited.id, { start: "2031-03-01 09:00:00", end: "2031-03-02 09:00:00" });
  const theirs = await newProject(asA, a, a.users.full.id, { start: "2031-03-05 09:00:00", end: "2031-03-06 09:00:00" });
  const projectLinks = async (session: Session) => sidebar(await session.page("/")).filter(([, href]) => href.startsWith("/project/?id=")).map(([, href]) => Number(href.split("=")[1]));
  const all = await projectLinks(asLimitedA);
  expect(all).toContain(mine);
  expect(all).toContain(theirs);

  await save(asLimitedA, [{ id: "projects", name: "Shows", items: links("allProjects", "projectList") }], { ...hideRest("allProjects", "projectList"), projects: { show: "mine", limit: 0 } });
  // Only what they manage or crew: not the one the full-access user manages, which has no crew
  expect(await projectLinks(asLimitedA)).toContain(mine);
  expect(await projectLinks(asLimitedA)).not.toContain(theirs);

  await save(asLimitedA, [{ id: "projects", name: "Shows", items: links("allProjects", "projectList") }], { ...hideRest("allProjects", "projectList"), projects: { show: "all", limit: 1 } });
  const capped = await asLimitedA.page("/");
  // The first project (with any sub-projects it has), then how many are left out
  const listed = await projectLinks(asLimitedA);
  expect(listed[0]).toBe(all[0]);
  expect(listed.length).toBeLessThan(all.length);
  expect(sidebar(capped).at(-1)?.[0]).toMatch(/^[1-9]\d* more$/);
  expect(sidebar(capped).at(-1)?.[1]).toBe("/project/list.php");

  // Hidden, the projects aren't listed at all
  await save(asLimitedA, [{ id: "projects", name: "Shows", items: links("allProjects") }], hideRest("allProjects"));
  expect(await names(asLimitedA)).toEqual(["Shows", "All Projects"]);
});

test("the phone's bottom bar holds the places chosen, less any the person may not open", async ({ asA, asLimitedA }) => {
  const sections = [{ id: "main", name: null, items: links("dashboard") }];
  await save(asA, sections, { ...hideRest("dashboard"), bottomBar: ["clients", "stats", "purchaseOrders", "help"] });
  const page = await asA.page("/clients.php");
  expect(bottomBar(page)).toEqual(["Clients", "Stats", "Orders", "Help", "More"]);
  // Each place knows the pages it is lit on
  expect(page.body).toContain('class="bottom-bar-item" data-section="^\\/clients\\.php$"');
  expect(page.body).toContain('class="bottom-bar-item" data-section="^/help/"');

  await save(asLimitedA, sections, { ...hideRest("dashboard"), bottomBar: ["clients", "stats", "purchaseOrders", "help"] });
  expect(bottomBar(await asLimitedA.page("/"))).toEqual(["Clients", "Help", "More"]);
  // None is a choice too
  await save(asLimitedA, sections, { ...hideRest("dashboard"), bottomBar: [] });
  expect(bottomBar(await asLimitedA.page("/"))).toEqual(["More"]);
});

test("a sidebar is per business for someone in two", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const shared = await newSession(request, sharedUser.email, password);
  const switchTo = (id: number) => shared.api("/api/instances/switch.php", { instances_id: id });
  await switchTo(a.instanceId);
  expect(succeeded(await save(shared, [{ name: "Only in A", items: links("assets") }], hideRest("assets")))).toBe(true);
  expect(await names(shared)).toEqual(["Only in A", "Assets"]);
  await switchTo(b.instanceId);
  expect(await names(shared)).not.toContain("Only in A");
  expect(dbQuery("SELECT * FROM sidebarLayouts WHERE instances_id = ?", [b.instanceId])).toHaveLength(0);
  await request.dispose();
});

test.describe("in the browser", () => {
  async function open(page: Page, email: string, password: string, url = "/assets.php") {
    await cacheCdn(page.context());
    await login(page, email, password);
    await page.goto(url);
  }
  const shown = (page: Page) => page.locator(".main-sidebar nav .nav-sidebar > li:visible").evaluateAll((items) => items.map((item) => (item.textContent ?? "").replace(/\s+/g, " ").trim()));
  async function saveAndWaitForReload(page: Page) {
    const reloaded = page.waitForEvent("framenavigated", (frame) => frame === page.mainFrame());
    await page.locator("#sidebarEditorSave").click();
    await reloaded;
    await page.waitForLoadState("domcontentloaded");
  }

  test("the sidebar is edited in place: hide, move, rename, a new section and a link of one's own", async ({ page, asA, tenants: { a, password } }) => {
    await open(page, a.users.full.email, password);
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    await expect(page.locator("#sidebarEditor")).toBeVisible();
    await expect(page.locator(".main-sidebar nav")).toBeHidden();
    // On a screen this wide it has the whole window: sections side by side, and what is hidden in view beside them
    await expect(page.locator("body > #sidebarEditor.sidebarEditorWide")).toBeVisible();
    const [first, second, hiddenList] = await Promise.all(['.sidebarEditorSection[data-id="main"]', '.sidebarEditorSection[data-id="assets"]', "#sidebarEditorHidden"].map(async (selector) => (await page.locator(selector).boundingBox())!));
    expect(second.y).toBe(first.y);
    expect(second.x).toBeGreaterThan(first.x + first.width);
    expect(hiddenList.x).toBeGreaterThan(second.x + second.width);
    expect(hiddenList.y + hiddenList.height).toBeLessThan(page.viewportSize()!.height);

    await page.getByRole("button", { name: "Hide Import Assets" }).click();
    await expect(page.locator('#sidebarEditorHidden [data-link="importAssets"]')).toBeVisible();
    await page.getByRole("button", { name: "Move Barcode Scanner up" }).click(); // From the keyboard-friendly buttons
    // Past the top of its section, a link goes to the end of the one above
    await page.getByRole("button", { name: "Move Assets up", exact: true }).click();
    await page.locator('.sidebarEditorSection[data-id="assets"] .sidebarEditorSectionName').fill("Warehouse");
    await page.locator('.sidebarEditorSection[data-id="team"] .sidebarEditorSectionCollapse').click();

    await page.locator("#sidebarEditorAddLink").click();
    await page.locator("#sidebarLinkName").fill("Truss in stock");
    // An address that is neither a page here nor a web address is refused
    await page.locator("#sidebarLinkUrl").fill("javascript:alert(1)");
    await page.getByRole("button", { name: "Add link" }).click();
    await expect(page.locator("#sidebarLinkUrl")).toHaveClass(/is-invalid/);
    // A page of this site pasted whole is kept as its path
    await page.locator("#sidebarLinkUrl").fill(`${BASE_URL}/assets.php?q=truss`);
    await page.getByRole("radio", { name: "search" }).click();
    await page.getByRole("button", { name: "Add link" }).click();
    await expect(page.locator('.sidebarEditorItem[data-custom="1"]')).toContainText("Truss in stock");

    await page.locator("#sidebarEditorProjectsLimit").fill("3");
    await page.getByRole("combobox", { name: "Bottom bar, place 4" }).selectOption("clients");
    await saveAndWaitForReload(page);

    await expect(page.locator("#sidebarEditor")).toHaveCount(0);
    const saved = (await asA.api("/api/account/sidebarLayout.php")).json.response.layout;
    expect(saved.sections[0]).toEqual({
      id: "main", name: null, collapsed: false,
      items: [{ link: "dashboard" }, { link: "calendar" }, { link: "assets" }, { custom: { name: "Truss in stock", icon: "fas fa-search", url: "/assets.php?q=truss", newTab: false } }],
    });
    expect(saved.sections[1]).toEqual({ id: "assets", name: "Warehouse", collapsed: false, items: links("newAsset", "groups", "locations", "barcode", "maintenance") });
    expect(saved.sections.find((section: Section) => section.id === "team").collapsed).toBe(true);
    expect(saved.hidden).toEqual(["importAssets"]);
    expect(saved.projects).toEqual({ show: "all", limit: 3 });
    expect(saved.bottomBar).toEqual(["dashboard", "assets", "allProjects", "clients"]);

    const now = await shown(page);
    expect(now.slice(0, 6)).toEqual(["Dashboard", "Calendar", "Assets", "Truss in stock", "Warehouse", "New Asset"]);
    expect(now).not.toContain("Import Assets");
    // The collapsed section is only its heading until it is chosen
    expect(now).toContain("TEAM");
    expect(now).not.toContain("Training");
    await page.locator(".sidebarSectionToggle", { hasText: "TEAM" }).click();
    await expect(page.locator(".main-sidebar nav .nav-link", { hasText: "Training" })).toBeVisible();
    // On a page inside it, it starts open
    await page.goto("/training/");
    await expect(page.locator(".main-sidebar nav .nav-link", { hasText: "Training" })).toBeVisible();
    await expect(page.locator(".sidebarSectionToggle", { hasText: "TEAM" })).toHaveAttribute("aria-expanded", "true");

    // Cancel leaves it as saved; reset goes back to the built-in sidebar
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    await page.getByRole("button", { name: "Hide Dashboard" }).click();
    await page.locator("#sidebarEditorCancel").click();
    await expect(page.locator(".main-sidebar nav .nav-link", { hasText: "Dashboard" })).toBeVisible();
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    const reloaded = page.waitForEvent("framenavigated", (frame) => frame === page.mainFrame());
    await page.locator("#sidebarEditorReset").click();
    await page.getByRole("button", { name: "Reset", exact: true }).click();
    await reloaded;
    await expect(page.locator(".main-sidebar nav .nav-link", { hasText: "Import Assets" })).toBeVisible();
    expect(dbQuery("SELECT * FROM sidebarLayouts WHERE instances_id = ? AND sidebarLayouts_deleted = 0", [a.instanceId])).toHaveLength(0);
  });

  test("links can be dragged, a removed section's links move up, and the sidebar can be saved as the business's default", async ({ page, asLimitedA, tenants: { a, password } }) => {
    await open(page, a.users.full.email, password);
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    const handle = page.locator('.sidebarEditorItem[data-link="groups"] .sidebarEditorHandle');
    const target = page.locator('.sidebarEditorItem[data-link="dashboard"]');
    const from = (await handle.boundingBox())!;
    const to = (await target.boundingBox())!;
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
    await page.mouse.down();
    for (let step = 1; step <= 20; step++) {
      await page.mouse.move(from.x + ((to.x + 20 - from.x) * step) / 20, from.y + ((to.y + 3 - from.y) * step) / 20);
      await page.waitForTimeout(20);
    }
    await page.waitForTimeout(200); // Let Sortable settle on the drop position
    await page.mouse.up();
    await expect.poll(() => page.locator("#sidebarEditorSections .sidebarEditorItem").first().getAttribute("data-link")).toBe("groups");

    // Removing TEAM puts its links at the end of BUSINESS, above it
    await page.locator('.sidebarEditorSection[data-id="team"] .sidebarEditorSectionRemove').click();
    await expect(page.locator('.sidebarEditorSection[data-id="business"] .sidebarEditorItem').last()).toHaveAttribute("data-link", "training");

    await page.locator("#sidebarEditorDefault").click();
    await page.locator("#sidebarDefaultFor").selectOption(String(a.positions.limited));
    await page.getByRole("button", { name: "Save as default", exact: true }).click();
    await expect(page.getByText("People who haven't arranged their own sidebar now see this one.")).toBeVisible();

    // The role gets it, with only what it may open; the editor's own sidebar isn't saved until they choose Save
    const limited = sidebar(await asLimitedA.page("/")).map(([text]) => text);
    expect(limited.slice(0, 3)).toEqual(["Groups", "Dashboard", "Calendar"]);
    expect(limited).not.toContain("TEAM");
    expect(dbQuery("SELECT users_userid, instancePositions_id FROM sidebarLayouts WHERE instances_id = ? AND sidebarLayouts_deleted = 0", [a.instanceId])).toEqual([{ users_userid: null, instancePositions_id: a.positions.limited }]);
  });

  test("where the sidebar slides in, the editor stays in it, folded to one section at a time", async ({ page, asA, tenants: { a, password } }) => {
    await open(page, a.users.full.email, password);
    await page.setViewportSize({ width: 900, height: 800 });
    await page.reload();
    await page.locator('[data-widget="pushmenu"]').first().click();
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    await expect(page.locator(".main-sidebar #sidebarEditor:not(.sidebarEditorWide)")).toBeVisible();
    const section = (id: string) => page.locator(`.sidebarEditorSection[data-id="${id}"]`);

    // Only the first section shows its links; the others say how many they have
    await expect(page.locator('.sidebarEditorItem[data-link="dashboard"]')).toBeVisible();
    await expect(page.locator('.sidebarEditorItem[data-link="groups"]')).toBeHidden();
    await expect(section("assets").locator(".sidebarEditorSectionCount")).toHaveText("7");
    await section("assets").getByRole("button", { name: "Show this section's links" }).click();
    await expect(page.locator('.sidebarEditorItem[data-link="groups"]')).toBeVisible();
    await expect(page.locator('.sidebarEditorItem[data-link="dashboard"]')).toBeHidden();

    // A link moved past the end of its section opens the one it went to
    await page.getByRole("button", { name: "Move Barcode Scanner down" }).click();
    await expect(section("business").locator(".sidebarEditorItem").first()).toHaveAttribute("data-link", "barcode");
    await expect(page.locator('.sidebarEditorItem[data-link="clients"]')).toBeVisible();
    await expect(page.locator('.sidebarEditorItem[data-link="groups"]')).toBeHidden();

    // What is hidden and the other choices are under their headings
    await page.getByRole("button", { name: "Hide Clients" }).click();
    await expect(page.locator("#sidebarEditorHidden")).toBeHidden();
    await page.getByRole("button", { name: "Hidden (1)" }).click();
    await expect(page.locator('#sidebarEditorHidden [data-link="clients"]')).toBeVisible();
    await expect(page.locator("#sidebarEditorProjectsLimit")).toBeHidden();
    await page.getByRole("button", { name: "List of projects" }).click();
    await page.locator("#sidebarEditorProjectsLimit").fill("5");

    await saveAndWaitForReload(page);
    const saved = (await asA.api("/api/account/sidebarLayout.php")).json.response.layout;
    expect(saved.hidden).toEqual(["clients"]);
    expect(saved.sections.find((item: Section) => item.id === "business").items[0]).toEqual({ link: "barcode" });
    expect(saved.projects.limit).toBe(5);
  });

  test("a sidebar to start from fills the editor, keeps links of one's own, and is saved only by Save", async ({ page, asA, tenants: { a, password } }) => {
    await save(asA, [{ id: "main", name: null, items: [...links("dashboard"), { custom: { name: "Rigging wiki", url: "https://example.com/wiki" } }] }], hideRest("dashboard"));
    await open(page, a.users.full.email, password);
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    await page.locator("#sidebarEditorPreset").selectOption({ label: "Warehouse" });
    await expect(page.locator(".sidebarEditorSectionName")).toHaveCount(4);
    expect(await page.locator(".sidebarEditorSectionName").evaluateAll((inputs) => inputs.map((input) => (input as HTMLInputElement).value))).toEqual(["", "KIT", "PROJECTS", "HELP"]);
    await expect(page.locator('#sidebarEditorSections .sidebarEditorItem[data-custom="1"]')).toContainText("Rigging wiki");
    await expect(page.locator('#sidebarEditorHidden [data-link="clients"]')).toBeVisible();
    await expect(page.locator("#sidebarEditorProjectsLimit")).toHaveValue("10");
    await expect(page.locator("#sidebarEditorPreset")).toHaveValue("");
    expect((await asA.api("/api/account/sidebarLayout.php")).json.response.layout.sections, "not saved yet").toHaveLength(1);

    await saveAndWaitForReload(page);
    expect((await shown(page)).slice(0, 6)).toEqual(["Dashboard", "Calendar", "Rigging wiki", "KIT", "Barcode Scanner", "Assets"]);
    const saved = (await asA.api("/api/account/sidebarLayout.php")).json.response.layout;
    expect(saved.bottomBar).toEqual(["dashboard", "barcode", "assets", "maintenance"]);
    expect(saved.hidden).toContain("clients");
  });

  test("the limited user edits only what they may see, and keeps the places of what they may not", async ({ page, asLimitedA, tenants: { a, password } }) => {
    await open(page, a.users.limited.email, password);
    await page.getByRole("button", { name: "Edit sidebar" }).click();
    await expect(page.locator('.sidebarEditorItem[data-link="clients"]')).toBeVisible();
    await expect(page.locator('.sidebarEditorItem[data-link="stats"]')).toBeHidden();
    await expect(page.locator("#sidebarEditorDefault")).toHaveCount(0);
    await expect(page.locator('.sidebarEditorBottomBar >> nth=0').locator('option[value="stats"]')).toHaveCount(0);
    await page.getByRole("button", { name: "Hide Groups" }).click();
    await saveAndWaitForReload(page);
    const saved = (await asLimitedA.api("/api/account/sidebarLayout.php")).json.response.layout;
    expect(saved.hidden).toEqual(["groups"]);
    expect(saved.sections.find((section: Section) => section.id === "business").items).toContainEqual({ link: "stats" });
  });
});
