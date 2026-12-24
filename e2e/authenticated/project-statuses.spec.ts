import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { assign, bookings, type Dates } from "../projects";
import { dbQuery, expect, formData, seedTenants, succeeded, test, type Session, type Tenant } from "../tenants";

/**
 * Project statuses: what one can be set to, that only its settings can be saved (and by whom), the one new projects
 * start in, that retired ones aren't offered, sub-statuses and their headings, and letting go of and taking back assets.
 */

type Fields = Parameters<typeof formData>[0];
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM projectsStatuses WHERE projectsStatuses_id = ?", [id])[0];
const edit = (as: Session, id: number, fields: Fields) => as.api("/api/instances/projectStatus/edit.php", { formData: formData({ projectsStatuses_id: id, ...fields }) });
const add = (as: Session, fields: Fields) => as.api("/api/instances/projectStatus/new.php", { formData: formData(fields) });
async function create(as: Session, fields: Fields): Promise<number> {
  const response = await add(as, fields);
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.projectsStatuses_id;
}
async function refused(response: Promise<{ body: string; json: any }>, message: string) {
  const { json, body } = await response;
  expect(json?.result, body.slice(0, 500)).toBe(false);
  expect(json.error.message).toContain(message);
}
/** The business's status new projects start in. There is only ever one */
function defaultStatus(t: Tenant) {
  const statuses = dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE instances_id = ? AND projectsStatuses_default = 1 AND projectsStatuses_deleted = 0", [t.instanceId]);
  expect(statuses).toHaveLength(1);
  return statuses[0].id;
}
async function newProject(as: Session, a: Tenant, more = {}): Promise<{ projects_id: number; projectsStatuses_id: number }> {
  const created = await as.api("/api/projects/new.php", { projects_name: "Project statuses by e2e", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, ...more });
  expect(succeeded(created), created.body.slice(0, 500)).toBe(true);
  return dbQuery<any>("SELECT * FROM projects WHERE projects_id = ?", [created.json.response.projects_id])[0];
}
const statusOf = (project: number) => dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projects WHERE projects_id = ?", [project])[0].id;
const changeStatus = (as: Session, project: number, status: number) => as.api("/api/projects/changeStatus.php", { projects_id: project, projectsStatuses_id: status });

const order = (t: Tenant) => dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE instances_id = ? AND projectsStatuses_deleted = 0 ORDER BY projectsStatuses_rank", [t.instanceId]).map((status) => status.id);

// The statuses and projects made here, and those other specs left, away from each other's. The seeded ones go back as they were
let max: { status: number; project: number };
test.beforeEach(async ({ tenants: { a } }) => {
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE instances_id = ? AND projectsStatuses_id NOT IN (?, ?)", [a.instanceId, a.projectStatusIds.first, a.projectStatusIds.second]);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_pipelineStage = 'LEAD' WHERE projectsStatuses_id IN (?, ?)", [a.projectStatusIds.first, a.projectStatusIds.second]);
  max = dbQuery<typeof max>("SELECT (SELECT MAX(projectsStatuses_id) FROM projectsStatuses) status, (SELECT MAX(projects_id) FROM projects) project")[0];
});
test.afterEach(() => {
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id > ?", [max.project]);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE projectsStatuses_id > ?", [max.status]);
  seedTenants();
});

