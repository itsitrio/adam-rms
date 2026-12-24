import fs from "fs";
import path from "path";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { dbQuery, expect, formData, seedTenants, succeeded, test, type Result, type Session, type Tenant } from "../tenants";

/**
 * Project types: what one can be set to, that only its settings can be saved (and by whom), the starter types, and
 * what a type does to new projects, the project list and the business calendar.
 */

type Fields = Parameters<typeof formData>[0];
const EVERYTHING = ["client", "venue", "delivery", "assets", "subrentals", "sales", "crew", "vacancies", "finance", "purchasing", "files", "notes", "subprojects"];
const switches = (on: string[]) => Object.fromEntries(EVERYTHING.map((feature) => [`projectsTypes_config_${feature}`, on.includes(feature) ? 1 : 0]));

const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM projectsTypes WHERE projectsTypes_id = ?", [id])[0];
const edit = (as: Session, id: number, fields: Fields) => as.api("/api/instances/projectTypes/edit.php", { formData: formData({ projectsTypes_id: id, ...fields }) });
async function create(as: Session, fields: Fields): Promise<number> {
  const response = await as.api("/api/instances/projectTypes/new.php", { formData: formData(fields) });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.projectsTypes_id;
}
const newProject = (as: Session, a: Tenant, type: number, more = {}) =>
  as.api("/api/projects/new.php", { projects_name: "Project types by e2e", projects_manager: a.users.full.id, projectsType_id: type, ...more });
const projectRow = (created: Result) =>
  dbQuery<Record<string, any>>("SELECT * FROM projects WHERE projects_id = ?", [created.json.response.projects_id])[0];

// The types and projects made here, away from the other specs, and the seeded type back as it was
let max: { type: number; project: number };
test.beforeEach(async ({ tenants }) => {
  void tenants;
  max = dbQuery<typeof max>("SELECT (SELECT MAX(projectsTypes_id) FROM projectsTypes) type, (SELECT MAX(projects_id) FROM projects) project")[0];
});
test.afterEach(() => {
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id > ?", [max.project]);
  dbQuery("UPDATE projectsTypes SET projectsTypes_deleted = 1 WHERE projectsTypes_id > ?", [max.type]);
  seedTenants();
});

test("a type is made and changed with every field, and bad values are refused", async ({ asA, tenants: { a, b } }) => {
  const id = await create(asA, {
    projectsTypes_name: " Talent ", projectsTypes_description: "Just people", projectsTypes_color: "#7C3AED", projectsTypes_startStatus: a.projectStatusIds.second,
    projectsTypes_default: 1, projectsTypes_retired: 0, ...switches(["client", "crew"]),
  });
  expect(row(id)).toMatchObject({
    instances_id: a.instanceId, projectsTypes_deleted: 0, projectsTypes_name: "Talent", projectsTypes_description: "Just people", projectsTypes_color: "#7c3aed",
    projectsTypes_startStatus: a.projectStatusIds.second, projectsTypes_default: 1, projectsTypes_retired: 0, ...switches(["client", "crew"]),
  });

  expect(succeeded(await edit(asA, id, {
    projectsTypes_name: "Hire", projectsTypes_description: "", projectsTypes_color: "", projectsTypes_startStatus: "", projectsTypes_default: 0, projectsTypes_retired: 1, ...switches(["assets"]),
  }))).toBe(true);
  const edited = { projectsTypes_name: "Hire", projectsTypes_description: null, projectsTypes_color: null, projectsTypes_startStatus: null, projectsTypes_default: 0, projectsTypes_retired: 1, ...switches(["assets"]) };
  expect(row(id)).toMatchObject(edited);

  const bad: Fields[] = [
    { projectsTypes_name: " " }, { projectsTypes_name: "x".repeat(201) }, { projectsTypes_description: "x".repeat(256) },
    { projectsTypes_color: "red" }, { projectsTypes_color: "#12345g" }, { projectsTypes_color: "#123456;" }, { projectsTypes_color: "#123456\n" },
    { projectsTypes_startStatus: b.projectStatusIds.first }, { projectsTypes_startStatus: "1 OR 1=1" }, { projectsTypes_default: 1 }, // It's retired
  ];
  for (const fields of bad) expect(succeeded(await edit(asA, id, fields)), JSON.stringify(fields)).toBe(false);
  expect(row(id)).toMatchObject(edited);
  for (const name of ["", " "]) expect(succeeded(await asA.api("/api/instances/projectTypes/new.php", { formData: formData({ projectsTypes_name: name }) }))).toBe(false);
});

