import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, seedTenants, succeeded, test, type Session } from "../tenants";

/**
 * Making and removing a business's roles on the Roles & permissions page (instances/permissions.php): a new role
 * that starts from a template (common/libs/Auth/instanceRoleTemplates.php) or as a copy of another role
 * (api/permissions/newInstancePosition.php), and deleting a role (api/permissions/deleteInstancePosition.php), which
 * moves whoever holds it to another role and refuses to leave the business with nobody who can change its roles.
 * permissions.spec.ts and tenant-isolation.spec.ts have the endpoints' permission and other-business cases.
 */

const NEW = "/api/permissions/newInstancePosition.php";
const DELETE = "/api/permissions/deleteInstancePosition.php";
const TEMPLATES = ["administrator", "project-manager", "warehouse", "crew", "finance", "view-only"];

type Role = { id: number; instance: number; name: string; actions: string | null; deleted: number };
const role = (id: number) =>
  dbQuery<Role>("SELECT instancePositions_id id, instances_id instance, instancePositions_displayName name, instancePositions_actions actions, instancePositions_deleted deleted FROM instancePositions WHERE instancePositions_id = ?", [id])[0];
/** Roles with this name that haven't been deleted (an earlier run's are, by the afterEach below) */
const rolesNamed = (name: string) => dbQuery<{ id: number }>("SELECT instancePositions_id id FROM instancePositions WHERE instancePositions_displayName = ? AND instancePositions_deleted = 0", [name]);
/** The role of each of a user's memberships that hasn't been removed */
const rolesOf = (userId: number) =>
  dbQuery<{ r: number }>("SELECT instancePositions_id r FROM userInstances WHERE users_userid = ? AND userInstances_deleted = 0", [userId]).map((row) => row.r);
const addToRole = (id: number, permissions: string[]) =>
  dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT_WS(',', NULLIF(instancePositions_actions, ''), ?) WHERE instancePositions_id = ?", [permissions.join(","), id]);

/** Makes a role and returns its id */
async function newRole(session: Session, params: Record<string, string | number>) {
  const response = await session.api(NEW, params);
  expect(succeeded(response), response.body.slice(0, 300)).toBe(true);
  return Number(response.json.response.instancePositions_id);
}
/** What the Roles & permissions page tells its script: each role's permissions that exist, and what each permission needs */
async function editorData(session: Session): Promise<{ granted: Record<string, string[]>; dependencies: Record<string, string[]>; areas: string[][] }> {
  const { body } = await session.page("/instances/permissions.php");
  return JSON.parse(body.match(/<script type="application\/json" id="permissionsEditorData">(.*?)<\/script>/s)![1]);
}

// Every role these tests make has "e2e made" in its name; the seeded roles, people, signup code and trusted domains are put back
test.afterEach(() => {
  dbQuery("UPDATE instancePositions SET instancePositions_deleted = 1 WHERE instancePositions_displayName LIKE '%e2e made%'");
  seedTenants();
});

