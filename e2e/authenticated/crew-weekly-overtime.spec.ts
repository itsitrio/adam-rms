import { expectFinances, newProject, pipelineStatus } from "../projects";
import { dbQuery, expect, formData, type Session, type Tenant, test } from "../tenants";

/**
 * Weekly overtime (src/common/libs/bCMS/crewWeeks.php): which of a person's hours it is, and that changing one shift
 * works out the rest of their week again, with the Staff lines and running totals of every project they're on.
 * Everyone costs £20 an hour and is charged at £30. Weeks run from Sunday, November 2 2036, unless a test says otherwise.
 */

const DATES = { start: "2036-11-01 09:00:00", end: "2036-11-12 18:00:00" };
type Rules = Record<string, string>;
type Fields = Record<string, string | number>;
const WEEKLY: Rules = { weeklyAfter: "40", weeklyMultiplier: "1.5" };

async function send(session: Session, t: Tenant, endpoint: string, params: Parameters<Session["api"]>[1]) {
  return (await session.api(endpoint, { instances_id: t.instanceId, ...params })).json;
}
async function ok(session: Session, t: Tenant, endpoint: string, params: Parameters<Session["api"]>[1]) {
  const json = await send(session, t, endpoint, params);
  expect(json, `${endpoint} ${JSON.stringify(params)}`).toMatchObject({ result: true });
  return json.response;
}
/** Adds a shift that starts at 8:00 on a day of November 2036, or has no start */
async function shift(session: Session, t: Tenant, project: number, person: string | number, day: number | null, hours: number, fields: Fields = {}) {
  const added = await ok(session, t, "/api/projects/crew/assign.php", {
    users: [String(person)],
    formData: formData({
      projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", crewAssignments_quantity: hours, crewAssignments_cost: "20", crewAssignments_price: "30",
      ...(day === null ? {} : { crewAssignments_start: at(day) }), ...fields,
    }),
  });
  return added.crewAssignments[0] as number;
}
const at = (day: number, time = "08:00") => `2036-11-${String(day).padStart(2, "0")}T${time}`;
const edit = (session: Session, t: Tenant, id: number, fields: Fields) => ok(session, t, "/api/projects/crew/edit.php", { crewAssignments_id: id, ...fields });
const remove = (session: Session, t: Tenant, id: number) => ok(session, t, "/api/projects/crew/unassign.php", { crewAssignments_id: id });
const setRules = (session: Session, t: Tenant, rules: Rules, weekStart = "0") => ok(session, t, "/api/instances/crewRates/overtime.php", { overtime: JSON.stringify(rules), weekStart });
/** The weekly overtime saved on each shift, in hours */
function weekly(...ids: number[]) {
  const rows = dbQuery<{ id: number; hours: string }>(`SELECT crewAssignments_id id, crewAssignments_weeklyOvertime hours FROM crewAssignments WHERE crewAssignments_id IN (${ids.join(",")})`);
  return ids.map((id) => Number(rows.find((row) => row.id === id)?.hours));
}
/** Checks a project's staff total, the running totals, and what its Staff lines cost */
async function money(session: Session, t: Tenant, project: number, price: number, cost: number) {
  await expectFinances(session, t, project, { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: price, grandTotal: price, value: 0, mass: 0 });
  expect(Number(dbQuery<{ cost: number }>("SELECT SUM(payments_cost) cost FROM payments WHERE projects_id = ? AND payments_deleted = 0", [project])[0].cost), "what the Staff lines cost").toBe(cost);
}

// Shifts left by an earlier run, or a failed try, would count
test.beforeEach(() => {
  dbQuery("UPDATE crewAssignments SET crewAssignments_deleted = 1 WHERE crewAssignments_start >= '2036-11-01' AND crewAssignments_start < '2036-12-01'");
});
test.afterEach(async ({ asA, tenants: { a } }) => {
  await setRules(asA, a, {});
});