test("only a type's settings can be saved, and deleting one needs its own permission and no projects", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await create(asA, { projectsTypes_name: "Whitelist", instances_id: b.instanceId, projectsTypes_deleted: 1, projectsTypes_id: 999999 });
  expect(id).not.toBe(999999);
  expect(row(id)).toMatchObject({ instances_id: a.instanceId, projectsTypes_deleted: 0 });

  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (more: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},${more}`, a.positions.limited]);
  allow("PROJECTS:PROJECT_TYPES:VIEW,PROJECTS:PROJECT_TYPES:EDIT");
  for (const type of [id, a.projectTypeId]) expect(succeeded(await edit(asLimitedA, type, { projectsTypes_deleted: 1 }))).toBe(false);
  expect(succeeded(await edit(asLimitedA, id, { projectsTypes_name: "Renamed", instances_id: b.instanceId }))).toBe(true);
  expect(row(id)).toMatchObject({ projectsTypes_name: "Renamed", instances_id: a.instanceId, projectsTypes_deleted: 0 });

  allow("PROJECTS:PROJECT_TYPES:VIEW,PROJECTS:PROJECT_TYPES:EDIT,PROJECTS:PROJECT_TYPES:DELETE");
  const used = await edit(asLimitedA, a.projectTypeId, { projectsTypes_deleted: 1 });
  expect(succeeded(used)).toBe(false);
  expect(used.json.error.message).toContain("can't be deleted");
  expect(row(a.projectTypeId).projectsTypes_deleted).toBe(0);
  expect(succeeded(await edit(asLimitedA, id, { projectsTypes_deleted: 1 }))).toBe(true);
  expect(row(id).projectsTypes_deleted).toBe(1);

  // The list offers to delete only those no project uses
  const unused = await create(asA, { projectsTypes_name: "Unused" });
  const list = (await asA.page("/instances/projectTypes.php")).body;
  const listed = (type: number) => list.slice(list.indexOf(`data-typeid="${type}"`)).split("</tr>")[0];
  expect(listed(unused)).toContain("deleteButton");
  expect(listed(a.projectTypeId)).not.toContain("deleteButton");
});

test("one type at most is preselected, and new projects take their type's status but can't take a retired type", async ({ asA, tenants: { a, b } }) => {
  dbQuery("UPDATE projectsTypes SET projectsTypes_default = 1 WHERE projectsTypes_id = ?", [b.projectTypeId]);
  const first = await create(asA, { projectsTypes_name: "First", projectsTypes_default: 1 });
  const second = await create(asA, { projectsTypes_name: "Second", projectsTypes_description: "The second one", projectsTypes_startStatus: a.projectStatusIds.second });
  expect(succeeded(await edit(asA, second, { projectsTypes_default: 1 }))).toBe(true);
  expect([row(first), row(second), row(b.projectTypeId)].map((type) => type.projectsTypes_default)).toEqual([0, 1, 1]);
  const option = async (type: number) => (await asA.page("/project/new.php")).body.match(new RegExp(`<option value="${type}" data-description[^>]*>`))?.[0];
  expect(await option(second)).toMatch(/data-description="The second one" selected/);

  // The type's status, or the business's first if that has been deleted
  expect(projectRow(await newProject(asA, a, second))).toMatchObject({ projectsTypes_id: second, projectsStatuses_id: a.projectStatusIds.second });
  const usual = projectRow(await newProject(asA, a, first)).projectsStatuses_id;
  expect(usual).not.toBe(a.projectStatusIds.second);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE projectsStatuses_id = ?", [a.projectStatusIds.second]);
  expect(projectRow(await newProject(asA, a, second)).projectsStatuses_id).toBe(usual);

  // Retiring the default leaves none
  expect(succeeded(await edit(asA, second, { projectsTypes_retired: 1 }))).toBe(true);
  expect(row(second)).toMatchObject({ projectsTypes_retired: 1, projectsTypes_default: 0 });
  expect(await option(second)).toBeUndefined();
  const refused = await newProject(asA, a, second);
  expect(succeeded(refused)).toBe(false);
  expect(refused.json.error.message).toContain("retired");

  // Nor can a project go under one whose type has no sub-projects
  expect(succeeded(await newProject(asA, a, first, { projects_parent_project_id: a.projectId }))).toBe(true);
  expect(succeeded(await edit(asA, a.projectTypeId, { projectsTypes_config_subprojects: 0 }))).toBe(true);
  expect(succeeded(await newProject(asA, a, first, { projects_parent_project_id: a.projectId }))).toBe(false);
});

test("the starter types are added once", async ({ asA, tenants: { a } }) => {
  await create(asA, { projectsTypes_name: "dry rental" });
  const add = async () => (await asA.api("/api/instances/projectTypes/starters.php")).json.response.added;
  expect(await add()).toEqual(["Full Project", "Talent Only", "Asset Sale", "Internal"]);
  expect(await add()).toEqual([]);
  const added = dbQuery<Record<string, any>>("SELECT * FROM projectsTypes WHERE instances_id = ? AND projectsTypes_deleted = 0 AND projectsTypes_id > ? ORDER BY projectsTypes_id", [a.instanceId, max.type]);
  expect(added.map((type) => type.projectsTypes_name)).toEqual(["dry rental", "Full Project", "Talent Only", "Asset Sale", "Internal"]);
  expect(added[1]).toMatchObject(switches(EVERYTHING));
  expect(added[2]).toMatchObject(switches(["client", "venue", "crew", "vacancies", "finance", "purchasing", "files", "notes"]));
  expect(added[3]).toMatchObject(switches(["client", "delivery", "sales", "finance", "purchasing", "files", "notes"]));
  expect(added[4]).toMatchObject(switches(["assets", "crew", "files", "notes"]));
  for (const type of added.slice(1)) expect(type.projectsTypes_description && type.projectsTypes_color, type.projectsTypes_name).toBeTruthy();
  expect((await asA.page("/instances/projectTypes.php")).body).not.toContain('id="addStarters"');
});

test("the project list and the business calendar narrow to a type", async ({ asA, tenants: { a } }) => {
  const type = await create(asA, { projectsTypes_name: "Filtered", projectsTypes_color: "#db2777" });
  const sub = await create(asA, { projectsTypes_name: "Filtered sub" });
  const dates = { projects_dates_use_start: "2030-01-01 10:00", projects_dates_use_end: "2030-01-02 10:00" };
  const project = projectRow(await newProject(asA, a, type, { projects_name: "Pink project", ...dates })).projects_id;
  await newProject(asA, a, sub, { projects_name: "Pink part", projects_parent_project_id: project });

  const list = (await asA.page(`/project/list.php?type=${type}`)).body;
  // The sidebar links to projects too, so only the list's own links count
  const link = (id: number) => `/project/?id=${id}" class="projectName`;
  expect(list).toContain(link(project));
  expect(list).not.toContain(link(a.projectId));
  expect(list).toContain("Remove filter: Type: Filtered");
  expect(list).toMatch(/color: #db2777;"[^>]*aria-label="Filtered"/);
  // A sub-project's type finds it under its parent
  expect((await asA.page(`/project/list.php?type=${sub}`)).body).toContain(link(project));

  // The sidebar lists projects too, so only what's in the calendar counts. Its fill is still the status's
  const events = async (query: string) => (await asA.page(`/instances/calendar.php${query}`)).body.split("events : [")[1].split("weekNumbers")[0];
  const pink = await events(`?type=${type}`);
  expect(pink).toMatch(/backgroundColor: '#[0-9a-fA-F]{6}',\s*textColor\s*: '#[0-9a-fA-F]{6}',\s*typeColor\s*: '#db2777'/);
  expect(pink).not.toContain(`/project/?id=${a.projectId}'`);
  expect(await events("")).toContain(`/project/?id=${a.projectId}'`);
});