test("a new role can start from a template or as a copy of a role, for someone who can also change permissions", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const made: Record<string, number> = {};
  for (const template of TEMPLATES) made[template] = await newRole(asA, { name: `e2e made ${template}`, template });
  const copy = await newRole(asA, { name: "e2e made copy", copyFrom: a.positions.limited });
  const empty = await newRole(asA, { name: "e2e made empty" });
  const { granted, dependencies, areas } = await editorData(asA);
  const every = areas.flat();

  for (const template of TEMPLATES) {
    const stored = role(made[template]);
    expect(stored).toMatchObject({ instance: a.instanceId, name: `e2e made ${template}`, deleted: 0 });
    const holds = stored.actions!.split(",");
    // Nothing stored that isn't a permission, and nothing without what it needs
    expect(holds.length, template).toBeGreaterThan(0);
    expect([...holds].sort(), template).toEqual([...granted[made[template]]].sort());
    const unmet = holds.flatMap((key) => (dependencies[key] ?? []).filter((needed) => !holds.includes(needed)).map((needed) => `${key} needs ${needed}`));
    expect(unmet, template).toEqual([]);
    if (template === "administrator") {
      expect([...holds].sort()).toEqual([...every].sort());
    } else {
      // Only Administrator manages the business itself or transfers assets away
      expect(holds.filter((key) => (key.startsWith("BUSINESS:") && key !== "BUSINESS:BUSINESS_STATS:VIEW") || key === "ASSETS:TRANSFER"), template).toEqual([]);
      expect(holds.length, template).toBeLessThan(every.length);
    }
  }
  expect(role(made["view-only"]).actions!.split(",").filter((key) => !/:VIEW(:|$)/.test(key))).toEqual([]);

  // A copy has the other role's permissions (those that exist) and none of its people
  expect(role(copy).actions!.split(",").sort()).toEqual([...granted[a.positions.limited]].sort());
  expect(granted[a.positions.limited].length).toBeGreaterThan(0);
  expect(dbQuery("SELECT userInstances_id FROM userInstances WHERE instancePositions_id = ?", [copy])).toEqual([]);
  expect(role(empty).actions).toBeNull();

  // Not a template that doesn't exist, nor another business's role
  for (const [name, params] of [["e2e made unknown", { template: "superuser" }], ["e2e made theirs", { copyFrom: b.positions.full }]] as const) {
    expect(succeeded(await asA.api(NEW, { name, ...params })), name).toBe(false);
    expect(rolesNamed(name), name).toEqual([]);
  }

  // Someone who can make roles but not change them gets an empty one only
  addToRole(a.positions.limited, ["BUSINESS:ROLES_AND_PERMISSIONS:VIEW", "BUSINESS:ROLES_AND_PERMISSIONS:CREATE"]);
  for (const params of [{ template: "administrator" }, { copyFrom: a.positions.full }]) {
    expect(succeeded(await asLimitedA.api(NEW, { name: "e2e made by limited", ...params }))).toBe(false);
  }
  expect(rolesNamed("e2e made by limited")).toEqual([]);
  expect(role(await newRole(asLimitedA, { name: "e2e made by limited" })).actions).toBeNull();
});

test("deleting a role moves whoever holds it to another role", async ({ asA, tenants: { a, b } }) => {
  // A role nobody holds just goes
  const unused = await newRole(asA, { name: "e2e made unused", template: "crew" });
  expect(succeeded(await asA.api(DELETE, { position: unused }))).toBe(true);
  expect(role(unused).deleted).toBe(1);
  expect(succeeded(await asA.api(DELETE, { position: unused })), "already deleted").toBe(false);

  // A's limited role is held by its limited user and a deleted account, given by the seeded signup code and, here, by the trusted domains
  const target = await newRole(asA, { name: "e2e made target", template: "view-only" });
  dbQuery("UPDATE instances SET instances_trustedDomains = ? WHERE instances_id = ?", [JSON.stringify({ domains: ["example.org"], instancePositions_id: String(a.positions.limited), userInstances_label: "e2e" }), a.instanceId]);
  const gives = () => ({
    limited: rolesOf(a.users.limited.id),
    deleted: rolesOf(a.users.deleted.id),
    code: dbQuery<{ r: number }>("SELECT instancePositions_id r FROM signupCodes WHERE signupCodes_id = ?", [a.signupCodeId])[0].r,
    domains: Number(JSON.parse(dbQuery<{ d: string }>("SELECT instances_trustedDomains d FROM instances WHERE instances_id = ?", [a.instanceId])[0].d).instancePositions_id),
    gone: role(a.positions.limited).deleted,
  });
  const before = gives();
  expect(before).toEqual({ limited: [a.positions.limited], deleted: [a.positions.limited], code: a.positions.limited, domains: a.positions.limited, gone: 0 });

  // It needs somewhere for them to go: one of the business's other roles
  for (const moveTo of [undefined, "", a.positions.limited, b.positions.full, unused, "1 OR 1=1"]) {
    const response = await asA.api(DELETE, moveTo === undefined ? { position: a.positions.limited } : { position: a.positions.limited, moveTo });
    expect(response.json, `moveTo ${moveTo}`).toMatchObject({ result: false, error: { code: "ROLE-IN-USE" } });
    expect(gives(), `moveTo ${moveTo}`).toEqual(before);
  }

  expect(succeeded(await asA.api(DELETE, { position: a.positions.limited, moveTo: target }))).toBe(true);
  expect(gives()).toEqual({ limited: [target], deleted: [target], code: target, domains: target, gone: 1 });
  // Nothing of B's moved or went
  expect(role(b.positions.limited).deleted).toBe(0);
  expect(rolesOf(b.users.limited.id)).toEqual([b.positions.limited]);
});

