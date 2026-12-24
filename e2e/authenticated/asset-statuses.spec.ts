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

test("deleting a status moves the assets that have it to another, and those with no status yet to the new first", async ({ page, asA, tenants: { a, b } }) => {
  const [shelved, packed, sent, checkedIn] = statusesOf(a).map((s) => s.id);
  const remove = async (statusId: number, moveTo?: number | string) => (await asA.api("/api/instances/assetAssignmentStatus/delete.php", { instances_id: a.instanceId, statusId, ...(moveTo === undefined ? {} : { moveTo }) })).json;
  const project = await booked(asA, a, packed);
  const archived = await booked(asA, a, packed);
  dbQuery("UPDATE projects SET projects_archived = 1 WHERE projects_id = ?", [archived]);
  const unset = await booked(asA, a);
  const statusOn = (id: number) => dbQuery<{ s: number | null }>("SELECT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE projects_id = ?", [id])[0].s;
  const movements = () => dbQuery<{ c: number }>("SELECT COUNT(*) c FROM assetsMovements WHERE assets_id IN (SELECT assets_id FROM assetsAssignments WHERE projects_id IN (?, ?))", [project, archived])[0].c;

  // Refused with nowhere to move them, or somewhere that won't do
  expect(await remove(packed)).toMatchObject({ result: false, error: { code: "IN-USE", message: "2 assets have this status, 1 of them on archived projects. Move them to another status first", assets: 1, archived: 1 } });
  expect(await remove(shelved)).toMatchObject({ result: false, error: { code: "IN-USE" } });
  expect(await remove(packed, packed)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  for (const elsewhere of [b.assignmentStatusId, others[0], "nowhere"]) expect(await remove(packed, elsewhere), String(elsewhere)).toMatchObject({ result: false, error: { code: "NOT-FOUND" } });
  expect(names(a)).toEqual(["Shelved", "Packed", "Sent", "Checked in"]);
  expect([statusOn(project), statusOn(archived)]).toEqual([packed, packed]);

  // From the page: the next status is offered first. The archived project's asset is moved too
  await open(page);
  await expect(row(page, packed).locator(".assetStatusCount")).toHaveText("1 asset, 1 more on archived projects");
  await row(page, packed).locator(".assetStatusDelete").click();
  await expect(page.locator(".bootbox")).toContainText("2 assets have this status, 1 of them on archived projects. Move them to:");
  await expect(page.locator("#assetStatusMoveTo")).toHaveValue(String(sent));
  await expect(page.locator("#assetStatusMoveTo option")).toHaveText(["1. Shelved", "3. Sent", "4. Checked in"]);
  await answer(page, "accept");
  await expect(row(page, packed)).toHaveCount(0);
  await expect(row(page, sent).locator(".assetStatusCount")).toHaveText("1 asset, 1 more on archived projects");
  expect([statusOn(project), statusOn(archived)]).toEqual([sent, sent]);
  expect(movements(), "a new label, though “Sent” leaves the warehouse").toBe(0);
  expect(dbQuery("SELECT auditLog_actionData d FROM auditLog WHERE auditLog_actionType = 'DELETE-MOVE-ASSETS' ORDER BY auditLog_id DESC LIMIT 1")).toEqual([{ d: `Deleted status ${packed} and gave the 2 asset assignments that had it status ${sent}` }]);

  // The first: assets with no status yet stay that way, in the one that's first now
  await row(page, shelved).locator(".assetStatusDelete").click();
  await expect(page.locator(".bootbox")).toContainText("haven't been given a status yet will be in “Sent”");
  await expect(page.locator("#assetStatusMoveTo")).toHaveCount(0);
  await answer(page, "accept");
  await expect(row(page, shelved)).toHaveCount(0);
  await expect(row(page, sent).locator(".assetStatusStart")).toBeVisible();
  expect(statusOn(unset)).toBeNull();

  // One given an asset since the page was opened says so, then offers to move it - to the one before, as it's the last.
  // An archived project's asset alone is enough
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ?", [checkedIn, archived]);
  await row(page, checkedIn).locator(".assetStatusDelete").click();
  await answer(page, "accept");
  await expect(row(page, checkedIn).locator(".assetStatusError")).toHaveText("1 asset has this status, on an archived project. Move it to another status first");
  await expect(row(page, checkedIn).locator(".assetStatusCount")).toHaveText("1 on archived projects");
  await row(page, checkedIn).locator(".assetStatusDelete").click();
  await expect(page.locator("#assetStatusMoveTo")).toHaveValue(String(sent));
  await answer(page, "accept");
  await expect(row(page, checkedIn)).toHaveCount(0);
  expect(statusOn(archived)).toBe(sent);

  // The only one left has nowhere to move its assets to
  await expect(row(page, sent).locator(".assetStatusDelete")).toBeDisabled();
  await expect(row(page, sent).locator(".assetStatusDelete")).toHaveAttribute("title", /There's no other to move them to/);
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