test("the edit page shows what a type's projects get as its switches change", async ({ page, browser, tenants: { a, password } }) => {
  await page.context().addCookies((await loggedInState(browser, a.users.full.email, password)).cookies);
  await cacheCdn(page.context());
  await page.goto("/instances/projectTypeEdit.php", { waitUntil: "domcontentloaded" });
  const toggle = (name: string) => page.locator("label.custom-control-label", { hasText: new RegExp(`^${name}$`) }).click();
  const tabs = page.locator("#typeTabs .badge");
  const documents = page.locator("#typeDocuments");
  await expect(tabs).toHaveText(["Overview", "Assets", "Asset Dispatch", "Quote Layout", "Crew", "Documents", "Finance", "Sub-Projects", "Comments & History"]);
  await expect(documents).toContainText("Purchase ordersOffered");

  // Subrentals, sales and purchasing go off with finance, and come back with it as they were
  await toggle("Sales");
  await toggle("Finance");
  await expect(tabs).toHaveText(["Overview", "Assets", "Asset Dispatch", "Crew", "Documents", "Sub-Projects", "Comments & History"]);
  await expect(page.locator("#feature-subrentals")).not.toBeChecked();
  await expect(page.locator("#feature-subrentals")).toBeDisabled();
  await expect(page.locator("#feature-subrentals-help")).toContainText("Needs Finance");
  await expect(documents).toContainText("Quote and invoiceNot offered: needs Finance");
  await toggle("Finance");
  await expect(page.locator("#feature-subrentals")).toBeChecked();
  await expect(page.locator("#feature-sales")).not.toBeChecked();
  await toggle("Delivery and shipping");
  await toggle("Crew");
  await expect(documents).toContainText("Delivery noteNot offered: needs Delivery and shipping");
  await expect(documents.locator("dd").first().locator(".badge")).toHaveText(["Equipment", "Subrentals"]);

  await page.locator("#typeRetired + label").click();
  await page.locator("#typeDefault + label").click();
  await expect(page.locator("#typeRetired")).not.toBeChecked();
  await page.getByRole("button", { name: "Save" }).click();
  await expect(page.locator("#typeName")).toHaveClass(/is-invalid/);
  await page.locator("#typeName").fill("Made in the browser");
  await page.locator("#typeDescription").fill("For the browser test");
  await page.locator(".typeColors label[title=Teal]").click();
  await page.getByRole("button", { name: "Save" }).click();
  await page.waitForURL(/projectTypes\.php$/, { waitUntil: "domcontentloaded" });
  const made = page.locator("#projectTypes tr", { hasText: "Made in the browser" });
  await expect(made).toContainText("Off: Delivery and shipping, Sales, Crew, Crew vacancies");
  await expect(made.locator(".badge", { hasText: "Default" })).toBeVisible();
  // Vacancies are kept on, for when crew is
  expect(row(Number(await made.getAttribute("data-typeid")))).toMatchObject({
    projectsTypes_color: "#0d9488", projectsTypes_default: 1, projectsTypes_retired: 0, ...switches(EVERYTHING.filter((feature) => !["delivery", "sales", "crew"].includes(feature))),
  });
});

