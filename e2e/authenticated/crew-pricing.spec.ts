import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Session, type Tenant, test } from "../tenants";

/**
 * What crew cost, and what the client is charged for them: who can see and set it, what the client's documents show, and
 * the Crew tab's forms. That the Staff lines and running totals follow the crew is checked in project-finance.spec.ts.
 */

const DATES = { start: "2036-10-01 09:00:00", end: "2036-10-02 18:00:00" };
const PRICED = { crewAssignments_quantity: "8", crewAssignments_rateUnit: "hour", crewAssignments_cost: "28.10", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "25" };

async function addCrew(session: Session, t: Tenant, project: number, person: string, fields: Record<string, string>) {
  const added = await session.api("/api/projects/crew/assign.php", {
    instances_id: t.instanceId, formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", ...fields }), users: [person],
  });
  expect(added.json, "adding crew").toMatchObject({ result: true });
  return added.json.response.crewAssignments[0] as number;
}

const crewRow = (id: number) => dbQuery<Record<string, unknown>>("SELECT * FROM crewAssignments WHERE crewAssignments_id = ?", [id])[0];

test("crew costs and prices are only for people who can see the project's payments and the ledger", async ({ asA, asLimitedA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const crew = await addCrew(asA, a, project, "Priced Person", PRICED);
  await asA.api("/api/projects/newPayment.php", { instances_id: a.instanceId, formData: formData({ projects_id: project, payments_type: 4, payments_amount: "50.00", payments_quantity: 1, payments_cost: "41.23", payments_date: "2036-10-01", payments_comment: "By hand" }) });
  const before = crewRow(crew);

  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[actions, ...permissions].join(","), a.positions.limited]);
  const edit = (fields: Record<string, string>) => asLimitedA.api("/api/projects/crew/edit.php", { crewAssignments_id: crew, ...fields });
  const data = async (session = asLimitedA) => (await session.api("/api/projects/data.php", { id: project })).json.response;
  const crewTab = async () => { const { body } = await asLimitedA.page(`/project/?id=${project}`); return body.slice(body.indexOf('id="crew-view"'), body.indexOf('id="log-view"')); };
  const PRICES = ["£281.04", "£35.13"]; // £28.10 plus 25% an hour, for 8 hours
  const COSTS = ["£224.80", "£28.10", "£56.24"]; // and what that costs, and its margin
  try {
    await test.step("crew permissions alone: no money, but everything else can be edited", async () => {
      allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:CREATE", "PROJECTS:PROJECT_CREW:EDIT");
      const seen = await data();
      const [row] = seen.project.crewAssignments;
      for (const field of ["price", "priceMode", "cost", "markupPercent", "markupAmount"]) expect(row, field).not.toHaveProperty(`crewAssignments_${field}`);
      for (const field of ["priceTotal", "costTotal", "margin"]) expect(row, field).not.toHaveProperty(field);
      expect(seen.project).not.toHaveProperty("crewTotals");
      // Nor in the finance lines, where costs used to be sent to anyone who could view the project
      expect(seen.FINANCIALS.payments.staff.ledger.map((line: any) => line.payments_comment)).toEqual(["By hand"]);
      expect(JSON.stringify(seen)).not.toContain("payments_cost");
      const tab = await crewTab();
      expect(tab).toContain("Priced Person");
      for (const amount of [...PRICES, ...COSTS]) expect(tab, amount).not.toContain(amount);

      for (const fields of [{ crewAssignments_price: "1" }, { crewAssignments_cost: "1" }, { crewAssignments_markupPercent: "1" }, { crewAssignments_priceMode: "direct" }, { crewAssignments_quantity: "9" }, { crewAssignments_rateUnit: "flat" }] as Record<string, string>[]) {
        expect((await edit(fields)).json, JSON.stringify(fields)).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
      }
      expect(crewRow(crew)).toEqual(before);
      const refused = await asLimitedA.api("/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", crewAssignments_price: "10" }), users: ["Sneaky Person"] });
      expect(refused.json).toMatchObject({ result: false });
      expect(dbQuery("SELECT 1 FROM crewAssignments WHERE crewAssignments_personName = 'Sneaky Person'")).toEqual([]);
      expect((await edit({ crewAssignments_start: "2036-10-01T08:00", crewAssignments_comment: "Edited" })).json).toMatchObject({ result: true });
      expect(crewRow(crew)).toEqual({ ...before, crewAssignments_start: "2036-10-01 08:00:00", crewAssignments_comment: "Edited" });
    });

    await test.step("payments but not the ledger: the price, not the cost", async () => {
      allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW");
      expect((await edit({ crewAssignments_price: "1" })).json, "viewing isn't setting").toMatchObject({ result: false });
      allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:CREATE");
      const seen = await data();
      expect(seen.project.crewAssignments[0]).toMatchObject({ crewAssignments_price: 3513, priceTotal: 28104 });
      expect(seen.project.crewTotals).toEqual({ price: 28104 });
      for (const field of ["crewAssignments_cost", "crewAssignments_priceMode", "crewAssignments_markupPercent", "costTotal", "margin"]) expect(seen.project.crewAssignments[0], field).not.toHaveProperty(field);
      expect(JSON.stringify(seen)).not.toContain("payments_cost");
      const tab = await crewTab();
      for (const amount of PRICES) expect(tab, amount).toContain(amount);
      for (const amount of COSTS) expect(tab, amount).not.toContain(amount);

      expect((await edit({ crewAssignments_cost: "1" })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
      expect((await edit({ crewAssignments_priceMode: "amount" })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
      // Saving the price as they found it leaves it marked up; changing it sets it by hand
      expect((await edit({ crewAssignments_price: "35.13" })).json).toMatchObject({ result: true });
      expect(crewRow(crew)).toMatchObject({ crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "25.00" });
      expect((await edit({ crewAssignments_price: "40" })).json).toMatchObject({ result: true });
      expect(crewRow(crew)).toMatchObject({ crewAssignments_price: 4000, crewAssignments_priceMode: "direct", crewAssignments_markupPercent: null, crewAssignments_cost: 2810 });
    });
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }

  // The full-access user still gets the costs
  const full = await data(asA);
  expect(full.project.crewTotals).toEqual({ price: 32000, cost: 22480, withoutCost: 0, margin: 9520 });
  expect(full.FINANCIALS.payments.staff.ledger.map((line: any) => line.payments_cost).sort()).toEqual([22480, 4123]);

  // Nobody sees or sets crew money on a project type without finance
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 0 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  try {
    expect((await data(asA)).project.crewAssignments[0]).not.toHaveProperty("crewAssignments_price");
    expect((await asA.api("/api/projects/crew/edit.php", { instances_id: a.instanceId, crewAssignments_id: crew, crewAssignments_price: "1" })).json).toMatchObject({ result: false });
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  }
});

test("quotes and invoices list staff together, without who supplies them", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await addCrew(asA, a, project, "Secret Freelancer", { ...PRICED, crewAssignments_start: "2036-10-02T08:00" });
  const byHand = await asA.api("/api/projects/newPayment.php", { instances_id: a.instanceId, formData: formData({ projects_id: project, payments_type: 4, payments_amount: "50.00", payments_quantity: 2, payments_supplier: "Secret Subcontractor", payments_date: "2036-10-01", payments_comment: "Loaders" }) });
  expect(byHand.json).toMatchObject({ result: true });
  for (const type of ["quote", "invoice"]) {
    const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=${type}&finance=1&prices=1&staff=1`);
    // The PDF is built in the browser from a script, with everything but letters and numbers escaped
    const text = page.body.replace(/\\u([0-9A-Fa-f]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16)));
    expect(text, type).not.toContain("Secret");
    // In date order
    const lines = ["Loaders", "£50.00", "£100.00", "Rigger - 8 hours @ £35.13", "£281.04"].map((shown) => text.indexOf(shown));
    expect(Math.min(...lines), `${type}: ${lines}`).toBeGreaterThan(-1);
    expect(lines).toEqual([...lines].sort((x, y) => x - y));
  }
});

test("adding and pricing crew on the Crew tab, on a phone", async ({ page, asA, tenants: { a, password } }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE instances SET instances_config_laborMarkupPercent = 25 WHERE instances_id = ?", [a.instanceId]);
  try {
    await page.goto(`/project/?id=${project}`);
    await openTab(page, "#crew-view");
    await page.getByRole("button", { name: "Add Crew" }).click();
    const add = page.locator("#addCrewModal");
    await add.locator(".select2-search__field").fill("Journey Rigger");
    await page.locator(".select2-results__option", { hasText: "Add name: Journey Rigger" }).click();
    await add.getByLabel("Role", { exact: true }).fill("Rigger");
    await add.getByLabel("Starts").fill("2036-10-01T08:00");
    await add.getByLabel("Time", { exact: true }).fill("7.5");
    // The business's default markup is filled in, so a cost makes a price
    await add.getByLabel("Cost per hour").fill("28");
    await expect(add.getByLabel("Client price")).toHaveValue("35.00");
    await expect(add.locator(".crewSummary")).toHaveText("Client pays £262.50, costs you £210.00, margin £52.50 (20%)");
    const added = page.waitForEvent("load");
    await add.getByRole("button", { name: "Add", exact: true }).click();
    await added;
  } finally {
    dbQuery("UPDATE instances SET instances_config_laborMarkupPercent = NULL WHERE instances_id = ?", [a.instanceId]);
  }

  const row = page.locator("#crewList tr", { hasText: "Journey Rigger" });
  await expect(row).toContainText("£262.50");
  await expect(page.locator("#crewTotals")).toContainText("£52.50");
  expect(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth), "the page scrolls sideways").toBe(false);

  await row.locator(".editCrewAssignment").click();
  const edit = page.locator("#editCrewModal");
  await expect(edit.getByLabel("Role", { exact: true })).toHaveValue("Rigger");
  await expect(edit.getByLabel("Starts")).toHaveValue("2036-10-01T08:00");
  await expect(edit.getByLabel("Time", { exact: true })).toHaveValue("7.5");
  await expect(edit.getByLabel("Markup")).toHaveValue("25");
  await edit.getByLabel("Charged by").selectOption("day");
  await edit.getByLabel("Time", { exact: true }).fill("2");
  await edit.getByLabel("Price is").selectOption("amount");
  await edit.getByLabel("Markup").fill("12");
  await expect(edit.locator(".crewSummary")).toHaveText("Client pays £80.00, costs you £56.00, margin £24.00 (30%)");
  const saved = page.waitForEvent("load");
  await edit.getByRole("button", { name: "Save" }).click();
  await saved;
  await expect(row).toContainText("£80.00");
  expect(dbQuery("SELECT payments_amount amount, payments_cost cost, payments_comment comment FROM payments WHERE projects_id = ? AND payments_deleted = 0", [project]))
    .toEqual([{ amount: 8000, cost: 5600, comment: "Rigger - 2 days @ £40.00" }]);

  // On the Finance tab the line is the crew's, and leads back to them
  await openTab(page, "#payments-view");
  const line = page.locator("#payments-view tr", { hasText: "Rigger - 2 days" });
  await expect(line.locator(".badge")).toHaveText("From Crew");
  await expect(line.locator(".editPaymentButton, .deletePaymentButton, .paymentCostButton")).toHaveCount(0);
  await line.locator('[title="Edit on the Crew tab"]').click();
  await expect(row).toBeVisible();
});