test("hours past the weekly threshold are overtime, across projects, and any change works the week out again", async ({ asA, tenants: { a } }) => {
  const one = await newProject(asA, a, a.users.full.id, DATES);
  const two = await newProject(asA, a, a.users.full.id, DATES);
  for (const project of [one, two]) await money(asA, a, project, 0, 0);
  await setRules(asA, a, WEEKLY);
  const add = (project: number, day: number, hours: number) => shift(asA, a, project, "Weekly Rigger", day, hours);

  // Added out of order: what counts is when they start. 46 hours, so 6 of Friday's are overtime
  const friday = await add(one, 7, 12);
  const monday = await add(one, 3, 12);
  const tuesday = await add(one, 4, 12);
  expect(weekly(monday, tuesday, friday)).toEqual([0, 0, 0]);
  const thursday = await add(one, 6, 10);
  expect(weekly(monday, tuesday, thursday, friday)).toEqual([0, 0, 0, 6]);
  // It costs us half as much again, but the client's price is the same as without it
  await money(asA, a, one, 46 * 3000, 40 * 2000 + 6 * 3000);

  // A shift on another project pushes this one's into overtime, without a change to this project's price
  const wednesday = await add(two, 5, 8);
  expect(weekly(wednesday, thursday, friday)).toEqual([0, 2, 12]);
  await money(asA, a, one, 46 * 3000, 32 * 2000 + 14 * 3000);
  await money(asA, a, two, 8 * 3000, 8 * 2000);
  expect(dbQuery("SELECT auditLog_actionData data FROM auditLog WHERE auditLog_actionType = 'WEEKLY-OVERTIME' AND projects_id = ? AND auditLog_targetID = ? ORDER BY auditLog_id DESC LIMIT 1", [one, String(friday)]))
    .toEqual([{ data: JSON.stringify({ crewAssignments_weeklyOvertime: "12.00" }) }]);

  // Changing its hours, moving it to the end of the week, out of the week, and back
  await edit(asA, a, wednesday, { crewAssignments_quantity: "4.5" });
  expect(weekly(wednesday, thursday, friday)).toEqual([0, 0, 10.5]);
  await money(asA, a, one, 46 * 3000, 35.5 * 2000 + 10.5 * 3000);
  await edit(asA, a, wednesday, { crewAssignments_start: at(8) });
  expect(weekly(thursday, friday, wednesday)).toEqual([0, 6, 4.5]);
  await money(asA, a, two, 13500, 4.5 * 3000);
  await edit(asA, a, wednesday, { crewAssignments_start: at(9) });
  expect(weekly(thursday, friday, wednesday)).toEqual([0, 6, 0]);
  await money(asA, a, two, 13500, 9000);
  await edit(asA, a, wednesday, { crewAssignments_start: at(5) });
  expect(weekly(wednesday, thursday, friday)).toEqual([0, 0, 10.5]);
  // Days aren't hours, and a comment changes nothing
  await edit(asA, a, wednesday, { crewAssignments_rateUnit: "day" });
  expect(weekly(thursday, friday)).toEqual([0, 6]);
  await edit(asA, a, wednesday, { crewAssignments_rateUnit: "hour", crewAssignments_comment: "Back to hours" });
  expect(weekly(thursday, friday)).toEqual([0, 10.5]);

  // Taking the earliest shift off the crew
  await remove(asA, a, monday);
  expect(weekly(wednesday, thursday, friday)).toEqual([0, 0, 0]);
  await money(asA, a, one, 34 * 3000, 34 * 2000);

  // A cancelled project's hours don't count, or a deleted one's
  await edit(asA, a, wednesday, { crewAssignments_quantity: "10" });
  expect(weekly(friday)).toEqual([4]);
  const [{ status }] = dbQuery<{ status: number }>("SELECT projectsStatuses_id status FROM projects WHERE projects_id = ?", [two]);
  const cancelled = pipelineStatus(a, "CANCELLED");
  await ok(asA, a, "/api/projects/changeStatus.php", { projects_id: two, projectsStatuses_id: cancelled });
  expect(weekly(friday)).toEqual([0]);
  for (const [stage, overtime] of [["WON", 4], ["LOST", 0]] as const) { // Nor when it's the status that moves to another stage
    await ok(asA, a, "/api/instances/projectStatus/edit.php", { formData: formData({ projectsStatuses_id: cancelled, projectsStatuses_pipelineStage: stage }) });
    expect(weekly(friday)).toEqual([overtime]);
  }
  await money(asA, a, one, 34 * 3000, 34 * 2000);
  await ok(asA, a, "/api/projects/changeStatus.php", { projects_id: two, projectsStatuses_id: status });
  expect(weekly(friday)).toEqual([4]);
  await ok(asA, a, "/api/projects/delete.php", { projects_id: two });
  expect(weekly(friday)).toEqual([0]);
  await money(asA, a, one, 34 * 3000, 34 * 2000);
});

