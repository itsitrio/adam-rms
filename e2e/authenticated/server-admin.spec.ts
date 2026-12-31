import { test, expect, dbQuery, formData, mentions, newSession, seedTenants, succeeded, type Result, type Session } from "../tenants";
import { BASE_URL, TEST_USER } from "../env";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";

/**
 * Server permissions: a business admin (A's full-access user, whose only server permission is USE-DEV) is refused
 * everything that needs a server permission, and the seeded super admin can do it.
 */

let admin: Session;
test.beforeAll(async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  admin = await newSession(request, TEST_USER.email, TEST_USER.password);
});
test.afterEach(() => {
  seedTenants();
});

const NOT_FOUND = "Oops! Page not found.";
const pages = [
  "server/index.php", "server/analytics/index.php", "server/analytics/pageViews.php", "server/analytics/tables.php", "server/auditLog.php",
  "server/betaFeatures.php", "server/config.php", "server/fileStorage.php", "server/importDocuments.php?id=1", "server/instances.php", "server/permissions.php", "server/users.php",
];
for (const file of pages) {
  test(`${file} is only for server admins`, async ({ asA }) => {
    expect(mentions(await asA.page(`/${file}`), NOT_FOUND)).toBe(true);
    const control = await admin.page(`/${file}`);
    expect(mentions(control, NOT_FOUND), "control: the super admin can").toBe(false);
    expect(control.status).toBe(200);
  });
}

test("server/config.php suggests SMTP as the email provider, and has no telemetry settings", async () => {
  dbQuery("DELETE FROM config WHERE config_key = 'EMAILS_PROVIDER'");
  // A setting left in the database by a version that had telemetry is ignored
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('TELEMETRY_NOTES', 'E2E leftover')");
  const { body } = await admin.page("/server/config.php").finally(() => dbQuery("DELETE FROM config WHERE config_key = 'TELEMETRY_NOTES'"));
  const provider = body.slice(body.indexOf('<select name="EMAILS_PROVIDER"'));
  expect(provider.slice(0, provider.indexOf("</select>"))).toMatch(/<option value="SMTP" selected>/);
  expect(body).not.toMatch(/TELEMETRY|Telemetry/); // Case matters: the storage path may hold the word
});

test("server/auditLog.php filters by user", async ({ tenants: { a } }) => {
  expect((await admin.page(`/server/auditLog.php?userby=${a.users.full.id}&userto=${a.users.full.id}&q=e2e`)).status).toBe(200);
});

test("server/auditLog.php shows 50 events a page, each once, and only as many pages as there are", async ({ tenants: { a } }) => {
  const type = `E2E-PAGING-${Date.now()}`;
  // All in the same second, as when one action logs many events
  dbQuery(
    `INSERT INTO auditLog (auditLog_actionType, auditLog_actionTable, auditLog_timestamp, users_userid)
     WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i + 1 FROM n WHERE i < 120) SELECT ?, 'e2e', '2024-01-01 00:00:00', ? FROM n`,
    [type, a.users.full.id],
  );
  const ids: string[][] = [];
  for (const page of [1, 2, 3]) {
    const { body } = await admin.page(`/server/auditLog.php?q=${type}&page=${page}`);
    ids.push([...body.matchAll(/<td>(\d+)<\/td>\s*<td>E2E-PAGING/g)].map((match) => match[1]));
    const links = [...body.matchAll(/class="page-link"\s+href="[^"]*page=(\d+)/g)].map((match) => Number(match[1]));
    expect(Math.max(...links), `the last page linked from page ${page}`).toBe(3);
  }
  expect(ids.map((page) => page.length)).toEqual([50, 50, 20]);
  expect(new Set(ids.flat()).size).toBe(120);
  const total = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM auditLog")[0].n;
  const heading = (await admin.page("/server/auditLog.php")).body.match(/([\d,]+) Audit Log Events/)![1];
  expect(Number(heading.replace(/,/g, "")), "the heading counts events, not pages").toBeGreaterThanOrEqual(total);
});

test("api/server/users.php lists users for server admins only", async ({ asA, tenants: { a } }) => {
  const refused = await asA.api("/api/server/users.php", { search: { value: a.users.full.email } });
  expect(refused.status).toBe(403);
  expect(mentions(refused, a.users.full.email)).toBe(false);
  const listed = await admin.api("/api/server/users.php", { search: { value: a.users.full.email } });
  expect(mentions(listed, a.users.full.email)).toBe(true);
});

