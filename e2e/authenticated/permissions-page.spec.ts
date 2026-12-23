import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, seedTenants, type Tenant, test } from "../tenants";

/**
 * The Roles & permissions page (instances/permissions.php) and the server's Permissions page (server/permissions.php),
 * which share src/twigIncludes/permissionsEditor.twig: one role at a time, its permissions grouped by area in plain
 * words, ticks saved in place through the existing endpoints, and a view comparing every role. The API endpoints
 * themselves are covered by permissions.spec.ts, roles-isolation.spec.ts and server-admin.spec.ts.
 */

const roleActions = (id: number) =>
  dbQuery<{ a: string }>("SELECT instancePositions_actions a FROM instancePositions WHERE instancePositions_id = ?", [id])[0].a.split(",");
/** A permission as the chosen role's view shows it */
const item = (page: Page, key: string) => page.locator(`#permissionsOne .permissionItem[data-key="${key}"]`);
/** A permission's tick for one role in the compare view */
const compared = (page: Page, key: string, role: number) => page.locator(`#permissionsCompareView .permissionToggle[data-key="${key}"][data-role="${role}"]`);
/** Marks the page, so a later check can tell it wasn't reloaded */
/** An area's card, by its name */
const area = (page: Page, name: string) => page.locator(".permissionsArea").filter({ has: page.locator(".permissionsAreaToggle > .font-weight-bold", { hasText: new RegExp(`^${name}$`) }) });
const mark = (page: Page) => page.evaluate(() => ((window as any).__notReloaded = true));
const notReloaded = (page: Page) => page.evaluate(() => (window as any).__notReloaded === true);

// The tests change roles' permissions; put business A back as it was
test.afterEach(() => {
  seedTenants();
});

test("a business's roles: plain words by area, saving in place, needs, caution and compare", async ({ page, tenants: { a, password } }) => {
  // A role name is whatever someone typed: it's shown as text. seedTenants() finds roles by name, so this one's put back here.
  const [{ name }] = dbQuery<{ name: string }>("SELECT instancePositions_displayName name FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  dbQuery("UPDATE instancePositions SET instancePositions_displayName = ? WHERE instancePositions_id = ?", ["<b>e2e role</b>", a.positions.limited]);
  try {
    await rolesPage(page, a, password);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_displayName = ? WHERE instancePositions_id = ?", [name, a.positions.limited]);
  }
});

async function rolesPage(page: Page, a: Tenant, password: string) {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/instances/permissions.php");

  // The first role is chosen to start with; choosing another keeps it in the address
  const pills = page.locator(".permissionsRole");
  await expect(pills.first()).toHaveClass(/active/);
  const limited = page.locator(`.permissionsRole[data-role="${a.positions.limited}"]`);
  await expect(limited).toContainText("<b>e2e role</b>");
  await expect(page.locator(".permissionsRoles b")).toHaveCount(0);
  await expect(limited.locator(".badge")).toHaveText("1"); // the limited user; the deleted account isn't counted
  await limited.click();
  await expect(limited).toHaveClass(/active/);
  expect(new URL(page.url()).searchParams.get("role")).toBe(String(a.positions.limited));
  await mark(page);

  // Areas in plain words, with how many of each are on; codes hidden until asked for
  await expect(page.locator(".permissionsArea .permissionsAreaToggle > .font-weight-bold")).toHaveText([
    "Projects", "Assets", "Clients", "Vendors", "Purchase orders", "Vendor bills", "Locations", "Maintenance jobs", "Finance", "Reports", "Training", "Files", "CMS", "Business",
  ]);
  const locations = area(page, "Locations");
  await expect(locations.locator(".permissionsAreaToggle")).toContainText("1 of 6 on");
  await locations.locator(".permissionsAreaToggle").click();
  const viewFiles = item(page, "LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW");
  const createFiles = item(page, "LOCATIONS:LOCATION_FILE_ATTACHMENTS:CREATE");
  await expect(locations.locator(".permissionsBlock h6")).toHaveText(["Locations", "Location barcodes", "Location file attachments"]);
  await expect(createFiles.locator("label")).toHaveText("Create");
  await expect(createFiles.locator(".permissionCode")).toBeHidden();
  await page.locator('label[for="permissionsShowCodes"]').click();
  await expect(createFiles.locator(".permissionCode")).toHaveText("LOCATIONS:LOCATION_FILE_ATTACHMENTS:CREATE");
  await page.locator('label[for="permissionsShowCodes"]').click();
  await expect(createFiles.locator(".permissionCode")).toBeHidden();

  // A permission whose needs aren't met can't be turned on, and says what it needs
  await expect(createFiles.locator("input")).toBeDisabled();
  await expect(createFiles.locator(".permissionNeeds")).toHaveText("Needs: Location file attachments – View");
  await expect(compared(page, "LOCATIONS:LOCATION_FILE_ATTACHMENTS:CREATE", a.positions.limited)).toBeDisabled();

  // Turning on what it needs saves without a reload and makes it available
  await viewFiles.locator("label").click();
  await expect(page.locator("#permissionsStatus")).toHaveText("Saved");
  await expect.poll(() => roleActions(a.positions.limited)).toContain("LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW");
  await expect(viewFiles.locator("input")).toBeChecked();
  await expect(createFiles.locator("input")).toBeEnabled();
  await expect(createFiles.locator(".permissionNeeds")).toBeHidden();
  await expect(locations.locator(".permissionsAreaToggle")).toContainText("2 of 6 on");
  expect(await notReloaded(page)).toBe(true);

  // A permission with a caution asks first; saying no leaves it off
  const editRoles = item(page, "BUSINESS:ROLES_AND_PERMISSIONS:EDIT");
  await area(page, "Business").locator(".permissionsAreaToggle").click();
  await expect(editRoles.locator(".permissionCaution")).toHaveText("Caution");
  await editRoles.locator("label").click();
  const confirm = page.locator(".bootbox");
  await expect(confirm).toContainText("potential privilege escalation");
  await confirm.getByRole("button", { name: "No" }).click();
  await expect(editRoles.locator("input")).not.toBeChecked();
  expect(roleActions(a.positions.limited)).not.toContain("BUSINESS:ROLES_AND_PERMISSIONS:EDIT");

  // Finding narrows the permissions and opens their areas
  await page.locator("#permissionsFind").fill("signup codes");
  await expect(page.locator("#permissionsOne .permissionItem:not(.d-none)")).toHaveCount(4);
  await expect(page.locator(".permissionsArea:not(.d-none)")).toHaveCount(1);
  await page.locator("#permissionsFind").fill("");
  await expect(page.locator(".permissionsArea:not(.d-none)")).toHaveCount(14);

  // The compare view shows every role, in step with the other view; a tick there saves and shows in the other
  await page.locator("#permissionsCompareTab").click();
  await expect(page.locator("#permissionsCompareView thead th")).toHaveCount(1 + await pills.count());
  await expect(page.locator("#permissionsCompareView thead")).toContainText("<b>e2e role</b>");
  const comparedView = compared(page, "LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW", a.positions.limited);
  await expect(comparedView).toBeChecked();
  await expect(compared(page, "LOCATIONS:LOCATION_FILE_ATTACHMENTS:CREATE", a.positions.limited)).toBeEnabled();
  await expect(compared(page, "LOCATIONS:VIEW", a.positions.full)).toBeChecked();
  await page.locator(`label[for="${await comparedView.getAttribute("id")}"]`).click();
  await expect(page.locator("#permissionsStatus")).toHaveText("Saved");
  await expect.poll(() => roleActions(a.positions.limited)).not.toContain("LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW");
  await page.locator("#permissionsOneTab").click();
  await expect(viewFiles.locator("input")).not.toBeChecked();
  await expect(createFiles.locator("input")).toBeDisabled();
  await expect(locations.locator(".permissionsAreaToggle")).toContainText("1 of 6 on");
  expect(await notReloaded(page)).toBe(true);

  // A reload stays on the chosen role
  await page.reload();
  await expect(page.locator(`.permissionsRole[data-role="${a.positions.limited}"]`)).toHaveClass(/active/);
}

test("someone who can only view a business's roles sees them without being able to change them", async ({ page, tenants: { a, password } }) => {
  dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',BUSINESS:ROLES_AND_PERMISSIONS:VIEW') WHERE instancePositions_id = ?", [a.positions.limited]);
  await cacheCdn(page.context());
  await login(page, a.users.limited.email, password);
  await page.goto("/instances/permissions.php");
  await expect(page.locator(".permissionsArea")).toHaveCount(14);
  await expect(page.locator("#addNewInstancePosition")).toHaveCount(0);
  await expect(page.locator("#permissionsStatus")).toHaveText("You can view these but not change them");
  expect(await page.locator(".permissionToggle").count()).toBeGreaterThan(137);
  await expect(page.locator(".permissionToggle:enabled")).toHaveCount(0);
  await expect(item(page, "PROJECTS:VIEW").locator("input")).toBeChecked();
});

