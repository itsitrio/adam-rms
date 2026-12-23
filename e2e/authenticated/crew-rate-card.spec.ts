import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Session, type Tenant, test } from "../tenants";

/**
 * The rate card of crew roles, and the overtime engine (crewBreakdown() in src/common/libs/bCMS/crewPricing.php), tested
 * through the API. That the running totals follow overtime is checked in project-finance.spec.ts.
 */

const DATES = { start: "2036-11-01 09:00:00", end: "2036-11-02 18:00:00" };
type Rules = Record<string, string>;
type Line = { key: string; label: string; unit: string; quantity: string; rate: number; total: number };

async function send(session: Session, t: Tenant, endpoint: string, params: Parameters<Session["api"]>[1]) {
  return (await session.api(endpoint, { instances_id: t.instanceId, ...params })).json;
}
async function ok(session: Session, t: Tenant, endpoint: string, params: Parameters<Session["api"]>[1]) {
  const json = await send(session, t, endpoint, params);
  expect(json, `${endpoint} ${JSON.stringify(params)}`).toMatchObject({ result: true });
  return json.response;
}
async function addCrew(session: Session, t: Tenant, project: number, fields: Record<string, string | number>, person = "Rate Card Person") {
  const added = await ok(session, t, "/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", ...fields }), users: [person] });
  return added.crewAssignments[0] as number;
}
const edit = (session: Session, t: Tenant, id: number, fields: Record<string, string | number>) => ok(session, t, "/api/projects/crew/edit.php", { crewAssignments_id: id, ...fields });
const setRules = (session: Session, t: Tenant, rules: Rules) => ok(session, t, "/api/instances/crewRates/overtime.php", { overtime: JSON.stringify(rules) });
const saveRole = async (session: Session, t: Tenant, fields: Record<string, string>) => (await ok(session, t, "/api/instances/crewRates/save.php", fields)).crewRates_id as number;
/** The project's crew as the app gets them, by id */
async function crewOf(session: Session, t: Tenant, project: number) {
  const { project: seen } = await ok(session, t, "/api/projects/data.php", { id: project });
  return new Map<number, any>(seen.crewAssignments.map((crew: any) => [crew.crewAssignments_id, crew]));
}
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM crewAssignments WHERE crewAssignments_id = ?", [id])[0];
const short = (lines: Line[]) => lines.map((line) => [line.key, line.quantity, line.rate, line.total]);