test("a server position has no dates: it's listed and gives its permissions from when it's added until it's removed", async ({ asLimitedA, tenants: { a } }) => {
  const target = a.users.limited.id;
  const position = () => dbQuery<{ userPositions_id: number }>("SELECT userPositions_id FROM userPositions WHERE users_userid = ? AND positions_id = 1", [target])[0];
  try {
    const added = await admin.api("/api/account/permissions.php", { action: "EDIT", users_userid: target, userPositions_id: "new", positions_id: 1, userPositions_show: 0 });
    expect(succeeded(added), added.body.slice(0, 300)).toBe(true);
    expect((await asLimitedA.api("/api/server/users.php", { search: { value: a.users.full.email } })).status).not.toBe(403);
    // The server users list shows it among the user's positions
    const listed = await admin.api("/api/server/users.php", { search: { value: a.users.limited.email } });
    expect(listed.body).toContain("Super-admin");
    // The user page has no date boxes for it
    expect((await admin.page(`/user.php?id=${target}`)).body).not.toContain("positionEnd");

    expect(succeeded(await admin.api("/api/account/permissions.php", { action: "DELETE", users_userid: target, userPositions_id: position().userPositions_id }))).toBe(true);
    expect((await asLimitedA.api("/api/server/users.php", { search: { value: a.users.full.email } })).status).toBe(403);
  } finally {
    dbQuery("DELETE FROM userPositions WHERE users_userid = ? AND positions_id = 1", [target]);
  }
});

test("account endpoints that need a server permission refuse a business admin", async ({ asA, tenants: { a, b } }) => {
  const target = b.users.limited.id;
  const user = () => dbQuery("SELECT users_suspended, users_deleted, users_thumbnail, users_notificationSettings FROM users WHERE users_userid = ?", [target])[0];
  const positions = () => dbQuery("SELECT * FROM userPositions WHERE users_userid = ? ORDER BY userPositions_id", [target]);
  const tokens = () => dbQuery("SELECT authTokens_id, authTokens_valid FROM authTokens WHERE users_userid = ? ORDER BY authTokens_id", [target]);
  const before = { user: user(), positions: positions(), tokens: tokens() };

  await asA.api("/api/account/suspend.php", { userid: target, suspendval: 1 });
  await asA.api("/api/account/softDelete.php", { users_userid: target });
  await asA.api("/api/account/destroyTokens.php", { userid: target });
  await asA.api("/api/account/permissions.php", { action: "EDIT", users_userid: target, userPositions_id: "new", positions_id: 1, userPositions_show: 1 });
  // These two change the caller's own account instead when they may not change another's
  await asA.api("/api/account/thumbnail.php", { users_userid: target, thumbnail: 123456 });
  await asA.api("/api/account/notifications.php", { users_userid: target, settings: { e2e: true } });
  expect({ user: user(), positions: positions(), tokens: tokens() }).toEqual(before);

  const viewAs = await asA.api("/api/account/viewSiteAs.php", { userid: target });
  expect(viewAs.body).toContain("Sorry - you can't access this page");
  const emails = await asA.api("/api/account/emailViewer.php", { email: "1" });
  expect(emails.body).toContain("Sorry you don't have access to this");
  expect(dbQuery("SELECT users_thumbnail FROM users WHERE users_userid = ?", [a.users.full.id])[0].users_thumbnail).toBe(123456);
});

test("a server admin can suspend, delete and change another user's settings", async ({ tenants: { b } }) => {
  // Not one of A's users: this ends all the user's logins, and asA and asLimitedA are shared with the specs that run later
  const target = b.users.limited.id;
  const user = () => dbQuery<Record<string, any>>("SELECT users_suspended, users_deleted, users_thumbnail, users_notificationSettings FROM users WHERE users_userid = ?", [target])[0];
  expect((await admin.api("/api/account/suspend.php", { userid: target, suspendval: 1 })).body).toBe("1");
  expect(user().users_suspended).toBe(1);
  expect((await admin.api("/api/account/destroyTokens.php", { userid: target })).body).toBe("1");
  expect(succeeded(await admin.api("/api/account/thumbnail.php", { users_userid: target, thumbnail: 123456 }))).toBe(true);
  expect(succeeded(await admin.api("/api/account/notifications.php", { users_userid: target, settings: { e2e: "1" } }))).toBe(true);
  expect(succeeded(await admin.api("/api/account/softDelete.php", { users_userid: target }))).toBe(true);
  expect(user()).toMatchObject({ users_deleted: 1, users_thumbnail: 123456, users_notificationSettings: JSON.stringify({ e2e: "1" }) });

  const added = await admin.api("/api/account/permissions.php", { action: "EDIT", users_userid: target, userPositions_id: "new", positions_id: 1, userPositions_show: 1 });
  expect(succeeded(added), added.body.slice(0, 300)).toBe(true);
  const [position] = dbQuery<{ userPositions_id: number }>("SELECT userPositions_id FROM userPositions WHERE users_userid = ? AND positions_id = 1", [target]);
  expect(succeeded(await admin.api("/api/account/permissions.php", { action: "DELETE", users_userid: target, userPositions_id: position.userPositions_id }))).toBe(true);
  expect(dbQuery("SELECT userPositions_id FROM userPositions WHERE userPositions_id = ?", [position.userPositions_id])).toHaveLength(0);

  const emails = await admin.api("/api/account/emailViewer.php", {});
  expect(emails.body).toContain("Nothing to see here!");
});

