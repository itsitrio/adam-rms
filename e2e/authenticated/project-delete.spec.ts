import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, test } from "../tenants";

/** Deleting a project deletes everything under it too, and nothing else */

const DATES = { start: "2033-03-07 09:00", end: "2033-03-09 18:00" };
const deleted = (ids: number[]) =>
  ids.map((id) => dbQuery<{ projects_deleted: number }>("SELECT projects_deleted FROM projects WHERE projects_id = ?", [id])[0].projects_deleted);
const setParent = (id: number, parent: number) => dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [parent, id]);
const deletions = (id: number) =>
  dbQuery<{ n: number }>("SELECT COUNT(*) n FROM auditLog WHERE auditLog_actionType = 'DELETE' AND auditLog_actionTable = 'projects' AND projects_id = ?", [id])[0].n;

test("deleting a project deletes its sub-projects at every level, with a history entry each, and frees their assets", async ({ asA, tenants: { a, b } }) => {
  const make = () => newProject(asA, a, a.users.full.id, DATES);
  // The first is older than the project it ends up under, as when an existing project is moved under a new one
  const older = await make();
  const parent = await make();
  const second = await make();
  const grandchild = await make();
  const unrelated = await make();
  setParent(older, parent);
  setParent(second, parent);
  setParent(grandchild, second);
  // A project of another business is never touched, whatever its parent
  const foreignParent = dbQuery<{ parent: number | null }>("SELECT projects_parent_project_id parent FROM projects WHERE projects_id = ?", [b.subProjectId])[0].parent;
  setParent(b.subProjectId, parent);

  const asset = await newAsset(asA, a);
  await assign(asA, a, grandchild, asset);
  try {
    const response = await asA.api("/api/projects/delete.php", { instances_id: a.instanceId, projects_id: parent });
    expect(response.json, response.body.slice(0, 300)).toMatchObject({ result: true });
    expect(deleted([parent, older, second, grandchild])).toEqual([1, 1, 1, 1]);
    expect(deleted([unrelated, b.subProjectId])).toEqual([0, 0]);
    expect([parent, older, second, grandchild, unrelated, b.subProjectId].map(deletions)).toEqual([1, 1, 1, 1, 0, 0]);
    expect((await assign(asA, a, unrelated, asset)).json, "the sub-project's asset can be booked again").toMatchObject({ result: true });
  } finally {
    dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [foreignParent, b.subProjectId]);
    dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [unrelated]);
  }
});

test("deleting a sub-project leaves its parent, and projects set as each other's parent can be deleted", async ({ asA, tenants: { a } }) => {
  const parent = await newProject(asA, a, a.users.full.id, DATES);
  const sub = await newProject(asA, a, a.users.full.id, DATES);
  setParent(sub, parent);
  expect((await asA.api("/api/projects/delete.php", { instances_id: a.instanceId, projects_id: sub })).json).toMatchObject({ result: true });
  expect(deleted([parent, sub])).toEqual([0, 1]);

  const other = await newProject(asA, a, a.users.full.id, DATES);
  setParent(other, parent);
  setParent(parent, other);
  expect((await asA.api("/api/projects/delete.php", { instances_id: a.instanceId, projects_id: parent })).json).toMatchObject({ result: true });
  expect(deleted([parent, other])).toEqual([1, 1]);
});