test("the overtime engine", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const tiers: Rules = { dailyAfter: "10", dailyMultiplier: "1.5", doubleAfter: "12", doubleMultiplier: "2" };
  const rate = { crewAssignments_cost: "20.00", crewAssignments_price: "30.00" };
  // [name, fields, rules, price lines as [key, quantity, rate, total], cost total]
  const cases: [string, Record<string, string | number>, Rules | "none", [string, string, number, number][], number | null][] = [
    ["no rules", { ...rate, crewAssignments_quantity: "14" }, "none", [["regular", "14.00", 3000, 42000]], 28000],
    ["under the threshold", { ...rate, crewAssignments_quantity: "10" }, tiers, [["regular", "10.00", 3000, 30000]], 20000],
    ["over the first tier", { ...rate, crewAssignments_quantity: "11.5" }, tiers, [["regular", "10.00", 3000, 30000], ["overtime", "1.50", 4500, 6750]], 24500],
    ["over the second tier", { ...rate, crewAssignments_quantity: "14" }, tiers, [["regular", "10.00", 3000, 30000], ["overtime", "2.00", 4500, 9000], ["doubletime", "2.00", 6000, 12000]], 34000],
    ["the second tier alone", { ...rate, crewAssignments_quantity: "14" }, { doubleAfter: "12", doubleMultiplier: "2.5" }, [["regular", "12.00", 3000, 36000], ["doubletime", "2.00", 7500, 15000]], 34000],
    ["all of it at the overtime rate", { ...rate, crewAssignments_quantity: "4" }, { dailyAfter: "0", dailyMultiplier: "1.5" }, [["overtime", "4.00", 4500, 18000]], 12000],
    ["a minimum call", { ...rate, crewAssignments_quantity: "2.5" }, { ...tiers, minimumHours: "4" }, [["regular", "2.50", 3000, 7500], ["minimum", "1.50", 3000, 4500]], 8000],
    ["a minimum call that's been reached", { ...rate, crewAssignments_quantity: "4" }, { minimumHours: "4" }, [["regular", "4.00", 3000, 12000]], 8000],
    ["meal penalties", { ...rate, crewAssignments_quantity: "8", crewAssignments_mealPenalties: 2 }, { mealCost: "12.50", mealPrice: "15" }, [["regular", "8.00", 3000, 24000], ["meal", "2.00", 1500, 3000]], 18500],
    // The client isn't shown a penalty they aren't charged for
    ["a meal penalty that only costs us", { ...rate, crewAssignments_quantity: "8", crewAssignments_mealPenalties: 1 }, { mealCost: "12.50" }, [["regular", "8.00", 3000, 24000]], 17250],
    ["meal penalties without an amount", { ...rate, crewAssignments_quantity: "8", crewAssignments_mealPenalties: 3 }, tiers, [["regular", "8.00", 3000, 24000]], 16000],
    // £10.03 x 1.5 is £15.045, which is rounded to £15.05 before it's multiplied by the 0.33 hours: £4.9665
    ["rounding", { crewAssignments_price: "10.03", crewAssignments_quantity: "10.33" }, tiers, [["regular", "10.00", 1003, 10030], ["overtime", "0.33", 1505, 497]], null],
    ["a percentage markup", { crewAssignments_cost: "20", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "25", crewAssignments_quantity: "11" }, tiers, [["regular", "10.00", 2500, 25000], ["overtime", "1.00", 3750, 3750]], 23000],
    ["an amount on top", { crewAssignments_cost: "20", crewAssignments_priceMode: "amount", crewAssignments_markupAmount: "8", crewAssignments_quantity: "11" }, tiers, [["regular", "10.00", 2800, 28000], ["overtime", "1.00", 4200, 4200]], 23000],
    ["days", { ...rate, crewAssignments_quantity: "14", crewAssignments_rateUnit: "day", crewAssignments_mealPenalties: 1 }, { ...tiers, mealPrice: "15" }, [["regular", "14.00", 3000, 42000]], 28000],
    ["weeks", { ...rate, crewAssignments_quantity: "1.5", crewAssignments_rateUnit: "week" }, { minimumHours: "4" }, [["regular", "1.50", 3000, 4500]], 3000],
    ["a flat rate", { ...rate, crewAssignments_rateUnit: "flat" }, { minimumHours: "4" }, [["regular", "1.00", 3000, 3000]], 2000],
  ];
  const ids: number[] = [];
  for (const [, fields, rules] of cases) ids.push(await addCrew(asA, a, project, { ...fields, crewAssignments_overtimeOverride: rules === "none" ? rules : JSON.stringify(rules) }));
  const crew = await crewOf(asA, a, project);
  cases.forEach(([name, , , lines, cost], i) => {
    const seen = crew.get(ids[i]);
    const price = lines.reduce((sum, line) => sum + line[3], 0);
    expect(short(seen.breakdown.price), name).toEqual(lines);
    expect({ price: seen.priceTotal, cost: seen.costTotal }, name).toEqual({ price, cost });
    expect(seen.breakdown.cost.reduce((sum: number, line: Line) => sum + line.total, 0), name).toBe(cost ?? 0);
    expect(dbQuery("SELECT payments_amount price, payments_cost cost FROM payments WHERE payments_id = ?", [seen.payments_id]), name).toEqual([{ price, cost }]);
  });
  expect(crew.get(ids[3]).breakdown.price.map((line: Line) => line.label)).toEqual(["Regular hours", "Overtime (1.5x)", "Double time (2x)"]);

  // The quote prints how it's made up, in the Current layout and the boxed ones: what's charged, and never what it costs. A
  // plain line has nothing under it, and without prices only the hours are listed
  const quote = async (options: string) => (await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&preview=1&staff=1${options}`)).body
    .replace(/\\u([0-9A-Fa-f]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16))).replace(/\\x([0-9A-Fa-f]{2})/g, (_, code) => String.fromCharCode(parseInt(code, 16)));
  try {
    for (const layout of ["current", "ruled"]) {
      await ok(asA, a, "/api/instances/editInstanceDocuments.php", { layout });
      const text = await quote("&finance=1&prices=1");
      expect(text.includes("docBlocks.lineTable("), `the ${layout} layout is used`).toBe(layout !== "current");
      for (const shown of ["Double time (2x): 2 hours", "£60.00", "Minimum call (4 hours): 1.5 hours", "Meal penalties: 2", "£420.00"]) expect(text, `${layout}: ${shown}`).toContain(shown);
      expect(text, `${layout}: the cost of overtime`).not.toContain("£40.00");
      expect(text.match(/Regular hours: 14 hours/g), `${layout}: a line with no extras`).toBeNull();
      const unpriced = await quote("");
      expect(unpriced, `${layout} without prices`).toContain("Double time (2x): 2 hours");
      expect(unpriced, `${layout} without prices`).not.toContain("£60.00");
    }
  } finally {
    dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
  }

  const refused: [string, unknown][] = [
    ["not JSON", "lots"], ["hours without a rate", { dailyAfter: "10" }], ["a rate without hours", { doubleMultiplier: "2" }], ["tiers in the wrong order", { ...tiers, doubleAfter: "9" }],
    ["a rate below 1", { dailyAfter: "10", dailyMultiplier: "0.5" }], ["a negative minimum", { minimumHours: "-1" }], ["a price that isn't one", { mealPrice: "lunch" }], ["a list in a rule", { mealPrice: ["1"] }],
  ];
  for (const [name, rules] of refused) {
    expect(await send(asA, a, "/api/projects/crew/edit.php", { crewAssignments_id: ids[0], crewAssignments_overtimeOverride: typeof rules === "string" ? rules : JSON.stringify(rules) }), name).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
  expect(await send(asA, a, "/api/projects/crew/edit.php", { crewAssignments_id: ids[0], crewAssignments_mealPenalties: "1.5" })).toMatchObject({ result: false });
});

test("a crew row uses its own overtime rules, else its role's, else the business's, as they were when it was saved", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const minimum = (hours: string) => ({ minimumHours: hours });
  const stored = (hours: string) => JSON.stringify({ minimumHours: `${hours}.00` });
  try {
    await setRules(asA, a, minimum("3"));
    const plain = await saveRole(asA, a, { crewRates_name: "E2E plain role", crewRates_priceHour: "10" });
    const own = await saveRole(asA, a, { crewRates_name: "E2E strict role", crewRates_priceHour: "10", crewRates_overtime: JSON.stringify(minimum("5")) });
    const none = await saveRole(asA, a, { crewRates_name: "E2E easy role", crewRates_priceHour: "10", crewRates_overtime: "none" });
    const add = (fields: Record<string, string | number>) => addCrew(asA, a, project, { crewAssignments_quantity: "1", ...fields });
    const crew = {
      typed: await add({ crewAssignments_price: "10" }),
      plain: await add({ crewRates_id: plain }),
      own: await add({ crewRates_id: own }),
      none: await add({ crewRates_id: none }),
      override: await add({ crewRates_id: own, crewAssignments_overtimeOverride: JSON.stringify(minimum("7")) }),
      off: await add({ crewRates_id: own, crewAssignments_overtimeOverride: "none" }),
    };
    const totals = async () => {
      const seen = await crewOf(asA, a, project);
      return Object.fromEntries(Object.entries(crew).map(([name, id]) => [name, seen.get(id).priceTotal]));
    };
    const before = { typed: 3000, plain: 3000, own: 5000, none: 1000, override: 7000, off: 1000 };
    expect(await totals()).toEqual(before);
    expect(row(crew.typed)).toMatchObject({ crewAssignments_overtime: stored("3"), crewAssignments_overtimeOverride: null });
    expect(row(crew.off)).toMatchObject({ crewAssignments_overtime: null, crewAssignments_overtimeOverride: "{}" });

    // Changing every rule leaves saved rows alone, until they're saved again: then the row's own rules still win
    await setRules(asA, a, minimum("4"));
    await saveRole(asA, a, { crewRates_id: String(own), crewRates_overtime: JSON.stringify(minimum("6")) });
    expect(await totals()).toEqual(before);
    for (const id of Object.values(crew)) await edit(asA, a, id, { crewAssignments_quantity: "2" });
    expect(await totals()).toEqual({ typed: 4000, plain: 4000, own: 6000, none: 2000, override: 7000, off: 2000 });
    // Taking its own rules off a row goes back to its role's, which outlive the role
    await ok(asA, a, "/api/instances/crewRates/delete.php", { crewRates_id: own });
    await edit(asA, a, crew.override, { crewAssignments_overtimeOverride: "" });
    expect((await totals()).override).toBe(6000);
  } finally {
    await setRules(asA, a, {});
    dbQuery("UPDATE crewRates SET crewRates_deleted = 1 WHERE crewRates_name LIKE 'E2E %'");
  }
});

test("the rate card fills in crew, who keep what they were given", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const markup = (value: string) => ok(asA, a, "/api/instances/editInstance.php", { formData: formData({ instances_config_laborMarkupPercent: value }) });
  try {
    await markup("10");
    const role = await saveRole(asA, a, { crewRates_name: "E2E card role", crewRates_costHour: "20", crewRates_priceHour: "30", crewRates_costDay: "150", crewRates_priceWeek: "900" });
    const listed = (await ok(asA, a, "/api/instances/crewRates/list.php", {})).crewRates;
    expect(listed.at(-1)).toMatchObject({ crewRates_id: role, crewRates_name: "E2E card role", crewRates_costHour: 2000, crewRates_priceHour: 3000, crewRates_costDay: 15000, crewRates_priceDay: null, crewRates_priceWeek: 90000, crewRates_overtime: null });

    const crew = await addCrew(asA, a, project, { crewRates_id: role, crewAssignments_quantity: "8" });
    expect(row(crew)).toMatchObject({ crewRates_id: role, crewAssignments_rateUnit: "hour", crewAssignments_cost: 2000, crewAssignments_price: 3000, crewAssignments_priceMode: "direct" });
    // A change of unit takes the card's rates for that one. Without a price, that's the cost and the default markup
    await edit(asA, a, crew, { crewAssignments_rateUnit: "day", crewAssignments_quantity: "2" });
    expect(row(crew)).toMatchObject({ crewAssignments_cost: 15000, crewAssignments_price: 16500, crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "10.00" });
    await edit(asA, a, crew, { crewAssignments_rateUnit: "week", crewAssignments_quantity: "1" });
    expect(row(crew)).toMatchObject({ crewAssignments_cost: null, crewAssignments_price: 90000, crewAssignments_priceMode: "direct", crewAssignments_markupPercent: null });

    // Anything typed wins, and a price that was typed stays through a change of unit
    const typed = await addCrew(asA, a, project, { crewRates_id: role, crewAssignments_quantity: "8", crewAssignments_price: "33" });
    expect(row(typed)).toMatchObject({ crewAssignments_cost: 2000, crewAssignments_price: 3300 });
    await edit(asA, a, typed, { crewAssignments_rateUnit: "day" });
    expect(row(typed)).toMatchObject({ crewAssignments_cost: 15000, crewAssignments_price: 3300 });

    // Later changes to the card, or deleting the role, change nobody. It can be kept but not chosen again
    const before = row(crew);
    await saveRole(asA, a, { crewRates_id: String(role), crewRates_priceWeek: "1000" });
    await ok(asA, a, "/api/instances/crewRates/delete.php", { crewRates_id: role });
    await edit(asA, a, crew, { crewRates_id: role, crewAssignments_role: "Rigger" });
    expect(row(crew)).toEqual(before);
    expect(await send(asA, a, "/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", crewRates_id: role }), users: ["Nobody"] })).toMatchObject({ result: false });

    for (const mistake of [{ crewRates_name: " " }, { crewRates_name: "E2E mistake", crewRates_priceDay: "lots" }, { crewRates_name: "E2E mistake", crewRates_overtime: "lots" }] as Record<string, string>[]) {
      expect(await send(asA, a, "/api/instances/crewRates/save.php", mistake), JSON.stringify(mistake)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
    }
  } finally {
    await markup("");
    dbQuery("UPDATE crewRates SET crewRates_deleted = 1 WHERE crewRates_name LIKE 'E2E %'");
  }
});

test("costs on the rate card and in overtime are only for people who can see the ledger", async ({ asA, asLimitedA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[actions, ...permissions].join(","), a.positions.limited]);
  const rules = { minimumHours: "4", mealCost: "17.77", mealPrice: "25" };
  try {
    await setRules(asA, a, rules);
    const role = await saveRole(asA, a, { crewRates_name: "E2E secret cost", crewRates_costHour: "21.21", crewRates_priceHour: "30", crewRates_overtime: JSON.stringify(rules) });
    const crew = await addCrew(asA, a, project, { crewRates_id: role, crewAssignments_quantity: "2", crewAssignments_mealPenalties: 1, crewAssignments_overtimeOverride: JSON.stringify(rules) });
    const SECRETS = ["21.21", "2121", "17.77", "1777"];

    allow("BUSINESS:BUSINESS_SETTINGS:VIEW", "BUSINESS:BUSINESS_SETTINGS:EDIT", "PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:CREATE", "PROJECTS:PROJECT_CREW:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:CREATE");
    const seen = {
      page: (await asLimitedA.page("/instances/configuration/rate-card.php")).body,
      list: (await asLimitedA.api("/api/instances/crewRates/list.php")).body,
      project: (await asLimitedA.page(`/project/?id=${project}`)).body,
      data: (await asLimitedA.api("/api/projects/data.php", { id: project })).body,
    };
    for (const [where, body] of Object.entries(seen)) {
      expect(body, where).toContain(where === "data" ? "Rate Card Person" : "E2E secret cost");
      for (const secret of SECRETS) expect(body, `${where} has ${secret}`).not.toContain(secret);
    }
    expect(seen.page).toContain("£30.00");
    expect((await asLimitedA.api("/api/instances/crewRates/save.php", { crewRates_id: role, crewRates_costHour: "1" })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    expect((await asLimitedA.api("/api/instances/crewRates/overtime.php", { overtime: JSON.stringify(rules) })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    // Saving the rules as they see them keeps the cost they don't
    await ok(asLimitedA, a, "/api/instances/crewRates/overtime.php", { overtime: JSON.stringify({ minimumHours: "5", mealPrice: "25" }) });
    expect(JSON.parse(dbQuery<{ rules: string }>("SELECT instances_config_overtime rules FROM instances WHERE instances_id = ?", [a.instanceId])[0].rules)).toEqual({ minimumHours: "5.00", mealCost: 1777, mealPrice: 2500 });
    await edit(asLimitedA, a, crew, { crewAssignments_overtimeOverride: JSON.stringify({ minimumHours: "5", mealPrice: "25" }) });
    expect((await crewOf(asA, a, project)).get(crew)).toMatchObject({ priceTotal: 17500, costTotal: 5 * 2121 + 1777 });
    // Someone they add from the card gets its cost, without them seeing it
    const added = await addCrew(asLimitedA, a, project, { crewRates_id: role, crewAssignments_quantity: "8", crewAssignments_price: "30" });
    expect(row(added)).toMatchObject({ crewAssignments_cost: 2121, crewAssignments_price: 3000 });

    // Without permission to set prices, nothing that changes the total can be changed, and saving doesn't bring in new rules
    allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:EDIT");
    const before = row(added);
    for (const fields of [{ crewAssignments_mealPenalties: "1" }, { crewRates_id: "" }, { crewAssignments_overtimeOverride: "none" }] as Record<string, string>[]) {
      expect((await asLimitedA.api("/api/projects/crew/edit.php", { crewAssignments_id: added, ...fields })).json, JSON.stringify(fields)).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    }
    await saveRole(asA, a, { crewRates_id: String(role), crewRates_overtime: JSON.stringify({ minimumHours: "12" }) });
    await edit(asLimitedA, a, added, { crewAssignments_start: "2036-11-01T08:00", crewAssignments_quantity: "8" });
    expect(row(added)).toEqual({ ...before, crewAssignments_start: "2036-11-01 08:00:00" });
    expect((await crewOf(asLimitedA, a, project)).get(added)).not.toHaveProperty("breakdown");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
    await setRules(asA, a, {});
    dbQuery("UPDATE crewRates SET crewRates_deleted = 1 WHERE crewRates_name LIKE 'E2E %'");
  }
});

test("setting up the rate card and overtime, and using them on the Crew tab", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const reloads = async (click: () => Promise<void>) => { const loaded = page.waitForEvent("load"); await click(); await loaded; };
  try {
    await page.goto("/instances/configuration/rate-card.php");
    const usual = page.locator("#overtimeForm");
    await usual.getByLabel("Overtime after", { exact: true }).fill("10");
    await usual.getByLabel("Overtime is", { exact: true }).fill("1.5");
    await usual.getByLabel("Weekly overtime after").fill("40");
    await usual.getByLabel("Weekly overtime is").fill("2");
    await usual.getByText("Charge weekly overtime to the client").click();
    await usual.getByLabel("Weeks start on").selectOption("Monday");
    await reloads(() => usual.getByRole("button", { name: "Save" }).click());
    await expect(usual.getByLabel("Overtime is", { exact: true })).toHaveValue("1.5");
    await expect(usual.getByLabel("Weekly overtime after")).toHaveValue("40");
    await expect(usual.getByLabel("Charge weekly overtime to the client")).toBeChecked();
    await expect(usual.getByLabel("Weeks start on")).toHaveValue("1");
    await page.getByRole("button", { name: "Add a role" }).click();
    const modal = page.locator("#rateModal");
    await modal.getByLabel("Role", { exact: true }).fill("E2E form role");
    await modal.getByLabel("Cost per hour").fill("20");
    await modal.getByLabel("Client price per hour").fill("30");
    await modal.getByLabel("Client price per week").fill("1,000");
    await modal.getByLabel("Overtime rules").selectOption("own");
    await modal.getByLabel("Minimum call").fill("4");
    await reloads(() => modal.getByRole("button", { name: "Save" }).click());
    const role = page.locator("#rateList tr", { hasText: "E2E form role" });
    await expect(role).toContainText("£1,000.00");
    await expect(role).toContainText("Its own rules");
    await role.locator(".rateEdit").click();
    await expect(modal.getByLabel("Minimum call")).toHaveValue("4");
    await modal.getByLabel("Overtime rules").selectOption("");
    await reloads(() => modal.getByRole("button", { name: "Save" }).click());
    await expect(role).toContainText("Usual rules");

    // Choosing the role fills it in, and the form works overtime out as the server does
    await page.goto(`/project/?id=${project}`);
    await openTab(page, "#crew-view");
    await page.getByRole("button", { name: "Add Crew" }).click();
    const add = page.locator("#addCrewModal");
    await add.locator(".select2-search__field").fill("Overtime Rigger");
    await page.locator(".select2-results__option", { hasText: "Add name: Overtime Rigger" }).click();
    await add.getByLabel("Rate card role").selectOption({ label: "E2E form role" });
    await expect(add.getByLabel("Role", { exact: true })).toHaveValue("E2E form role");
    await expect(add.getByLabel("Cost per hour")).toHaveValue("20.00");
    await add.getByLabel("Charged by").selectOption("week");
    await expect(add.getByLabel("Client price")).toHaveValue("1000.00");
    await expect(add.getByLabel("Meal penalties")).toBeHidden();
    await add.getByLabel("Charged by").selectOption("hour");
    await expect(add.getByLabel("Client price")).toHaveValue("30.00");
    await add.getByLabel("Time", { exact: true }).fill("11.5");
    await expect(add.locator(".crewBreakdown tbody tr")).toHaveText(["Regular hours x 10£300.00£200.00", "Overtime (1.5x) x 1.5£67.50£45.00"]);
    await expect(add.locator(".crewWeekNote")).toHaveText("Enter when they start to count this shift toward weekly overtime.");
    await expect(add.locator(".crewSummary")).toHaveText("Client pays £367.50, costs you £245.00, margin £122.50 (33.3%)");
    // A price that's been typed stays through a change of unit
    await add.getByLabel("Client price").fill("31");
    await add.getByLabel("Charged by").selectOption("day");
    await expect(add.getByLabel("Client price")).toHaveValue("31");
    await add.getByLabel("Charged by").selectOption("hour");
    await add.getByLabel("Client price").fill("30");
    await reloads(() => add.getByRole("button", { name: "Add", exact: true }).click());
    const crew = page.locator("#crewList tr[data-assignment]", { hasText: "Overtime Rigger" });
    await expect(crew).toContainText("£367.50");
    const lines = page.locator("#crewList .crewBreakdownLine");
    await expect(lines).toHaveCount(2);
    await expect(lines.nth(1)).toContainText("Overtime (1.5x)");
    await expect(lines.nth(1)).toContainText("£67.50 at £45.00");

    // Its own rules for one shift, after the usual ones have changed
    await setRules(asA, a, { minimumHours: "12" });
    await page.reload();
    await openTab(page, "#crew-view");
    await crew.locator(".editCrewAssignment").click();
    const form = page.locator("#editCrewModal");
    await expect(form.getByLabel("Rate card role")).toHaveValue(/^\d+$/);
    await expect(form.locator(".crewRulesChanged")).toBeVisible();
    await expect(form.locator(".crewSummary")).toContainText("Client pays £360.00");
    await form.getByLabel("Overtime rules").selectOption("own");
    await form.getByLabel("Meal penalty price").fill("25");
    await form.getByLabel("Meal penalties", { exact: true }).fill("2");
    await expect(form.locator(".crewSummary")).toContainText("Client pays £395.00");
    await reloads(() => form.getByRole("button", { name: "Save" }).click());
    await expect(crew).toContainText("£395.00");
    await expect(crew).toContainText("2 meal penalties");

    // The form looks up what they've worked elsewhere that week. Weekly overtime that isn't charged for is only on our side
    const other = await newProject(asA, a, a.users.full.id, DATES);
    await addCrew(asA, a, other, { crewAssignments_start: "2036-11-03T08:00", crewAssignments_quantity: "5" }, "overtime rigger");
    await crew.locator(".editCrewAssignment").click();
    await form.getByLabel("Meal penalties", { exact: true }).fill("0");
    await form.getByLabel("Weekly overtime after").fill("10");
    await form.getByLabel("Weekly overtime is").fill("2");
    await form.getByLabel("Starts").fill("2036-11-05T08:00");
    await expect(form.locator(".crewWeekNote")).toHaveText("Before this shift they have 5 regular hours that week, including 5 worked elsewhere.");
    await expect(form.locator(".crewBreakdown tbody tr")).toHaveText(["Regular hours x 11.5£345.00£100.00 for 5 hours", "Weekly overtime (2x) x 6.5£260.00"]);
    await reloads(() => form.getByRole("button", { name: "Save" }).click());
    await expect(lines).toHaveCount(2);
    await expect(lines.nth(0)).toContainText("£100.00 at £20.00 for 5 hours");
    await expect(lines.nth(1)).toContainText("Weekly overtime (2x)");
    await expect(crew).toContainText("£345.00");
    await expect(crew).toContainText("£360.00");
  } finally {
    dbQuery("UPDATE crewAssignments SET crewAssignments_deleted = 1 WHERE crewAssignments_personName = 'overtime rigger'");
    await ok(asA, a, "/api/instances/crewRates/overtime.php", { overtime: "", weekStart: "0" });
    dbQuery("UPDATE crewRates SET crewRates_deleted = 1 WHERE crewRates_name LIKE 'E2E %'");
  }
});
