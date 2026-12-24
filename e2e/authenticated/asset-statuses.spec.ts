import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, seedTenants, test, type Tenant } from "../tenants";

/**
 * Settings > Asset statuses: the steps equipment goes through on a project. The tests take business A's own statuses
 * out of the way and give it these four, so they know the whole list.
 */

type Status = { id: number; name: string; order: number; effect: string | null; location: number | null };
const statusesOf = (t: Tenant) => dbQuery<Status>(
  `SELECT assetsAssignmentsStatus_id id, assetsAssignmentsStatus_name name, assetsAssignmentsStatus_order \`order\`, assetsAssignmentsStatus_effect effect, assetsAssignmentsStatus_locations_id location
   FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id`, [t.instanceId]);
const names = (t: Tenant) => statusesOf(t).map((s) => s.name);
const idOf = (t: Tenant, name: string) => statusesOf(t).find((s) => s.name === name)!.id;

let state: Awaited<ReturnType<typeof loggedInState>>;
let others: number[];
test.beforeAll(async ({ browser, seeded }) => {
  state = await loggedInState(browser, seeded.a.users.full.email, seeded.password);
});
test.beforeEach(async ({ tenants: { a } }) => {
  others = statusesOf(a).map((s) => s.id);
  dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE instances_id = ?", [a.instanceId]);
  for (const [order, [name, effect]] of ([["Shelved", null], ["Packed", null], ["Sent", "LEAVES_WAREHOUSE"], ["Checked in", "RETURNS_TO_WAREHOUSE"]] as const).entries()) {
    dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_order, assetsAssignmentsStatus_deleted, assetsAssignmentsStatus_effect) VALUES (?, ?, ?, 0, ?)", [a.instanceId, name, order, effect]);
  }
});
test.afterEach(async ({ tenants: { a } }) => {
  dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE instances_id = ?", [a.instanceId]);
  dbQuery(`UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 0 WHERE assetsAssignmentsStatus_id IN (${others.join(",")})`);
  seedTenants();
});

async function open(page: Page) {
  await cacheCdn(page.context());
  await page.context().addCookies(state.cookies);
  await page.goto("/instances/configuration/asset-status.php");
}
const row = (page: Page, id: number) => page.locator(`.assetStatusRow[data-status="${id}"]`);
const headings = (page: Page) => page.locator(".assetStatusGroup").allTextContents();
/** The list as it reads: headings and the names under them */
const reads = (page: Page) => page.locator("#assetStatusList > *").evaluateAll((all) => all.map((el) => el.classList.contains("assetStatusGroup") ? `# ${el.textContent}` : (el.querySelector(".assetStatusName") as HTMLInputElement).value));
/** Answers the question that's open, once it has faded in: Bootstrap ignores a dialog being closed before then */
async function answer(page: Page, button: "accept" | "cancel") {
  await page.waitForFunction(() => { const modal = (window as any).$(".bootbox").data("bs.modal"); return modal && modal._isShown && !modal._isTransitioning; });
  await page.locator(`.bootbox .bootbox-${button}`).click();
  await expect(page.locator(".bootbox")).toHaveCount(0);
}
/** Books a new asset on a new project, on `status` if there's one */
async function booked(asA: any, a: Tenant, status?: number) {
  const asset = await newAsset(asA, a);
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-03-02 09:00:00", end: "2036-03-03 18:00:00" });
  expect((await assign(asA, a, project, asset)).json).toMatchObject({ result: true });
  if (status) dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ?", [status, project]);
  return project;
}