// The data comes from projectTypeHiddenData()
const libs = path.join(__dirname, "..", "..", "src", "common", "libs", "bCMS");
const hiddenDataKnown = fs.readdirSync(libs).some((file) => fs.readFileSync(path.join(libs, file), "utf8").includes("function projectTypeHiddenData("));
test("a part that holds money or bookings can't be turned off while projects use it", async ({ asA, tenants: { a } }) => {
  test.skip(!hiddenDataKnown, "projectTypeHiddenData() isn't there yet");
  for (const off of [["assets"], ["finance"]]) {
    const refused = await edit(asA, a.projectTypeId, switches(EVERYTHING.filter((feature) => !off.includes(feature))));
    expect(succeeded(refused), off.join()).toBe(false);
    expect(refused.json.error.message).toMatch(/still use .*\(\d+ projects?\)/);
  }
  expect(row(a.projectTypeId)).toMatchObject(switches(EVERYTHING));
  expect(succeeded(await edit(asA, a.projectTypeId, switches(EVERYTHING.filter((feature) => feature !== "notes"))))).toBe(true);
  expect((await asA.page(`/instances/projectTypeEdit.php?id=${a.projectTypeId}`)).body).toMatch(/const held = \{[^\n]*"assets":\{"projects":\d+,"blocks":true\}/);
});