test("the server's permissions: groups by area in plain words, saved in place", async ({ page }) => {
  const [group] = dbQuery<{ id: number; actions: string }>("SELECT positionsGroups_id id, positionsGroups_actions actions FROM positionsGroups WHERE positionsGroups_name = 'E2E dev site access'");
  const actions = () => dbQuery<{ a: string }>("SELECT positionsGroups_actions a FROM positionsGroups WHERE positionsGroups_id = ?", [group.id])[0].a.split(",");
  try {
    await cacheCdn(page.context());
    await login(page);
    await page.goto(`/server/permissions.php?group=${group.id}`);
    await expect(page.locator(`.permissionsRole[data-role="${group.id}"]`)).toHaveClass(/active/);
    await expect(page.locator(".permissionsArea .permissionsAreaToggle > .font-weight-bold")).toHaveText([
      "User management", "Businesses", "Permissions management", "Assets", "Server administration",
    ]);
    await mark(page);
    const admin = area(page, "Server administration");
    await expect(admin.locator(".permissionsAreaToggle")).toContainText("0 of 3 on");
    await admin.locator(".permissionsAreaToggle").click();
    const auditLog = item(page, "VIEW-AUDIT-LOG");
    await expect(auditLog.locator("label")).toHaveText("View the audit log");
    await expect(auditLog.locator(".permissionCode")).toBeHidden();
    await expect(item(page, "VIEW-ANALYTICS").locator(".permissionNeeds")).toHaveText("Needs: Businesses – View");

    await auditLog.locator("label").click();
    await expect(page.locator("#permissionsStatus")).toHaveText("Saved");
    await expect.poll(actions).toContain("VIEW-AUDIT-LOG");
    await expect(admin.locator(".permissionsAreaToggle")).toContainText("1 of 3 on");
    await auditLog.locator("label").click();
    await expect.poll(actions).not.toContain("VIEW-AUDIT-LOG");
    expect(await notReloaded(page)).toBe(true);
  } finally {
    dbQuery("UPDATE positionsGroups SET positionsGroups_actions = ? WHERE positionsGroups_id = ?", [group.actions, group.id]);
  }
});