test("a status is made and changed with every field, its text color follows its background, and bad values are refused", async ({ asA, tenants: { a } }) => {
  const id = await create(asA, {
    projectsStatuses_name: " Penciled ", projectsStatuses_description: "Held for now", projectsStatuses_fontAwesome: "fas fa-pen", projectsStatuses_backgroundColour: "#2563EB",
    projectsStatuses_foregroundColour: "#ff0000", projectsStatuses_pipelineStage: "OPPORTUNITY", projectsStatuses_assetsReleased: "on", projectsStatuses_default: 0, projectsStatuses_retired: 1,
  });
  expect(row(id)).toMatchObject({
    instances_id: a.instanceId, projectsStatuses_name: "Penciled", projectsStatuses_description: "Held for now", projectsStatuses_fontAwesome: "fas fa-pen", projectsStatuses_backgroundColour: "#2563eb",
    projectsStatuses_foregroundColour: "#ffffff", projectsStatuses_pipelineStage: "OPPORTUNITY", projectsStatuses_assetsReleased: 1, projectsStatuses_default: 0, projectsStatuses_retired: 1, projectsStatuses_deleted: 0,
  });
  expect(succeeded(await edit(asA, id, {
    projectsStatuses_name: "Booked", projectsStatuses_description: "", projectsStatuses_fontAwesome: "", projectsStatuses_backgroundColour: "#66ff66", projectsStatuses_pipelineStage: "WON", projectsStatuses_retired: 0,
  }))).toBe(true);
  const edited = {
    projectsStatuses_name: "Booked", projectsStatuses_description: "", projectsStatuses_fontAwesome: null, projectsStatuses_backgroundColour: "#66ff66", projectsStatuses_foregroundColour: "#000000",
    projectsStatuses_pipelineStage: "WON", projectsStatuses_assetsReleased: 1, projectsStatuses_retired: 0,
  };
  expect(row(id)).toMatchObject(edited);

  const bad: Fields[] = [
    { projectsStatuses_name: " " }, { projectsStatuses_name: "x".repeat(201) }, { projectsStatuses_backgroundColour: "red" }, { projectsStatuses_backgroundColour: "#12345g" },
    { projectsStatuses_backgroundColour: "#123456\n" }, { projectsStatuses_pipelineStage: "MAYBE" }, { projectsStatuses_fontAwesome: '"><script>' }, { projectsStatuses_rank: "first" },
    { projectsStatuses_parent: id }, { projectsStatuses_parent: 999999 }, { projectsStatuses_parent: "1 OR 1=1" },
  ];
  for (const fields of bad) expect(succeeded(await edit(asA, id, fields)), JSON.stringify(fields)).toBe(false);
  expect(row(id)).toMatchObject(edited);
  expect(succeeded(await add(asA, { projectsStatuses_name: "" }))).toBe(false);
});