test("renaming, choosing what a status does, adding, reordering and deleting, all in place", async ({ page, tenants: { a } }) => {
  const [shelved, packed, sent, checkedIn] = statusesOf(a).map((s) => s.id);
  await open(page);
  const saved = (id: number) => row(page, id).locator(".assetStatusSaved"), error = (id: number) => row(page, id).locator(".assetStatusError");
  expect(await reads(page)).toEqual(["# In the warehouse", "Shelved", "Packed", "# Out on the job", "Sent", "# Back in the warehouse", "Checked in"]);
  await expect(page.locator(".assetStatusStart:visible")).toHaveCount(1);
  await expect(row(page, shelved).locator(".assetStatusStart")).toBeVisible();
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveCount(0);

  // A new name is saved, and a blank one put back
  const name = row(page, packed).locator(".assetStatusName");
  await name.fill("  Boxed <b>up</b> ");
  await name.press("Enter");
  await expect(saved(packed)).toHaveText("Saved");
  await expect(name).toHaveValue("Boxed <b>up</b>");
  expect(names(a)).toEqual(["Shelved", "Boxed <b>up</b>", "Sent", "Checked in"]);
  await name.fill("  ");
  await name.blur();
  await expect(error(packed)).toHaveText("A status needs a name");
  await expect(name).toHaveValue("Boxed <b>up</b>");

  // Two with the same name
  await name.fill("sent");
  await name.blur();
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveText(/^Steps 2 and 3 are both called “sent”/);
  await name.fill("Packed");
  await name.blur();
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveCount(0);

  // An effect saves, once it has a location if it needs one, and the headings and warnings follow
  const effect = (id: number) => row(page, id).locator(".assetStatusEffect");
  await effect(checkedIn).selectOption("MOVES_TO_LOCATION");
  await expect(error(checkedIn)).toHaveText("Choose a location to save this");
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveText(/^“Sent” leaves the warehouse, but no status returns to it/);
  const location = row(page, checkedIn).locator(".assetStatusLocation");
  await location.selectOption(String(a.locationId));
  await expect(saved(checkedIn)).toHaveText("Saved");
  expect(statusesOf(a)[3]).toMatchObject({ effect: "MOVES_TO_LOCATION", location: a.locationId });
  const [{ place }] = dbQuery<{ place: string }>("SELECT locations_name place FROM locations WHERE locations_id = ?", [a.locationId]);
  expect(await headings(page)).toEqual(["In the warehouse", "Out on the job", `At ${place}`]);
  await effect(sent).selectOption("");
  await expect(saved(sent)).toHaveText("Saved");
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveText(/^No status leaves the warehouse/);
  expect(await headings(page)).toEqual(["In the warehouse", `At ${place}`]);
  await effect(sent).selectOption("LEAVES_WAREHOUSE");
  await expect.poll(() => statusesOf(a)[2].effect).toBe("LEAVES_WAREHOUSE");

  // Added at the end, without the page reloading
  await page.locator("#assetStatusAddName").fill("   ");
  await page.getByRole("button", { name: "Add status" }).click();
  await expect(page.locator("#assetStatusAddError")).toHaveText("Type a name for the status");
  await page.locator("#assetStatusAddName").fill("Put away");
  await page.locator("#assetStatusAddName").press("Enter");
  await expect(page.locator(".assetStatusRow")).toHaveCount(5);
  expect(names(a)).toEqual(["Shelved", "Packed", "Sent", "Checked in", "Put away"]);
  const added = idOf(a, "Put away");
  await effect(added).selectOption("RETURNS_TO_WAREHOUSE");
  await expect(page.locator("#assetStatusWarnings .alert")).toHaveCount(0);

  // Dragged to above "Sent"
  const from = (await row(page, added).locator(".handle").boundingBox())!, to = (await row(page, sent).boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(from.x + from.width / 2, to.y + to.height / 2, { steps: 10 });
  await page.mouse.move(from.x + from.width / 2, to.y + 3, { steps: 5 });
  await page.mouse.up();
  await expect.poll(() => names(a)).toEqual(["Shelved", "Packed", "Put away", "Sent", "Checked in"]);
  expect(await reads(page)).toEqual(["# In the warehouse", "Shelved", "Packed", "# Back in the warehouse", "Put away", "# Out on the job", "Sent", `# At ${place}`, "Checked in"]);
  await expect(row(page, added).locator(".assetStatusNumber")).toHaveText("3");

  // Deleted, once it's confirmed
  await row(page, added).locator(".assetStatusDelete").click();
  await expect(page.locator(".bootbox")).toContainText("delete the status “Put away”");
  await answer(page, "cancel");
  expect(names(a)).toContain("Put away");
  await row(page, added).locator(".assetStatusDelete").click();
  await answer(page, "accept");
  await expect(row(page, added)).toHaveCount(0);
  expect(statusesOf(a).map((s) => [s.name, s.order])).toEqual([["Shelved", 0], ["Packed", 1], ["Sent", 2], ["Checked in", 3]]);
});

test("a status with assets on it can't be deleted, and assets with no status yet count as having the first", async ({ page, asA, tenants: { a } }) => {
  const [shelved, packed, sent] = statusesOf(a).map((s) => s.id);
  const remove = async (statusId: number) => (await asA.api("/api/instances/assetAssignmentStatus/delete.php", { instances_id: a.instanceId, statusId })).json;
  const project = await booked(asA, a, packed);
  await booked(asA, a);
  await open(page);
  await expect(row(page, packed).locator(".assetStatusCount")).toHaveText("1 asset");
  await expect(row(page, packed).locator(".assetStatusDelete")).toBeDisabled();
  await expect(row(page, packed).locator(".assetStatusDelete")).toHaveAttribute("title", "1 asset has this status. Move it to another status to delete it");
  await expect(row(page, shelved).locator(".assetStatusCount")).toHaveText(/^\d+ assets?$/);
  await expect(row(page, shelved).locator(".assetStatusDelete")).toBeDisabled();
  await expect(row(page, sent).locator(".assetStatusCount")).toHaveText("No assets");
  await expect(row(page, sent).locator(".assetStatusDelete")).toBeEnabled();

  expect(await remove(packed)).toEqual({ result: false, error: { code: "IN-USE", message: "1 asset has this status. Move it to another status first" } });
  expect(await remove(shelved)).toMatchObject({ result: false, error: { code: "IN-USE" } });
  // One put on a status after the page was opened: the page says why it can't go
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ?", [sent, project]);
  await row(page, sent).locator(".assetStatusDelete").click();
  await answer(page, "accept");
  await expect(row(page, sent).locator(".assetStatusError")).toHaveText("1 asset has this status. Move it to another status first");
  expect(names(a)).toEqual(["Shelved", "Packed", "Sent", "Checked in"]);
  // Free now, and so is one whose only asset is on a deleted project
  expect(await remove(packed)).toMatchObject({ result: true });
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [project]);
  expect(await remove(sent)).toMatchObject({ result: true });
  expect(names(a)).toEqual(["Shelved", "Checked in"]);
});