test("the business keeps someone who can change its roles", async ({ asA, asLimitedA, tenants: { a } }) => {
  // Not the role you hold yourself
  const own = await asA.api(DELETE, { position: a.positions.full, moveTo: a.positions.limited });
  expect(own.json).toMatchObject({ result: false, error: { code: "ROLE-PROTECTED", message: "You hold this role yourself, so you can't delete it." } });
  expect(role(a.positions.full).deleted).toBe(0);

  // Nor, for someone outside it, the only role whose people can change roles
  dbQuery("UPDATE userInstances SET userInstances_extraPermissions = 'BUSINESS:ROLES_AND_PERMISSIONS:EDIT' WHERE users_userid = ? AND instancePositions_id = ?", [a.users.limited.id, a.positions.limited]);
  const only = await asLimitedA.api(DELETE, { position: a.positions.full, moveTo: a.positions.limited });
  expect(only.json).toMatchObject({ result: false, error: { code: "ROLE-PROTECTED", message: "Nobody in another role can change roles & permissions, so this role can't be deleted." } });
  expect(role(a.positions.full).deleted).toBe(0);
  expect(rolesOf(a.users.full.id)).toEqual([a.positions.full]);

  // A role that can, but that nobody holds, doesn't count
  await newRole(asA, { name: "e2e made spare admin", template: "administrator" });
  expect(succeeded(await asLimitedA.api(DELETE, { position: a.positions.full, moveTo: a.positions.limited }))).toBe(false);

  // Once another role with someone in it can, it may go
  addToRole(a.positions.limited, ["BUSINESS:ROLES_AND_PERMISSIONS:EDIT"]);
  expect(succeeded(await asLimitedA.api(DELETE, { position: a.positions.full, moveTo: a.positions.limited }))).toBe(true);
  expect(role(a.positions.full).deleted).toBe(1);
  expect(rolesOf(a.users.full.id)).toEqual([a.positions.limited]);
});