test("a server admin can view the site as another user, and go back", async ({ playwright, tenants: { a } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const session = await newSession(request, TEST_USER.email, TEST_USER.password);
  await session.request.post("/api/account/viewSiteAs.php", { form: { userid: a.users.limited.id }, maxRedirects: 0 });
  // user.php with no ID shows the logged-in user's own account
  expect(mentions(await session.page("/user.php"), a.users.limited.email)).toBe(true);
  await session.request.get("/api/account/viewSiteAs_terminate.php", { maxRedirects: 0 });
  const back = await session.page("/user.php");
  expect(mentions(back, TEST_USER.email)).toBe(true);
  expect(mentions(back, a.users.limited.email)).toBe(false);
  await request.dispose();
});

test("api/account/emailViewer.php only takes a list of email IDs", async () => {
  // This would error if it reached the database as SQL
  const response = await admin.api("/api/account/emailViewer.php", { email: "(SELECT 1 FROM e2e_no_such_table)" });
  expect(response.body).toBe("E-Mail not found");
});

test("api/account/viewSiteAs_terminate.php does nothing for someone not viewing as another user", async ({ asA }) => {
  expect((await asA.api("/api/account/viewSiteAs_terminate.php")).body).toBe("404");
});

test("api/permissions/permissionsEditor.php edits server positions for server admins only", async ({ asA }) => {
  const [group] = dbQuery<{ positionsGroups_id: number }>("SELECT positionsGroups_id FROM positionsGroups WHERE positionsGroups_name = 'E2E dev site access'");
  const actions = () => dbQuery<{ positionsGroups_actions: string }>("SELECT positionsGroups_actions FROM positionsGroups WHERE positionsGroups_id = ?", [group.positionsGroups_id])[0].positionsGroups_actions.split(",");
  expect((await asA.api("/api/permissions/permissionsEditor.php", { position: group.positionsGroups_id, addpermission: "USERS:VIEW" })).body).toBe("404");
  expect(actions()).not.toContain("USERS:VIEW");
  expect((await admin.api("/api/permissions/permissionsEditor.php", { position: group.positionsGroups_id, addpermission: "USERS:VIEW" })).body).toBe("1");
  expect(actions()).toContain("USERS:VIEW");
});

test("businesses are edited and deleted by server admins only", async ({ asA, tenants: { a } }) => {
  // Anyone can make a business while NEW_INSTANCE_ENABLED is on (the default); the super admin makes this one
  const name = `E2E server admin business ${Date.now()}`;
  const created = await admin.api("/api/instances/new.php", { instances_name: name, role: "e2e" });
  expect(succeeded(created), created.body.slice(0, 300)).toBe(true);
  const [{ instances_id }] = dbQuery<{ instances_id: number }>("SELECT instances_id FROM instances WHERE instances_name = ?", [name]);
  try {
    const state = () => dbQuery<Record<string, any>>("SELECT instances_name, instances_deleted FROM instances WHERE instances_id = ?", [instances_id])[0];
    await asA.api("/api/instances/editInstanceServerAdmin.php", { formData: formData({ instances_id, instances_name: `${name} renamed` }) });
    await asA.api("/api/instances/delete.php", { instances_id });
    expect(state()).toEqual({ instances_name: name, instances_deleted: 0 });

    expect(succeeded(await admin.api("/api/instances/editInstanceServerAdmin.php", { formData: formData({ instances_id, instances_name: `${name} renamed` }) }))).toBe(true);
    expect(succeeded(await admin.api("/api/instances/delete.php", { instances_id }))).toBe(true);
    expect(state()).toEqual({ instances_name: `${name} renamed`, instances_deleted: 1 });
    await asA.api("/api/instances/unDelete.php", { instances_id });
    await asA.api("/api/instances/permanentlyDelete.php", { instances_id });
    expect(state()).toEqual({ instances_name: `${name} renamed`, instances_deleted: 1 });
    expect(succeeded(await admin.api("/api/instances/unDelete.php", { instances_id }))).toBe(true);
    expect(state().instances_deleted).toBe(0);
    // Only a deleted business can be permanently deleted
    expect(succeeded(await admin.api("/api/instances/permanentlyDelete.php", { instances_id }))).toBe(false);
    await admin.api("/api/instances/delete.php", { instances_id });
    expect(succeeded(await admin.api("/api/instances/permanentlyDelete.php", { instances_id }))).toBe(true);
    expect(state()).toBeUndefined();
    expect(dbQuery("SELECT instances_id FROM instances WHERE instances_name = ?", [name])).toHaveLength(0);
  } finally {
    // The super admin's membership of the business they made
    dbQuery("UPDATE userInstances SET userInstances_deleted = 1 WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [instances_id]);
    dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [instances_id]);
  }
  expect(mentions(await asA.api("/api/instances/list.php"), `${a.marker} Ltd`)).toBe(true);
});

test("a server admin suspends a business and enables it again", async ({ asA, tenants: { a } }) => {
  const state = () => dbQuery("SELECT instances_suspended, instances_suspendedReason FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  const suspend = { instances_id: a.instanceId, instances_suspended: 1, instances_suspendedReason: "whilst the committee reviews it." };
  await asA.api("/api/instances/editInstanceServerAdmin.php", { formData: formData(suspend) });
  expect(state(), "a business admin can't").toEqual({ instances_suspended: 0, instances_suspendedReason: null });
  try {
    expect(succeeded(await admin.api("/api/instances/editInstanceServerAdmin.php", { formData: formData(suspend) }))).toBe(true);
    const page = await asA.page("/index.php");
    expect(page.body).toContain(`${a.marker} Ltd is suspended`);
    expect(page.body).toContain("whilst the committee reviews it.");
    expect((await asA.api("/api/projects/list.php")).json).toMatchObject({ result: false, error: { code: "INSTANCE-SUSPENDED" } });
    expect(mentions(await admin.page("/server/instances.php"), "SUSPENDED</span>")).toBe(true);
    // Its users can't lift the suspension themselves
    await asA.api("/api/instances/editInstanceServerAdmin.php", { formData: formData({ instances_id: a.instanceId, instances_suspended: 0 }) });
    expect(state().instances_suspended).toBe(1);

    expect(succeeded(await admin.api("/api/instances/editInstanceServerAdmin.php", { formData: formData({ instances_id: a.instanceId, instances_suspended: 0, instances_suspendedReason: "" }) }))).toBe(true);
    expect(mentions(await asA.page("/index.php"), "is suspended")).toBe(false);
    expect(succeeded(await asA.api("/api/projects/list.php"))).toBe(true);
  } finally {
    dbQuery("UPDATE instances SET instances_suspended = 0, instances_suspendedReason = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("api/instances/editInstanceServerAdmin.php only changes the fields the businesses page edits", async ({ tenants: { a } }) => {
  // A form left open across the upgrade that dropped the plan columns still posts them
  const posted = { instances_id: a.instanceId, instances_serverNotes: "e2e note", instances_planName: "Pro", instances_billingUser: 1, instances_deleted: 1 };
  try {
    expect(succeeded(await admin.api("/api/instances/editInstanceServerAdmin.php", { formData: formData(posted) }))).toBe(true);
    expect(dbQuery("SELECT instances_serverNotes, instances_deleted FROM instances WHERE instances_id = ?", [a.instanceId])).toEqual([{ instances_serverNotes: "e2e note", instances_deleted: 0 }]);
  } finally {
    dbQuery("UPDATE instances SET instances_serverNotes = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("new businesses wait for a server admin's approval when NEW_INSTANCE_SUSPENDED is on", async () => {
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('NEW_INSTANCE_SUSPENDED', 'Suspended'), ('NEW_INSTANCE_SUSPENDED_REASON', 'until e2e has approved it.')");
  const name = `E2E approval business ${Date.now()}`;
  try {
    expect(succeeded(await admin.api("/api/instances/new.php", { instances_name: name, role: "e2e" }))).toBe(true);
    const [created] = dbQuery<{ instances_id: number; instances_suspended: number; instances_suspendedReason: string }>("SELECT instances_id, instances_suspended, instances_suspendedReason FROM instances WHERE instances_name = ?", [name]);
    expect(created).toMatchObject({ instances_suspended: 1, instances_suspendedReason: "until e2e has approved it." });
    expect(succeeded(await admin.api("/api/instances/editInstanceServerAdmin.php", { formData: formData({ instances_id: created.instances_id, instances_suspended: 0 }) }))).toBe(true);
    expect(dbQuery("SELECT instances_suspended FROM instances WHERE instances_id = ?", [created.instances_id])).toEqual([{ instances_suspended: 0 }]);
  } finally {
    dbQuery("DELETE FROM config WHERE config_key IN ('NEW_INSTANCE_SUSPENDED', 'NEW_INSTANCE_SUSPENDED_REASON')");
    dbQuery("UPDATE userInstances SET userInstances_deleted = 1 WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id IN (SELECT instances_id FROM instances WHERE instances_name = ?))", [name]);
    dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_name = ?", [name]);
  }
});

test("a business can only be made with a real currency", async () => {
  const name = `E2E currency business ${Date.now()}`;
  const bad = await admin.api("/api/instances/new.php", { instances_name: `${name} bad`, role: "e2e", instances_config_currency: "NOTACURRENCY" });
  expect(bad.json).toMatchObject({ result: false });
  expect(dbQuery("SELECT instances_id FROM instances WHERE instances_name = ?", [`${name} bad`])).toHaveLength(0);

  expect(succeeded(await admin.api("/api/instances/new.php", { instances_name: name, role: "e2e", instances_config_currency: "EUR" }))).toBe(true);
  const [{ instances_id, currency }] = dbQuery<{ instances_id: number; currency: string }>(
    "SELECT instances_id, instances_config_currency currency FROM instances WHERE instances_name = ?", [name],
  );
  expect(currency).toBe("EUR");
  dbQuery("UPDATE userInstances SET userInstances_deleted = 1 WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [instances_id]);
  dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [instances_id]);
});

/*
 * The server admin pages are behind one sidebar link and share a menu down their left (serverMenu() in
 * src/common/libs/bCMS/bCMS.php), which lists only the sections the user's server permissions let them open.
 */
// Every section of the server admin menu, as the super admin sees it: [name, page]
const sections: [string, string][] = [
  ["Configuration", "/server/config.php"],
  ["Branding", "/server/branding.php"],
  ["File storage", "/server/fileStorage.php"],
  ["Stored files", "/server/files.php"],
  ["Beta features", "/server/betaFeatures.php"],
  ["Businesses", "/server/instances.php"],
  ["Users", "/server/users.php"],
  ["Permissions", "/server/permissions.php"],
  ["Audit log", "/server/auditLog.php"],
  ["Page views", "/server/analytics/pageViews.php"],
  ["Database tables", "/server/analytics/tables.php"],
];
const decode = (html: string) => html.replace(/&amp;/g, "&").trim();
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, "");
/** The links under the sidebar's SERVER ADMIN heading: [text, href, lit] */
function serverSidebar(page: Result) {
  const start = page.body.indexOf('<li class="nav-header">SERVER ADMIN</li>');
  if (start === -1) return null;
  const menu = page.body.slice(start, page.body.indexOf("</ul>", start));
  return [...menu.matchAll(/<a href="([^"]*)" class="nav-link( active)?"[^>]*>\s*<i[^>]*><\/i>\s*<p>([^<]+)<\/p>/g)].map((link) => [decode(link[3]), path(link[1]), !!link[2]]);
}
/** The server admin menu a page shows: the sections it lists, and the one it marks as being viewed */
function serverMenu(page: Result) {
  const start = page.body.indexOf('<nav class="card mr-xl-3" id="settingsMenu" aria-label="Server admin">');
  if (start === -1) return null;
  const menu = page.body.slice(start, page.body.indexOf("</nav>", start));
  const links = [...menu.matchAll(/<a class="nav-link py-1( active)?" href="([^"]*)"><i[^>]*><\/i>([^<]+)<\/a>/g)];
  return {
    names: links.map((link) => decode(link[3])),
    viewing: links.filter((link) => link[1]).map((link) => decode(link[3])),
    groups: [...menu.matchAll(/settingsMenuGroupName[^>]*>([^<]+)</g)].map((group) => decode(group[1])),
    options: [...menu.matchAll(/<option value="[^"]+"\s*(?:selected)?\s*>([^<]+)</g)].map((option) => decode(option[1])),
    serverWide: menu.includes('id="serverWideNote"'),
  };
}
const redirect = async (session: Session, url: string) => {
  const response = await session.request.get(url, { maxRedirects: 0 });
  expect(response.status(), url).toBe(302);
  return path(response.headers()["location"]);
};

test("the server admin pages are behind one sidebar link, and each shows the server menu with itself marked", async ({ asA }) => {
  // The first page after logging in may pick a business for the super admin and send them elsewhere
  await admin.page("/");
  expect(await redirect(admin, "/server/")).toBe("/server/config.php");
  expect(await redirect(admin, "/server/analytics/"), "the old analytics page opens its first page").toBe("/server/analytics/pageViews.php");
  for (const [name, url] of sections) {
    const page = await admin.page(url);
    expect(serverSidebar(page), url).toEqual([["Server admin", "/server/", true]]);
    const menu = serverMenu(page);
    expect(menu, `${url} has the server menu`).not.toBeNull();
    expect(menu!.names, url).toEqual(sections.map(([section]) => section));
    expect(menu!.options, `${url} drop-down`).toEqual(menu!.names);
    expect(menu!.groups, url).toEqual(["Server", "People", "Activity"]);
    expect(menu!.viewing, url).toEqual([name]);
    expect(menu!.serverWide, `${url} says once, quietly, that it is server-wide`).toBe(true);
    expect(page.body, `${url} has no banner of its own`).not.toContain("Server-Wide Configuration");
  }
  // A business admin with no server permission sees no SERVER ADMIN heading, and no server menu on a business page
  const dashboard = await asA.page("/");
  expect(serverSidebar(dashboard)).toBeNull();
  expect(dashboard.body).not.toContain('id="serverAdminLink"');
  expect(serverMenu(await asA.page("/instances/settings.php"))).toBeNull();
});

test("a user with one server permission is offered only that section", async ({ asA }) => {
  // Every tenant user is in the E2E dev site access group (seedTenants() puts it back after the test)
  dbQuery("UPDATE positionsGroups SET positionsGroups_actions = 'USE-DEV,INSTANCES:VIEW' WHERE positionsGroups_name = 'E2E dev site access'");
  expect(await redirect(asA, "/server/")).toBe("/server/instances.php");
  const page = await asA.page("/server/instances.php");
  expect(serverSidebar(page)).toEqual([["Server admin", "/server/", true]]);
  expect(serverMenu(page)).toMatchObject({ names: ["Businesses"], groups: ["Server"], viewing: ["Businesses"] });
  expect(serverSidebar(await asA.page("/")), "the link isn't lit away from the server pages").toEqual([["Server admin", "/server/", false]]);
  expect(mentions(await asA.page("/server/config.php"), NOT_FOUND)).toBe(true);
  // Nor is anything offered that they may not do to a business
  for (const action of ["Log in as admin", "More actions", "deleteInstanceButton", "Old documents"]) expect(page.body, action).not.toContain(action);
});

test.describe("the configuration page", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser }) => {
    state = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  });
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
  });
  const stored = (key: string) => dbQuery<{ config_value: string | null }>("SELECT config_value FROM config WHERE config_key = ?", [key])[0];

  test("has a tab per group, saves every tab with one Save, and shows a problem on a hidden tab", async ({ page }) => {
    const tabs = page.locator("#configTabs a[data-toggle='tab']");
    const active = page.locator("#configTabs a.active");
    // A link to a tab opens it
    await page.goto("/server/config.php#businesses");
    await expect(active).toHaveText("Businesses");
    await expect(tabs).toHaveText(["General", "Email", "File Storage", "Authentication", "Security & Login", "Businesses", "Customisation", "Error Handling"]);
    for (const [tab, field] of [["general", "ROOTURL"], ["email", "EMAILS_FROMEMAIL"], ["file-storage", "AWS_S3_BUCKET"], ["authentication", "AUTH_PROVIDERS_GOOGLE_KEYS_ID"],
      ["security-login", "AUTH_SIGNUP_ENABLED"], ["businesses", "NEW_INSTANCE_ENABLED"], ["customisation", "LINKS_SUPPORTURL"], ["error-handling", "ERRORS_PROVIDERS_SENTRY"]]) {
      await expect(page.locator(`#${tab} [name="${field}"]`), `${field} is on ${tab}`).toHaveCount(1);
    }
    await expect(page.locator("#configForm input[type='submit']")).toHaveCount(1);
    await expect(page.locator("#configForm [name='changingConfigUsingConfigFormTwig']")).toHaveValue("true");

    // An invalid field on a hidden tab: Save shows its tab, and the browser says what is wrong instead of doing nothing
    await tabs.filter({ hasText: "General" }).click();
    await expect(page).toHaveURL(/#general$/);
    await page.locator("[name='LINKS_USERGUIDEURL']").evaluate((input: HTMLInputElement) => { input.value = "not a web address"; });
    await page.locator("#configForm input[type='submit']").click();
    await expect(active).toHaveText("Customisation");
    await expect(page.locator("[name='LINKS_USERGUIDEURL']")).toBeFocused();
    await expect(page).toHaveURL(/\/server\/config\.php#customisation$/);

    // One Save sends every tab: a field on another tab than the one shown is stored, and the page comes back on its tab
    const before = stored("NEW_INSTANCE_SUSPENDED_REASON");
    const notes = `E2E reason ${Date.now()}`;
    try {
      await page.reload();
      await tabs.filter({ hasText: "Businesses" }).click();
      await page.locator("[name='NEW_INSTANCE_SUSPENDED_REASON']").fill(notes);
      await tabs.filter({ hasText: "Email" }).click();
      await Promise.all([page.waitForNavigation(), page.locator("#configForm input[type='submit']").click()]);
      await expect(page).toHaveURL(/\/server\/config\.php\?#email$/);
      expect(stored("NEW_INSTANCE_SUSPENDED_REASON")?.config_value).toBe(notes);
      expect(stored("ROOTURL")?.config_value, "the other tabs' settings are sent unchanged").toBe(BASE_URL);
      await expect(active).toHaveText("Email");
      await expect(page.locator("[name='NEW_INSTANCE_SUSPENDED_REASON']")).toHaveValue(notes);

      // A setting the server refuses: the page opens on its tab, marks the tabs with a problem, and saves nothing
      await page.locator("[name='NEW_INSTANCE_SUSPENDED_REASON']").evaluate((input: HTMLInputElement) => { input.value = "E2E not saved"; });
      await page.locator("[name='CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN']").evaluate((input: HTMLInputElement) => { input.value = "not a domain"; });
      await Promise.all([page.waitForNavigation(), page.locator("#configForm input[type='submit']").click()]);
      await expect(page.getByText("Could not save")).toBeVisible();
      await expect(active).toHaveText("File Storage");
      await expect(page.locator("#configTabs .configTabError")).toHaveCount(1);
      await expect(page.locator("#file-storage .configFieldError")).toHaveText("Please enter a valid URL including http:// or https://");
      expect(stored("NEW_INSTANCE_SUSPENDED_REASON")?.config_value).toBe(notes);
    } finally {
      if (before) dbQuery("UPDATE config SET config_value = ? WHERE config_key = 'NEW_INSTANCE_SUSPENDED_REASON'", [before.config_value]);
      else dbQuery("DELETE FROM config WHERE config_key = 'NEW_INSTANCE_SUSPENDED_REASON'");
    }
  });

  test("server/users.php says so when the list of users is refused, instead of failing in the browser", async ({ page }) => {
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    // As when the session ends while the page is open: the API answers with a refusal, not a page of users
    await page.route("**/api/server/users.php", (route) => route.fulfill({ contentType: "application/json", body: JSON.stringify({ result: false, error: { message: "AUTH FAIL - No token found" } }) }));
    await page.goto("/server/users.php");
    await expect(page.locator(".bootbox")).toContainText("Could not load the users: AUTH FAIL - No token found");
    await expect(page.locator("#emailCaution")).toBeVisible();
    expect(errors).toEqual([]);
  });

  test("server/instances.php edits a business in its modal on a phone", async ({ page, tenants: { a } }) => {
    // The modal was written in the businesses table's row, inside .table-responsive, where iOS Safari drew it beneath
    // its backdrop, so nothing in it could be tapped. It's written after the table now.
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/server/instances.php");
    const modal = page.locator(`#editModal${a.instanceId}`);
    expect(await modal.evaluate((m) => !!m.closest(".table-responsive"))).toBe(false);
    const row = page.locator("tbody tr", { has: page.locator(`[data-target="#editModal${a.instanceId}"]`) });
    await row.getByRole("button", { name: "More actions" }).click();
    await row.getByRole("button", { name: "Settings" }).click();
    await expect(modal).toBeVisible();
    const stored = () => dbQuery<{ instances_serverNotes: string | null }>("SELECT instances_serverNotes FROM instances WHERE instances_id = ?", [a.instanceId])[0].instances_serverNotes;
    const before = stored();
    const notes = `E2E notes from a phone ${Date.now()}`;
    try {
      await modal.locator("[name='instances_serverNotes']").fill(notes);
      await Promise.all([page.waitForNavigation(), modal.getByRole("button", { name: "Save" }).click()]);
      expect(stored()).toBe(notes);
    } finally {
      dbQuery("UPDATE instances SET instances_serverNotes = ? WHERE instances_id = ?", [before, a.instanceId]);
    }
  });

  test("server/instances.php keeps a business's actions on one line, with the rest in a menu", async ({ page, tenants: { b } }) => {
    const deleted = () => dbQuery<{ instances_deleted: number }>("SELECT instances_deleted FROM instances WHERE instances_id = ?", [b.instanceId])[0].instances_deleted;
    const row = page.locator("tbody tr", { has: page.locator(`[data-target="#editModal${b.instanceId}"]`) });
    const more = row.getByRole("button", { name: "More actions" });
    const menu = row.locator(".dropdown-menu");
    const items = async () => (await menu.locator(".dropdown-item").allTextContents()).map((text) => text.trim());
    /** Opens the menu, and checks that the end of the table doesn't cut any of it off */
    const openMenu = async () => {
      await more.click();
      await expect(menu).toBeVisible();
      for (const item of await menu.locator(".dropdown-item").all()) await item.click({ trial: true });
    };
    const height = async (name: string) => (await row.getByText(name, { exact: true }).boundingBox())!.height;
    try {
      await page.goto(`/server/instances.php?q=${encodeURIComponent(b.marker)}`);
      await expect(row.getByRole("link", { name: "Log in as admin" })).toHaveAttribute("href", new RegExp(`/\\?i=${b.instanceId}$`));
      expect(await height("Log in as admin")).toBeLessThan(40);
      await openMenu();
      expect(await items()).toEqual(["Settings", "Old documents", "Delete"]);
      await menu.getByRole("button", { name: "Delete" }).click();
      await Promise.all([page.waitForNavigation(), page.locator(".bootbox").getByRole("button", { name: "Yes" }).click()]);
      expect(deleted()).toBe(1);

      await expect(row.getByRole("link", { name: "Log in as admin" })).toHaveCount(0);
      expect(await height("Restore")).toBeLessThan(40);
      await openMenu();
      expect(await items()).toEqual(["Settings", "Delete permanently"]);
      await menu.getByRole("button", { name: "Delete permanently" }).click();
      await page.locator(".bootbox").getByRole("button", { name: "No" }).click();
      await expect(page.locator(".bootbox")).toHaveCount(0);
      await Promise.all([page.waitForNavigation(), row.getByRole("button", { name: "Restore" }).click()]);
      expect(deleted()).toBe(0);
    } finally {
      dbQuery("UPDATE instances SET instances_deleted = 0 WHERE instances_id = ?", [b.instanceId]);
    }
  });
});

test("USERS:EDIT can't change the details of a user with server permissions the editor lacks", async ({ asA, tenants: { a, b } }) => {
  // A's full-access user gets USERS:EDIT on top of USE-DEV (seedTenants puts this back afterwards)
  dbQuery("UPDATE userPositions SET userPositions_extraPermissions = 'USERS:EDIT' WHERE users_userid = ?", [a.users.full.id]);
  const details = (id: number) => dbQuery<Record<string, any>>("SELECT users_email, users_username, users_name1 FROM users WHERE users_userid = ?", [id])[0];
  const [superAdmin] = dbQuery<{ users_userid: number }>("SELECT users_userid FROM users WHERE users_email = ?", [TEST_USER.email]);
  const before = details(superAdmin.users_userid);
  try {
    // Changing the super admin's email would let the editor reset their password and log in as them
    const refused = await asA.api("/api/account/basicDetails.php", {
      formData: formData({ users_userid: superAdmin.users_userid, users_email: "e2e-takeover@example.com", users_username: before.users_username, users_name1: "E2E takeover" }),
    });
    expect(refused.json).toMatchObject({ result: false });
    expect(details(superAdmin.users_userid)).toEqual(before);
  } finally {
    dbQuery("UPDATE users SET users_email = ?, users_name1 = ? WHERE users_userid = ?", [before.users_email, before.users_name1, superAdmin.users_userid]);
  }

  // A user with no server permissions the editor lacks (B's limited user only has USE-DEV) can still be edited
  const target = details(b.users.limited.id);
  const edited = await asA.api("/api/account/basicDetails.php", {
    formData: formData({ users_userid: b.users.limited.id, users_email: target.users_email, users_username: target.users_username, users_name1: "E2E edited" }),
  });
  expect(succeeded(edited), edited.body.slice(0, 300)).toBe(true);
  expect(details(b.users.limited.id).users_name1).toBe("E2E edited");

  // And the super admin can still edit them
  const byAdmin = await admin.api("/api/account/basicDetails.php", {
    formData: formData({ users_userid: a.users.full.id, users_email: a.users.full.email, users_username: details(a.users.full.id).users_username, users_name1: "E2E by admin" }),
  });
  expect(succeeded(byAdmin), byAdmin.body.slice(0, 300)).toBe(true);
  expect(details(a.users.full.id).users_name1).toBe("E2E by admin");
});