test("weekly overtime that's charged to the client is on both sides, and on the quote", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await money(asA, a, project, 0, 0);
  // Daily overtime isn't counted again: 5 shifts of 12 hours are 50 regular and 10 overtime. The minimum call's extra hours aren't worked
  const daily = { dailyAfter: "10", dailyMultiplier: "1.5", minimumHours: "4" };
  await setRules(asA, a, { ...daily, ...WEEKLY, weeklyMultiplier: "1.75", weeklyCharge: "1" });
  const short = await shift(asA, a, project, "Charged Rigger", 2, 1);
  const days: number[] = [];
  for (const day of [3, 4, 5, 6, 7]) days.push(await shift(asA, a, project, "Charged Rigger", day, 12));
  expect(weekly(short, ...days)).toEqual([0, 0, 0, 0, 1, 10]);
  const breakdowns = async () => new Map<number, any>((await ok(asA, a, "/api/projects/data.php", { id: project })).project.crewAssignments.map((crew: any) => [crew.crewAssignments_id, crew.breakdown]));
  const lines = (side: any[]) => side.map((line) => [line.label, line.quantity, line.rate, line.total]);
  let seen = await breakdowns();
  expect(lines(seen.get(days[3]).price)).toEqual([["Regular hours", "9.00", 3000, 27000], ["Overtime (1.5x)", "2.00", 4500, 9000], ["Weekly overtime (1.75x)", "1.00", 5250, 5250]]);
  expect(lines(seen.get(days[4]).cost)).toEqual([["Overtime (1.5x)", "2.00", 3000, 6000], ["Weekly overtime (1.75x)", "10.00", 3500, 35000]]);
  await money(asA, a, project, 4 * 3000 + 39 * 3000 + 10 * 4500 + 11 * 5250, 4 * 2000 + 39 * 2000 + 10 * 3000 + 11 * 3500);
  const quote = async () => (await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&preview=1&staff=1&finance=1&prices=1`)).body.replaceAll("\\u0020", " ");
  expect(await quote()).toContain("Weekly overtime");

  // Not charging for it on one shift is up to that shift. The client's hours are then all at the plain rate, to the penny
  await edit(asA, a, days[3], { crewAssignments_price: "30.03", crewAssignments_quantity: "9.33", crewAssignments_overtimeOverride: JSON.stringify({ ...WEEKLY, weeklyAfter: "35.67" }) });
  seen = await breakdowns();
  expect(lines(seen.get(days[3]).price)).toEqual([["Regular hours", "9.33", 3003, 28018]]);
  expect(lines(seen.get(days[3]).cost)).toEqual([["Regular hours", "4.67", 2000, 9340], ["Weekly overtime (1.5x)", "4.66", 3000, 13980]]);
  // The last shift still has its own rules: 40.33 hours came before it
  expect(weekly(days[4])).toEqual([10]);
  await remove(asA, a, days[4]);
  expect(await quote(), "what the client isn't charged for").not.toContain("Weekly overtime");
  // Without a cost there's nothing to raise
  await edit(asA, a, days[3], { crewAssignments_cost: "" });
  expect(lines((await breakdowns()).get(days[3]).price)).toEqual([["Regular hours", "9.33", 3003, 28018]]);
});

test("whose hours are counted, and in which week", async ({ asA, tenants: { a, b, sharedUser } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await setRules(asA, a, { weeklyAfter: "10", weeklyMultiplier: "2" });
  const name = "Émile Counted";
  const add = (person: string | number, day: number | null, hours: number, fields: Fields = {}) => shift(asA, a, project, person, day, hours, fields);

  // The same typed name in any case, but not another spelling, and not a user with the same name
  const [user] = dbQuery<{ name: string }>("SELECT CONCAT(users_name1, ' ', users_name2) name FROM users WHERE users_userid = ?", [sharedUser.id]);
  const typed = [await add(name, 3, 8), await add(` ${name.toUpperCase()} `, 4, 8), await add("Emile Counted", 4, 8)];
  expect(weekly(...typed)).toEqual([0, 6, 0]);
  const users = [await add(sharedUser.id, 3, 8), await add(user.name, 4, 8), await add(sharedUser.id, 5, 8)];
  expect(weekly(...users)).toEqual([0, 0, 6]);
  // Without a start, they're in no week, until they're given one
  const undated = await add(name, null, 30);
  expect(weekly(undated, typed[1])).toEqual([0, 6]);
  await edit(asA, a, undated, { crewAssignments_start: at(5) });
  expect(weekly(undated)).toEqual([30]);
  await edit(asA, a, undated, { crewAssignments_start: "" });
  expect(weekly(undated, typed[1])).toEqual([0, 6]);

  // Another business's shifts never count, for the same user or the same name
  const theirs = "INSERT INTO crewAssignments (projects_id, users_userid, crewAssignments_personName, crewAssignments_role, crewAssignments_start, crewAssignments_quantity, crewAssignments_rateUnit) VALUES (?, ?, ?, 'E2E other business', '2036-11-02 06:00:00', 50, 'hour')";
  dbQuery(theirs, [b.projectId, sharedUser.id, null]);
  dbQuery(theirs, [b.projectId, null, name]);
  try {
    await edit(asA, a, users[0], { crewAssignments_quantity: "9" });
    await edit(asA, a, typed[0], { crewAssignments_quantity: "9" });
    expect(weekly(users[0], users[2], typed[0], typed[1])).toEqual([0, 7, 0, 7]);
    const hours = (params: Fields) => send(asA, a, "/api/projects/crew/weekHours.php", { projects_id: project, crewAssignments_start: at(8), ...params });
    expect(await hours({ person: sharedUser.id })).toMatchObject({ result: true, response: { hours: "17.00", elsewhere: "0.00" } });
    expect(await hours({ person: name })).toMatchObject({ result: true, response: { hours: "17.00", elsewhere: "0.00" } });
    // The form asks for what comes before a saved shift, and is told how much of it is on other projects but not which
    const other = await newProject(asA, a, a.users.full.id, DATES);
    await shift(asA, a, other, name, 3, 3);
    expect(await hours({ crewAssignments_id: typed[1], crewAssignments_start: at(4) })).toEqual({ result: true, response: { hours: "12.00", worked: "12.00", elsewhere: "3.00" } });
    expect(await hours({ person: name, crewAssignments_start: "" })).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  } finally {
    dbQuery("DELETE FROM crewAssignments WHERE crewAssignments_role = 'E2E other business'");
  }

  // Saturday to Monday, in weeks from Sunday and then from Monday. Changing the day changes nobody until they're next saved
  const weekend = [await add("Weekend Rigger", 8, 8), await add("Weekend Rigger", 9, 8, { crewAssignments_start: at(9, "00:00") }), await add("Weekend Rigger", 10, 8)];
  expect(weekly(...weekend)).toEqual([0, 0, 6]);
  await setRules(asA, a, { weeklyAfter: "10", weeklyMultiplier: "2" }, "1");
  expect(weekly(...weekend)).toEqual([0, 0, 6]);
  for (const id of weekend) await edit(asA, a, id, { crewAssignments_quantity: "8.5" });
  expect(weekly(...weekend)).toEqual([0, 7, 0]);
  expect(await send(asA, a, "/api/instances/crewRates/overtime.php", { overtime: "", weekStart: "7" })).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
});

test("weekly rules come from the shift, its role or the business, and without any nothing changes", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await money(asA, a, project, 0, 0);
  const plain = await shift(asA, a, project, "Ruled Rigger", 3, 60);
  expect(weekly(plain)).toEqual([0]);
  await money(asA, a, project, 60 * 3000, 60 * 2000);
  try {
    // New rules leave saved shifts alone. Their hours count toward later shifts, each of which is judged by its own rules
    await setRules(asA, a, { weeklyAfter: "62", weeklyMultiplier: "1.5" });
    const role = (await ok(asA, a, "/api/instances/crewRates/save.php", { crewRates_name: "E2E weekly role", crewRates_overtime: JSON.stringify({ weeklyAfter: "70", weeklyMultiplier: "2" }) })).crewRates_id as number;
    const later = [
      await shift(asA, a, project, "Ruled Rigger", 4, 8),
      await shift(asA, a, project, "Ruled Rigger", 5, 8, { crewRates_id: role }),
      await shift(asA, a, project, "Ruled Rigger", 6, 8, { crewAssignments_overtimeOverride: "none" }),
      await shift(asA, a, project, "Ruled Rigger", 7, 8, { crewRates_id: role, crewAssignments_overtimeOverride: JSON.stringify({ weeklyAfter: "87", weeklyMultiplier: "3" }) }),
    ];
    expect(weekly(plain, ...later)).toEqual([0, 6, 6, 0, 5]);
    await money(asA, a, project, 92 * 3000, 92 * 2000 + 6 * 1000 + 6 * 2000 + 5 * 4000);
  } finally {
    dbQuery("UPDATE crewRates SET crewRates_deleted = 1 WHERE crewRates_name LIKE 'E2E %'");
  }
  for (const rules of [{ weeklyAfter: "40" }, { weeklyMultiplier: "1.5" }, { ...WEEKLY, weeklyMultiplier: "0.5" }, { ...WEEKLY, weeklyCharge: "sometimes" }] as Rules[]) {
    expect(await send(asA, a, "/api/instances/crewRates/overtime.php", { overtime: JSON.stringify(rules) }), JSON.stringify(rules)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
});

test("hours on other projects are only shown to people who can see costs, and nobody moves a price they can't set", async ({ asA, asLimitedA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[actions, ...permissions].join(","), a.positions.limited]);
  const crew = async () => new Map<number, any>((await ok(asLimitedA, a, "/api/projects/data.php", { id: project })).project.crewAssignments.map((row: any) => [row.crewAssignments_id, row]));
  await setRules(asA, a, { weeklyAfter: "10", weeklyMultiplier: "2" });
  const first = await shift(asA, a, project, "Private Rigger", 3, 10);
  const second = await shift(asA, a, project, "Private Rigger", 4, 8);
  const ask = () => send(asLimitedA, a, "/api/projects/crew/weekHours.php", { projects_id: project, crewAssignments_id: second, crewAssignments_start: at(4) });
  try {
    const prices = ["PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW"];
    allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_PAYMENTS:VIEW", "FINANCE:PAYMENTS_LEDGER:VIEW");
    expect(await ask(), "without permission to add or edit crew").toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    allow(...prices);
    expect(await ask()).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    const seen = (await crew()).get(second);
    expect(seen).not.toHaveProperty("crewAssignments_weeklyOvertime");
    expect(seen.breakdown).toEqual({ price: [expect.objectContaining({ key: "regular", quantity: "8.00" })] });
    allow(...prices, "FINANCE:PAYMENTS_LEDGER:VIEW");
    expect(await ask()).toMatchObject({ result: true, response: { hours: "10.00" } });
    expect((await crew()).get(second)).toHaveProperty("crewAssignments_weeklyOvertime", "8.00");

    // Moving a shift is fine while only its cost changes, and not once the client pays for it
    allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:EDIT");
    await edit(asLimitedA, a, second, { crewAssignments_start: at(2) });
    expect(weekly(second, first)).toEqual([0, 8]);
    for (const id of [first, second]) await edit(asA, a, id, { crewAssignments_overtimeOverride: JSON.stringify({ weeklyAfter: "10", weeklyMultiplier: "2", weeklyCharge: "1" }) });
    expect(await send(asLimitedA, a, "/api/projects/crew/edit.php", { crewAssignments_id: second, crewAssignments_start: at(4) })).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    expect(weekly(second, first)).toEqual([0, 8]);
    await edit(asLimitedA, a, second, { crewAssignments_start: at(2, "09:00") });
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
});