test("the endpoints check the name, and that every status is the business's own", async ({ asA, tenants: { a, b } }) => {
  const [shelved, packed, sent, checkedIn] = statusesOf(a).map((s) => s.id);
  const api = async (endpoint: string, fields: Record<string, any>) => (await asA.api(`/api/instances/assetAssignmentStatus/${endpoint}.php`, { instances_id: a.instanceId, ...fields })).json;
  for (const statusName of ["", "  ", "x".repeat(201)]) {
    expect(await api("edit", { statusId: packed, statusName }), JSON.stringify(statusName)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
    expect(await api("new", { statusOrder: 4, statusName }), JSON.stringify(statusName)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
  expect(await api("edit", { statusId: b.assignmentStatusId, statusName: "Theirs" })).toMatchObject({ result: false, error: { code: "NOT-FOUND" } });
  expect(await api("reorder", { order: [checkedIn, b.assignmentStatusId, packed] })).toMatchObject({ result: false, error: { code: "NOT-FOUND" } });
  expect(names(a)).toEqual(["Shelved", "Packed", "Sent", "Checked in"]);

  // Blanks are skipped and any left out go last, always numbered from 0
  expect(await api("reorder", { order: ["", checkedIn, packed] })).toMatchObject({ result: true });
  expect(statusesOf(a).map((s) => [s.id, s.order])).toEqual([[checkedIn, 0], [packed, 1], [shelved, 2], [sent, 3]]);
  const { response } = await api("new", { statusName: ` ${"é".repeat(200)} `, statusOrder: 9 });
  expect(statusesOf(a)[4]).toMatchObject({ id: response.assetsAssignmentsStatus_id, name: "é".repeat(200), order: 4 });
});

test("someone who can only see the business settings can't change the statuses", async ({ asLimitedA, tenants: { a } }) => {
  dbQuery("UPDATE instancePositions SET instancePositions_actions = 'BUSINESS:BUSINESS_SETTINGS:VIEW' WHERE instancePositions_id = ?", [a.positions.limited]);
  const { body } = await asLimitedA.page("/instances/configuration/asset-status.php");
  expect(body).toMatch(/class="assetStatusName form-control"[^>]*value="Shelved" disabled/);
  for (const control of ['<button type="button" class="btn btn-danger assetStatusDelete"', 'id="assetStatusAdd"', "assetStatusHandle handle"]) expect(body).not.toContain(control);
});