test("the last person who can change roles keeps that ability, however it's taken away", async ({ asA, tenants: { a, sharedUser } }) => {
  const EDITOR = "/api/permissions/instancePermissionsEditor.php";
  const EDIT = "BUSINESS:ROLES_AND_PERMISSIONS:EDIT";
  const canEdit = (id: number) => (role(id).actions ?? "").split(",").includes(EDIT);
  const membership = (userId: number) =>
    dbQuery<{ id: number; archived: string | null }>("SELECT userInstances_id id, userInstances_archived archived FROM userInstances JOIN instancePositions USING (instancePositions_id) WHERE users_userid = ? AND instances_id = ? AND userInstances_deleted = 0", [userId, a.instanceId])[0];
  const refused = { result: false, error: { code: "LAST-ROLE-MANAGER" } };

  // A's full-access role is the only one that can, so it keeps the permission; its others can still go
  expect((await asA.api(EDITOR, { position: a.positions.full, removepermission: EDIT })).body).toBe("3");
  expect(canEdit(a.positions.full)).toBe(true);
  expect((await asA.api(EDITOR, { position: a.positions.full, removepermission: "PROJECTS:DELETE" })).body).toBe("1");

  // Two people hold it. With the other archived, the one left can't be archived, removed or moved to a role that can't
  dbQuery("UPDATE userInstances SET userInstances_archived = '2020-01-01 00:00:00' WHERE users_userid = ? AND instancePositions_id = ?", [sharedUser.id, a.positions.full]);
  const full = membership(a.users.full.id);
  expect((await asA.api("/api/instances/archiveUser.php", { userid: a.users.full.id })).json).toMatchObject(refused);
  expect((await asA.api("/api/instances/removeUser.php", { userid: a.users.full.id })).json).toMatchObject(refused);
  expect((await asA.api("/api/instances/editUser.php", { userinstanceid: full.id, position: a.positions.limited, label: "e2e" })).json).toMatchObject(refused);
  expect(membership(a.users.full.id)).toEqual(full);
  expect(rolesOf(a.users.full.id)).toEqual([a.positions.full]);

  // A move to another role that can is fine, and then the role they left may lose the permission
  const spare = await newRole(asA, { name: "e2e made spare admin", template: "administrator" });
  expect(succeeded(await asA.api("/api/instances/editUser.php", { userinstanceid: full.id, position: spare, label: "e2e" }))).toBe(true);
  expect(rolesOf(a.users.full.id)).toEqual([spare]);
  expect((await asA.api(EDITOR, { position: a.positions.full, removepermission: EDIT })).body).toBe("1");
  expect(canEdit(a.positions.full)).toBe(false);
  expect((await asA.api(EDITOR, { position: spare, removepermission: EDIT })).body).toBe("3");
  expect(canEdit(spare)).toBe(true);

  // Someone else can be archived and brought back, and the last person in a business can still leave it
  expect(succeeded(await asA.api("/api/instances/archiveUser.php", { userid: a.users.limited.id }))).toBe(true);
  expect(membership(a.users.limited.id).archived).not.toBeNull();
  expect(succeeded(await asA.api("/api/instances/archiveUser.php", { userid: a.users.limited.id }))).toBe(true);
  expect(membership(a.users.limited.id).archived).toBeNull();
  expect((await asA.api("/api/instances/removeUser.php", { userid: a.users.full.id })).json).toMatchObject(refused);
  dbQuery("UPDATE userInstances SET userInstances_deleted = 1 WHERE users_userid = ?", [a.users.limited.id]);
  expect(succeeded(await asA.api("/api/instances/removeUser.php", { userid: a.users.full.id }))).toBe(true);
  expect(rolesOf(a.users.full.id)).toEqual([]);
});