test("only a status's settings can be saved, and deleting one needs its own permission and nothing using it", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await create(asA, { projectsStatuses_name: "Whitelist", instances_id: b.instanceId, projectsStatuses_deleted: 1, projectsStatuses_id: 999999 });
  expect(id).not.toBe(999999);
  expect(row(id)).toMatchObject({ instances_id: a.instanceId, projectsStatuses_deleted: 0 });

  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (more: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},${more}`, a.positions.limited]);
  allow("PROJECTS:PROJECT_STATUSES:VIEW,PROJECTS:PROJECT_STATUSES:EDIT");
  expect(succeeded(await edit(asLimitedA, id, { projectsStatuses_name: "Gone", projectsStatuses_deleted: 1 }))).toBe(false);
  expect(succeeded(await edit(asLimitedA, id, { projectsStatuses_name: "Renamed", instances_id: b.instanceId }))).toBe(true);
  expect(row(id)).toMatchObject({ projectsStatuses_name: "Renamed", instances_id: a.instanceId, projectsStatuses_deleted: 0 });

  allow("PROJECTS:PROJECT_STATUSES:VIEW,PROJECTS:PROJECT_STATUSES:EDIT,PROJECTS:PROJECT_STATUSES:DELETE");
  const remove = (status: number) => edit(asLimitedA, status, { projectsStatuses_deleted: 1 });
  const project = await newProject(asA, a);
  expect(succeeded(await changeStatus(asA, project.projects_id, id))).toBe(true);
  await refused(remove(id), "used by 1 project");
  const offered = async () => (await asLimitedA.page(`/instances/projectStatusEdit.php?id=${id}`)).body.includes('id="deleteStatus"');
  expect(await offered()).toBe(false);
  await changeStatus(asA, project.projects_id, a.projectStatusIds.second);
  dbQuery("UPDATE projectsTypes SET projectsTypes_startStatus = ? WHERE projectsTypes_id = ?", [id, a.projectTypeId]);
  await refused(remove(id), "project type starts");
  dbQuery("UPDATE projectsTypes SET projectsTypes_startStatus = NULL WHERE projectsTypes_id = ?", [a.projectTypeId]);
  expect(await offered()).toBe(true);
  expect(succeeded(await remove(id))).toBe(true);
  expect(row(id).projectsStatuses_deleted).toBe(1);
  expect(succeeded(await changeStatus(asA, project.projects_id, id))).toBe(false);
});

test("new projects always have one status to start in", async ({ asA, tenants: { a, b } }) => {
  const usual = a.projectStatusIds.first;
  expect((await newProject(asA, a)).projectsStatuses_id).toBe(usual);
  const id = await create(asA, { projectsStatuses_name: "Start", projectsStatuses_default: 1 });
  expect(defaultStatus(a)).toBe(id);
  expect(defaultStatus(b)).toBe(b.projectStatusIds.first);
  expect((await newProject(asA, a)).projectsStatuses_id).toBe(id);

  // It has to be another status's turn before it can stop
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projectsStatuses_id = ?", [id]);
  await refused(edit(asA, id, { projectsStatuses_default: 0 }), "need a status to start in");
  await refused(edit(asA, id, { projectsStatuses_retired: 1 }), "before retiring");
  await refused(edit(asA, id, { projectsStatuses_deleted: 1 }), "before deleting");
  await refused(edit(asA, id, { projectsStatuses_retired: 1, projectsStatuses_default: 1 }), "retired");
  expect(succeeded(await edit(asA, usual, { projectsStatuses_default: 1 }))).toBe(true);
  expect(defaultStatus(a)).toBe(usual);
  expect(succeeded(await edit(asA, id, { projectsStatuses_retired: 1 }))).toBe(true);
  await refused(edit(asA, id, { projectsStatuses_default: 1 }), "retired");

  // A type that starts projects in a retired status uses the usual one
  dbQuery("UPDATE projectsTypes SET projectsTypes_startStatus = ? WHERE projectsTypes_id = ?", [id, a.projectTypeId]);
  expect((await newProject(asA, a)).projectsStatuses_id).toBe(usual);
  expect((await asA.page(`/instances/projectTypeEdit.php?id=${a.projectTypeId}`)).body).toContain("Start (retired");
  expect((await asA.page("/instances/projectTypeEdit.php")).body).not.toContain("Start (retired");
});

test("a retired status isn't offered to projects that don't have it", async ({ asA, tenants: { a } }) => {
  const id = await create(asA, { projectsStatuses_name: "Superseded", projectsStatuses_pipelineStage: "WON" });
  const [kept, other] = [(await newProject(asA, a)).projects_id, (await newProject(asA, a)).projects_id];
  const sub = (await newProject(asA, a, { projects_parent_project_id: kept })).projects_id;
  expect(succeeded(await changeStatus(asA, kept, id))).toBe(true);
  expect(succeeded(await edit(asA, id, { projectsStatuses_retired: 1 }))).toBe(true);

  await refused(changeStatus(asA, other, id), "no longer used");
  expect(statusOf(other)).toBe(a.projectStatusIds.first);
  expect(succeeded(await changeStatus(asA, kept, id))).toBe(true);
  const offered = async (project: number) => (await asA.page(`/project/?id=${project}`)).body.includes('text: "Superseded"');
  expect(await offered(kept)).toBe(true);
  expect(await offered(other)).toBe(false);
  // A sub-project still follows its parent
  expect(succeeded(await asA.api("/api/projects/followParentStatus.php", { projects_id: sub, follow: "true" }))).toBe(true);
  expect(statusOf(sub)).toBe(id);
  expect(succeeded(await changeStatus(asA, kept, a.projectStatusIds.second))).toBe(true);
  expect(statusOf(sub)).toBe(a.projectStatusIds.second);
});

test("a status with sub-statuses is a heading that projects can't be on, and they show its name first", async ({ asA, tenants: { a } }) => {
  const { first, second } = a.projectStatusIds;
  const returned = await create(asA, { projectsStatuses_name: "Returned" });
  const closed = await create(asA, { projectsStatuses_name: "Closed" });
  const project = (await newProject(asA, a)).projects_id;
  await changeStatus(asA, project, returned);

  // It can't become one while a project is on it, new projects start in it or a type starts in it
  await refused(add(asA, { projectsStatuses_name: "Invoiced", projectsStatuses_parent: returned }), "1 project is on");
  await changeStatus(asA, project, second);
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projectsStatuses_id = ?", [first]);
  await refused(edit(asA, returned, { projectsStatuses_parent: first }), "New projects start in");
  dbQuery("UPDATE projectsTypes SET projectsTypes_startStatus = ? WHERE projectsTypes_id = ?", [returned, a.projectTypeId]);
  await refused(edit(asA, second, { projectsStatuses_parent: returned }), "project type starts");
  dbQuery("UPDATE projectsTypes SET projectsTypes_startStatus = NULL WHERE projectsTypes_id = ?", [a.projectTypeId]);

  // One with projects can go under another, though
  const paid = await create(asA, { projectsStatuses_name: "Paid", projectsStatuses_parent: closed });
  const invoiced = await create(asA, { projectsStatuses_name: "Invoiced", projectsStatuses_parent: returned });
  expect(succeeded(await edit(asA, second, { projectsStatuses_name: "Past Due", projectsStatuses_parent: returned }))).toBe(true);
  expect(order(a), "each follows its heading").toEqual([first, returned, second, invoiced, closed, paid]);

  // One level only, and the heading isn't a status
  await refused(edit(asA, returned, { projectsStatuses_parent: closed }), "can't be a sub-status itself");
  await refused(edit(asA, closed, { projectsStatuses_parent: invoiced }), "can't be a sub-status itself");
  await refused(add(asA, { projectsStatuses_name: "Deeper", projectsStatuses_parent: invoiced }), "can't have sub-statuses");
  await refused(edit(asA, returned, { projectsStatuses_default: 1 }), "Choose one of those");
  await refused(edit(asA, returned, { projectsStatuses_retired: 1 }), "Retire those");
  await refused(edit(asA, returned, { projectsStatuses_deleted: 1 }), "has sub-statuses");
  await refused(changeStatus(asA, project, returned), "Choose one of those");
  expect(succeeded(await asA.api("/api/instances/projectTypes/edit.php", { formData: formData({ projectsTypes_id: a.projectTypeId, projectsTypes_startStatus: returned }) }))).toBe(false);

  // The full name on the project, in its list of statuses (without the headings), and in the project lists
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("<b>Status: </b>Returned / Past Due");
  expect(page).toContain('text: "Returned\\u0020\\/\\u0020Invoiced"');
  expect(page).not.toContain('text: "Returned"');
  for (const status of [second, returned]) expect((await asA.page(`/project/list.php?status=${status}`)).body).toMatch(new RegExp(`/project/\\?id=${project}" class="projectName[\\s\\S]*Returned / Past Due`));
  const api = (await asA.api("/api/projects/data.php", { id: project })).json.response.project;
  expect(api).toMatchObject({ projectsStatuses_name: "Past Due", projectsStatuses_fullName: "Returned / Past Due" });

  // Reordering keeps them together
  expect(succeeded(await asA.api("/api/instances/projectStatus/editPageRank.php", { order: [paid, closed, invoiced, first, second, returned] }))).toBe(true);
  expect(order(a)).toEqual([closed, paid, first, returned, invoiced, second]);
});

test("statuses named alike are grouped under a heading", async ({ asA, asLimitedA, tenants: { a } }) => {
  const { first, second } = a.projectStatusIds;
  const names = ["Returned / Invoiced", "A/V prep", "returned /Past Due", "Closed / Paid"];
  const [invoiced, prep, pastDue, closed] = [await create(asA, { projectsStatuses_name: names[0], projectsStatuses_pipelineStage: "WON" }), await create(asA, { projectsStatuses_name: names[1] }),
    await create(asA, { projectsStatuses_name: names[2] }), await create(asA, { projectsStatuses_name: names[3] })];
  const project = (await newProject(asA, a)).projects_id;
  await changeStatus(asA, project, pastDue);
  const offers = async () => [...(await asA.page("/instances/projectStatuses.php")).body.matchAll(/groupButton" data-name="([^"]*)" data-statuses="([^"]*)"/g)].map((match) => match.slice(1));
  expect(await offers()).toEqual([["Returned", "Invoiced, Past Due"]]);

  const group = (as: Session, name: string) => as.api("/api/instances/projectStatus/group.php", { name });
  expect(succeeded(await group(asLimitedA, "Returned"))).toBe(false);
  expect(succeeded(await group(asA, "Closed"))).toBe(false);
  const grouped = await group(asA, "Returned");
  expect(succeeded(grouped), grouped.body.slice(0, 500)).toBe(true);
  const heading = grouped.json.response.projectsStatuses_id;
  expect(row(heading)).toMatchObject({ instances_id: a.instanceId, projectsStatuses_name: "Returned", projectsStatuses_parent: null, projectsStatuses_default: 0 });
  expect(row(invoiced)).toMatchObject({ projectsStatuses_name: "Invoiced", projectsStatuses_parent: heading, projectsStatuses_pipelineStage: "WON" });
  expect(row(pastDue)).toMatchObject({ projectsStatuses_name: "Past Due", projectsStatuses_parent: heading });
  expect(order(a)).toEqual([first, second, heading, invoiced, pastDue, prep, closed]);
  expect(statusOf(project)).toBe(pastDue);
  expect(await offers()).toEqual([]);
});

test("a status's projects let go of their assets and take them back, unless they're booked elsewhere since", async ({ asA, tenants: { a } }) => {
  const dates: Dates = { start: "2037-03-01 09:00:00", end: "2037-03-03 17:00:00" };
  const id = await create(asA, { projectsStatuses_name: "On hold" });
  const make = async (name: string, status: number) => {
    const project = (await newProject(asA, a, { projects_name: name })).projects_id;
    dbQuery("UPDATE projects SET projects_dates_deliver_start = ?, projects_dates_deliver_end = ? WHERE projects_id = ?", [dates.start, dates.end, project]);
    expect(succeeded(await changeStatus(asA, project, status))).toBe(true);
    return project;
  };
  const release = (released: string) => edit(asA, id, { projectsStatuses_assetsReleased: released });
  const releases = () => row(id).projectsStatuses_assetsReleased;
  const [held, sibling, rival] = [await make("Held", id), await make("Sibling", id), await make("Rival", a.projectStatusIds.first)];
  const book = (project: number) => assign(asA, a, project, a.spareAssetId);
  const has = (project: number) => bookings(a.spareAssetId).includes(project);
  await book(held);
  await book(rival);
  expect([has(held), has(rival)]).toEqual([true, false]);

  // Off and on again with nothing in the way
  expect(succeeded(await release("on"))).toBe(true);
  expect(releases()).toBe(1);
  expect(succeeded(await release("off"))).toBe(true);
  expect(releases()).toBe(0);
  await book(rival);
  expect(has(rival), "held again").toBe(false);

  // Two projects of the status itself can't both have it back
  await release("on");
  await book(sibling);
  expect(has(sibling)).toBe(true);
  const both = await release("off");
  expect(both.json.error).toMatchObject({ code: "ASSETS-CLASH", clashes: [
    { projects_id: held, projects_name: "Held", assets_id: a.spareAssetId, bookedOn: ["Sibling"] }, { projects_id: sibling, bookedOn: ["Held"] },
  ] });
  expect(releases(), "nothing is saved").toBe(1);

  // Nor can one while another project has it
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [sibling]);
  await book(rival);
  expect(has(rival)).toBe(true);
  expect((await edit(asA, id, { projectsStatuses_name: "Renamed", projectsStatuses_assetsReleased: 0 })).json.error).toMatchObject({ code: "ASSETS-CLASH", clashes: [{ projects_id: held, bookedOn: ["Rival"] }] });
  expect(row(id)).toMatchObject({ projectsStatuses_name: "On hold", projectsStatuses_assetsReleased: 1 });
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [rival]);
  expect(succeeded(await release("off"))).toBe(true);
});

test("statuses are listed with their sub-statuses, reordered, and edited with a preview", async ({ page, browser, asA, tenants: { a, password } }) => {
  const { first, second } = a.projectStatusIds;
  const returned = await create(asA, { projectsStatuses_name: "Returned" });
  const [due, paid] = [await create(asA, { projectsStatuses_name: "Due", projectsStatuses_parent: returned, projectsStatuses_pipelineStage: "WON" }), await create(asA, { projectsStatuses_name: "Paid", projectsStatuses_parent: returned, projectsStatuses_pipelineStage: "WON" })];
  await create(asA, { projectsStatuses_name: "Old", projectsStatuses_retired: 1 });
  const project = (await newProject(asA, a)).projects_id;
  await changeStatus(asA, project, due);

  await page.context().addCookies((await loggedInState(browser, a.users.full.email, password)).cookies);
  await cacheCdn(page.context());
  await page.goto("/instances/projectStatuses.php", { waitUntil: "domcontentloaded" });
  const at = (id: number) => page.locator(`tr[data-statusid="${id}"]`);
  await expect(page.locator("#statusStages .badge")).toHaveText(["Lead · 2", "Opportunity · 0", "Won · 2", "Lost · 0", "Cancelled · 0"]);
  await expect(at(first)).toContainText("New projects start here");
  await expect(at(paid)).toContainText("No projects");
  await expect(at(returned)).toContainText("2 sub-statuses");
  await expect(at(returned).locator(`a[href$="/project/list.php?status=${returned}"]`)).toHaveText("1 project");
  const saved = () => page.waitForResponse(/editPageRank/);
  let save = saved();
  await at(paid).locator(".handle").press("ArrowUp");
  await save;
  expect(order(a).slice(0, 5)).toEqual([first, second, returned, paid, due]);
  save = saved();
  const [from, to] = [await at(returned).locator(".handle").boundingBox(), await at(first).boundingBox()];
  await page.mouse.move(from!.x + 8, from!.y + 8);
  await page.mouse.down();
  await page.mouse.move(to!.x + 20, to!.y + to!.height / 2, { steps: 8 });
  // It ignores the mouse while rows are sliding past each other
  await expect(async () => {
    await page.mouse.move(to!.x + 24, to!.y + 8);
    await page.mouse.move(to!.x + 20, to!.y + 4);
    await expect(page.locator("tr[data-statusid]").first()).toHaveAttribute("data-statusid", String(returned), { timeout: 100 });
  }).toPass();
  await page.mouse.up();
  await save;
  expect(order(a).slice(0, 5), "its sub-statuses move with it").toEqual([returned, paid, due, first, second]);

  // Sub-statuses are under their heading when a project's status is chosen
  await page.goto(`/project/?id=${project}`, { waitUntil: "domcontentloaded" });
  await page.evaluate(() => (window as any).$("#editProjectStatus").trigger("click"));
  const choices = page.locator(".bootbox select");
  await expect(choices).toHaveValue(String(due));
  await expect(choices.locator('optgroup[label="Returned"] option')).toHaveText(["Returned / Paid", "Returned / Due"]);
  await expect(choices.locator("> option")).toHaveCount(2);

  await page.goto("/instances/projectStatuses.php", { waitUntil: "domcontentloaded" });
  await page.locator("#addStatus").click();
  await page.waitForURL(/projectStatusEdit\.php$/, { waitUntil: "domcontentloaded" });
  const pill = page.locator("#statusPill");
  const does = page.locator("#statusDoes");
  await expect(does).toContainText("as leads, not as revenue");
  await expect(does).toContainText("stays booked");
  await page.getByRole("button", { name: "Save" }).click();
  await expect(page.locator("#statusName")).toHaveClass(/is-invalid/);
  await page.locator("#statusName").fill("Called off");
  await page.locator("#statusDescription").fill("Not happening");
  await page.locator(".statusColors label[title=Blue]").click();
  await expect(pill).toHaveText("Called off");
  await expect(pill).toHaveCSS("background-color", "rgb(37, 99, 235)");
  await expect(pill).toHaveCSS("color", "rgb(255, 255, 255)");
  await page.locator("#statusParent").selectOption(String(returned));
  await expect(page.locator("#statusParentHelp")).toContainText('"Returned / Called off"');
  await expect(pill).toHaveText("Returned / Called off");
  await expect(page.locator(`#statusParent option[value="${first}"]`)).toBeDisabled();
  await page.locator("#statusParent").selectOption("");
  await expect(page.locator("#statusEntry")).toHaveText("Called off (Not happening)");
  await page.locator("#statusCustomColor").fill("#ffdd99");
  await expect(page.locator("#statusEvent")).toHaveCSS("color", "rgb(0, 0, 0)");
  await page.locator("#statusStage").selectOption("CANCELLED");
  await expect(page.locator("#statusStageHelp")).toContainText("never count as revenue");
  await page.locator("#statusReleases + label").click();
  await expect(does).toContainText("free for other bookings");
  await page.locator("#statusRetired + label").click();
  await expect(page.locator("#statusEntry")).toHaveText("Not offered");
  await page.locator("#statusDefault + label").click();
  await expect(page.locator("#statusRetired")).not.toBeChecked();
  await page.locator(".select2-selection").click();
  await page.locator(".select2-search__field").fill("ban");
  await page.locator(".select2-results__option .fa-ban").first().click();
  await expect(pill.locator("i.fa-ban")).toBeVisible();
  await page.getByRole("button", { name: "Save" }).click();
  await page.waitForURL(/projectStatuses\.php$/, { waitUntil: "domcontentloaded" });
  const made = page.locator("tr[data-statusid]", { hasText: "Called off" });
  await expect(made).toContainText("Cancelled");
  await expect(made).toContainText("New projects start here");
  await expect(made).toContainText("Releases assets");
  const id = Number(await made.getAttribute("data-statusid"));
  expect(row(id)).toMatchObject({
    projectsStatuses_description: "Not happening", projectsStatuses_fontAwesome: "fas fa-ban", projectsStatuses_backgroundColour: "#ffdd99", projectsStatuses_foregroundColour: "#000000",
    projectsStatuses_pipelineStage: "CANCELLED", projectsStatuses_assetsReleased: 1, projectsStatuses_default: 1, projectsStatuses_retired: 0,
  });
  expect(defaultStatus(a)).toBe(id);

  // Changing whether a status in use releases assets is confirmed, and says why if it can't be
  const release = async () => {
    await page.goto(`/instances/projectStatusEdit.php?id=${due}`, { waitUntil: "domcontentloaded" });
    await page.locator("#statusReleases + label").click();
    await page.getByRole("button", { name: "Save" }).click();
  };
  await release();
  await expect(page.locator(".bootbox")).toContainText("1 project has this status");
  await page.getByRole("button", { name: "Release assets" }).click();
  await page.waitForURL(/projectStatuses\.php$/, { waitUntil: "domcontentloaded" });
  const twin = (await newProject(asA, a, { projects_name: "Twin project" })).projects_id;
  await changeStatus(asA, twin, first);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = '2037-04-01 09:00', projects_dates_deliver_end = '2037-04-02 09:00' WHERE projects_id IN (?, ?)", [project, twin]);
  for (const booked of [project, twin]) await assign(asA, a, booked, a.spareAssetId);
  expect(bookings(a.spareAssetId)).toEqual(expect.arrayContaining([project, twin]));
  await release();
  await expect(page.locator(".bootbox")).toContainText("1 project will hold its equipment and crew again");
  await page.getByRole("button", { name: "Hold assets" }).click();
  await expect(page.locator("#statusClashes li")).toContainText("is also booked on Twin project");
});
