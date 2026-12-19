import { BASE_URL, TEST_USER } from "../env";
import { expect, newSession, type Result, test } from "../tenants";

/** A user's profile page (user.php), as seen by another member of their business */

test("Projects Managed lists the sub-projects a user manages, not just whole projects", async ({ asA, tenants: { a } }) => {
  const create = async (name: string, managerId: number, parent?: number) => {
    const created = await asA.api("/api/projects/new.php", {
      instances_id: a.instanceId, projects_name: name, projects_manager: managerId, projectsType_id: a.projectTypeId,
      ...(parent ? { projects_parent_project_id: parent } : {}),
    });
    expect(created.json, `creating ${name}`).toMatchObject({ result: true });
    return created.json.response.projects_id as number;
  };
  const marker = `e2e managed ${Date.now()}`;
  const parent = await create(`${marker} parent`, a.users.full.id);
  // Someone other than the parent's manager runs this part of the job
  await create(`${marker} sub-project`, a.users.limited.id, parent);

  const page = await asA.page(`/user.php?id=${a.users.limited.id}`);
  expect(page.status).toBe(200);
  // The tab, not the sidebar's project list, which shows sub-projects anyway
  const tab = page.body.slice(page.body.indexOf('id="projects"'));
  expect(tab.slice(0, tab.indexOf("</table>"))).toContain(`${marker} sub-project`);
});

/**
 * The account page's menu, as the page's HTML has it: its groups with their entries ([pane, name]), the entry marked
 * as open, the phone's drop-down, and which pane the page shows as it opens
 */
function accountMenu(page: Result) {
  const start = page.body.indexOf('id="accountMenu"');
  expect(start, `the page has the account menu (it was ${page.status}: ${page.body.replace(/\s+/g, " ").slice(0, 200)})`).toBeGreaterThan(-1);
  const menu = page.body.slice(start, page.body.indexOf("</nav>", start));
  const decode = (html: string) => html.replace(/&amp;/g, "&").trim();
  const link = /<a class="nav-link py-1( active)?" href="#([a-z]+)" data-toggle="tab"><i class="[^"]+ fa-fw mr-2"><\/i>([^<]+)<\/a>/g;
  const groups = menu.split('<div class="settingsMenuGroup">').slice(1).map((group) => ({
    name: decode(/settingsMenuGroupName[^>]*>([^<]+)</.exec(group)![1]),
    entries: [...group.matchAll(link)].map((l) => [l[2], decode(l[3])]),
  }));
  const panes = [...page.body.matchAll(/<div class="([^"]*\btab-pane\b[^"]*)"[^>]*\bid="([a-z]+)"/g)];
  return {
    groups: groups.map((group) => group.name),
    entries: Object.fromEntries(groups.map((group) => [group.name, group.entries.map(([, name]) => name)])),
    panes: groups.flatMap((group) => group.entries.map(([pane]) => pane)),
    marked: [...menu.matchAll(link)].filter((l) => l[1]).map((l) => decode(l[3])),
    options: [...menu.matchAll(/<option value="#([a-z]+)"\s*(selected)?\s*>([^<]+)</g)].map((o) => [o[1], decode(o[3]), o[2] === "selected"] as const),
    open: panes.filter((pane) => /\bactive\b/.test(pane[1])).map((pane) => pane[2]),
    // Every tab link on the page, the menu's and the profile card's crew roles/projects managed counts
    tabLinks: [...page.body.matchAll(/<a [^>]*href="#([a-z]+)"[^>]*data-toggle="tab"/g)].map((l) => l[1]),
  };
}
const ownOnly = ["Sign-in & security", "Personas", "Appearance", "Calendar sync"];

test("your own account page: its menu's groups and entries, and it opens on Profile with the profile picture in it", async ({ asA }) => {
  // (A's full-access user: server-admin.spec.ts ends the limited user's sessions, which may share this worker)
  const page = await asA.page("/user.php");
  expect(page.status).toBe(200);
  const menu = accountMenu(page);
  // Crew roles and projects managed are only there when the user has some, which depends on earlier tests
  expect(menu.groups).toEqual(["My account", "Preferences", "Activity"]);
  expect(menu.entries["My account"]).toEqual(["Profile", "Sign-in & security", "Personas"]);
  expect(menu.entries["Preferences"]).toEqual(["Notifications", "Appearance", "Region", "Calendar sync"]);
  expect(menu.entries["Activity"][0]).toBe("Calendar");
  expect(["Calendar", "Crew roles", "Projects managed"]).toEqual(expect.arrayContaining(menu.entries["Activity"]));
  expect(menu.marked).toEqual(["Profile"]);
  expect(menu.open).toEqual(["account"]);
  // The phone's drop-down offers the same, in the same order, with the open one chosen
  expect(menu.options.map(([pane, name]) => [pane, name])).toEqual(menu.panes.map((pane, i) => [pane, Object.values(menu.entries).flat()[i]]));
  expect(menu.options.filter(([, , selected]) => selected).map(([, name]) => name)).toEqual(["Profile"]);
  // One link per pane in the menu, each for a pane that is there; the profile picture is no longer a tab of its own
  expect(new Set(menu.panes).size).toBe(menu.panes.length);
  for (const pane of menu.panes) expect(page.body, pane).toContain(`id="${pane}"`);
  expect(menu.tabLinks).not.toContain("profilepicture");
  expect(page.body).not.toMatch(/Password &(amp;)? Sign-in|Account Settings|Export Calendar|Profile Picture/);
  // The profile picture is in Profile, after the details form, with its uploader
  const profile = page.body.slice(page.body.indexOf('id="account-form"'), page.body.indexOf('id="notifications"'));
  expect(profile).toContain('id="profilepicture"');
  expect(profile).toContain("Profile picture");
  expect(profile).toContain("account/thumbnail.php");
});

test("someone else's page opens on their calendar and offers none of their own account's sections", async ({ asA, tenants: { a }, playwright }) => {
  // Someone in their business who may see their page
  const viewed = accountMenu(await asA.page(`/user.php?id=${a.users.limited.id}`));
  expect(viewed.groups).toEqual(["Activity"]);
  expect(viewed.entries["Activity"][0]).toBe("Calendar");
  expect(viewed.marked).toEqual(["Calendar"]);
  expect(viewed.open).toEqual(["calendar"]);
  expect(viewed.options.filter(([, , selected]) => selected).map(([, name]) => name)).toEqual(["Calendar"]);

  // A server administrator also gets their profile, notifications and positions, but not what only they may change
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const admin = await newSession(request, TEST_USER.email, TEST_USER.password);
    // A server admin in no business is given one by the first page they open, which sends them to the list of businesses
    await admin.page("/");
    const page = await admin.page(`/user.php?id=${a.users.limited.id}`);
    const menu = accountMenu(page);
    expect(menu.entries["My account"]).toEqual(["Profile"]);
    expect(menu.entries["Preferences"]).toEqual(["Notifications"]);
    expect(menu.entries["Server admin"]).toEqual(["Positions"]);
    expect(menu.groups).toEqual(["My account", "Preferences", "Activity", "Server admin"]);
    expect(menu.marked).toEqual(["Calendar"]);
    expect(menu.open).toEqual(["calendar"]);
    for (const name of ownOnly) expect(Object.values(menu.entries).flat()).not.toContain(name);
    for (const pane of ["passwordsocial", "personas", "theme", "export"]) expect(page.body, pane).not.toContain(`id="${pane}"`);

    // Their own page has the server admin group too
    expect(accountMenu(await admin.page("/user.php")).entries["Server admin"]).toEqual(["Positions"]);
  } finally {
    await request.dispose();
  }
});