test("the page's New role, Duplicate and Delete", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/instances/permissions.php");
  const pill = (id: number | string) => page.locator(`.permissionsRole[data-role="${id}"]`);
  const active = page.locator(".permissionsRole.active");
  const item = (key: string) => page.locator(`#permissionsOne .permissionToggle[data-key="${key}"]`);

  // A new role from a template opens as the role shown, with the template's permissions. Its name is whatever was typed.
  const name = "e2e made <b>crew</b>";
  await page.locator("#addNewInstancePosition").click();
  const create = page.locator("#newRoleModal");
  await expect(create.locator("#newRoleStartHelp")).toHaveText("Starts with nothing switched on.");
  await expect(create.locator("#newRoleStart optgroup")).toHaveCount(2);
  await expect(create.locator('#newRoleStart optgroup[label="A template"] option')).toHaveText(["Administrator", "Project manager", "Warehouse & technicians", "Crew member", "Finance", "View only"]);
  await create.locator("#newRoleName").fill(name);
  await create.locator("#newRoleStart").selectOption({ label: "Crew member" });
  await expect(create.locator("#newRoleStartHelp")).toContainText("applies for crew roles");
  await expect(create.locator("#newRoleStartHelp")).toContainText("9 permissions to start with. You can change any of them afterwards.");
  await create.locator("#newRoleCreate").click();
  await expect(active).toContainText(name);
  const [{ id: crew }] = rolesNamed(name);
  expect(new URL(page.url()).searchParams.get("role")).toBe(String(crew));
  await expect(page.locator(".permissionsRoles b")).toHaveCount(0);
  await expect(item("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")).toBeChecked();
  await expect(item("PROJECTS:CREATE")).not.toBeChecked();

  // Duplicate offers a copy of the role shown
  await page.locator("#duplicateInstancePosition").click();
  await expect(create.locator("#newRoleName")).toHaveValue(`Copy of ${name}`);
  await expect(create.locator("#newRoleStart")).toHaveValue(`role:${crew}`);
  await expect(create.locator("#newRoleStartHelp")).toContainText(`Starts with the same permissions as ${name}.`);
  await create.locator("#newRoleName").fill("e2e made copy of crew");
  await create.locator("#newRoleCreate").click();
  await expect(active).toContainText("e2e made copy of crew");
  const [{ id: copy }] = rolesNamed("e2e made copy of crew");
  expect(role(copy).actions).toBe(role(crew).actions);
  await expect(item("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")).toBeChecked();

  // Deleting a role nobody holds only asks to confirm
  const remove = page.locator("#deleteRoleModal");
  await page.locator("#deleteInstancePosition").click();
  await expect(remove.locator("#deleteRoleName")).toHaveText("e2e made copy of crew");
  await expect(remove.locator("#deleteRoleUnused")).toBeVisible();
  await expect(remove.locator("#deleteRoleInUse")).toBeHidden();
  await expect(remove.locator("#deleteRoleBlocked")).toBeHidden();
  await remove.locator("#deleteRoleConfirm").click();
  await expect(pill(copy)).toHaveCount(0);
  await expect(pill(crew)).toHaveCount(1);
  expect(role(copy).deleted).toBe(1);

  // One that's held says by whom, and wants another role for them
  // (the seeded signup code gives it, and so may codes other specs have made)
  const codes = Number(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM signupCodes WHERE instancePositions_id = ? AND signupCodes_deleted = 0", [a.positions.limited])[0].n);
  expect(codes).toBeGreaterThan(0);
  await pill(a.positions.limited).click();
  await page.locator("#deleteInstancePosition").click();
  await expect(remove.locator("#deleteRoleUses li")).toHaveText([
    "1 person holds this role",
    "1 archived or deleted person still has it",
    `${codes} signup ${codes === 1 ? "code gives" : "codes give"} it to people who join`,
  ]);
  await expect(remove.locator("#deleteRoleUnused")).toBeHidden();
  await expect(remove.locator(`#deleteRoleMoveTo option[value="${a.positions.limited}"]`)).toBeDisabled();
  await remove.locator("#deleteRoleConfirm").click(); // nothing chosen: the browser asks for one
  await expect(remove).toBeVisible();
  expect(role(a.positions.limited).deleted).toBe(0);
  await remove.locator("#deleteRoleMoveTo").selectOption(String(crew));
  await remove.locator("#deleteRoleConfirm").click();
  await expect(pill(a.positions.limited)).toHaveCount(0);
  await expect(active).toContainText(name);
  await expect(pill(crew).locator(".badge")).toHaveText("1");
  expect(rolesOf(a.users.limited.id)).toEqual([crew]);

  // Your own role can't go: the dialog says why and has nothing to confirm with
  await pill(a.positions.full).click();
  await page.locator("#deleteInstancePosition").click();
  await expect(remove.locator("#deleteRoleBlocked")).toHaveText("You hold this role yourself, so you can't delete it.");
  await expect(remove.locator("#deleteRoleConfirm")).toBeHidden();
  await expect(remove.locator("#deleteRoleInUse")).toBeHidden();
  await expect(remove.locator("#deleteRoleName")).not.toBeEmpty();

  // Nor can the only role that can change roles have that switched off: the tick goes back, with why
  await remove.getByRole("button", { name: "Cancel" }).click();
  await expect(remove).toBeHidden();
  await page.locator(".permissionsAreaToggle", { hasText: "Business" }).click();
  const editRoles = page.locator('#permissionsOne .permissionItem[data-key="BUSINESS:ROLES_AND_PERMISSIONS:EDIT"]');
  await editRoles.locator("label").click();
  await expect(page.locator(".bootbox")).toContainText("Nobody in another role can change roles & permissions, so this role has to keep that permission.");
  await expect(editRoles.locator("input")).toBeChecked();
});
