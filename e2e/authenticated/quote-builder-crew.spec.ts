import type { Browser, Page } from "@playwright/test";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { expectFinances, newProject } from "../projects";
import { startSmtp } from "../smtp";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's Crew lens (src/project/twigIncludes/quoteBuilder/crewLens.twig): the same crew as the classic Crew
 * tab, changed with its endpoints, and the roles nobody has yet, which have two of their own (api/projects/builder/crew).
 * What the classic endpoints do is tested with them (crew-pricing.spec.ts, crew-vacancies.spec.ts).
 */

const DATES = { start: "2036-10-01 09:00:00", end: "2036-10-02 18:00:00" };
const PRICED = { crewAssignments_quantity: "8", crewAssignments_rateUnit: "hour", crewAssignments_cost: "20.00", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "50" };

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  resetBetas();
  state = await loggedInState(browser, a.users.full.email, password);
});
test.beforeEach(({ tenants: { a, b } }) => {
  setServer("all");
  for (const t of [a, b]) setBusiness(t.instanceId, "on");
});
test.afterEach(() => resetBetas());

const project = (session: Session, t: Tenant) => newProject(session, t, t.users.full.id, DATES);
const role = (id: number, name: string, fields: Record<string, string> = {}) => formData({ projects_id: id, crewAssignments_role: name, crewAssignments_comment: "", ...fields });
const crewRow = (id: number) => dbQuery<Record<string, unknown>>("SELECT * FROM crewAssignments WHERE crewAssignments_id = ?", [id])[0];
const addRole = async (session: Session, id: number, name: string, fields: Record<string, string> = {}, more: Params = {}) => (await session.api("/api/projects/builder/crew/addRole.php", { formData: role(id, name, fields), ...more })).json;
const fill = async (session: Session, id: number, person: string) => (await session.api("/api/projects/builder/crew/fill.php", { crewAssignments_id: id, person })).json;
async function person(session: Session, id: number, name: string, as: string, fields: Record<string, string> = {}): Promise<number> {
  const { json } = await session.api("/api/projects/crew/assign.php", { formData: role(id, as, fields), users: [name] });
  expect(json).toMatchObject({ result: true });
  return json.response.crewAssignments[0];
}
/** The lens in the builder's page, without the rest of it */
const lens = async (session: Session, id: number) => {
  const { body } = await session.page(`/project/builder.php?id=${id}`);
  return body.includes('id="builderCrew"') ? body.slice(body.indexOf('id="builderCrew"')) : null;
};
async function open(browser: Browser, url: string): Promise<Page> {
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1280, height: 900 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(url);
  return page;
}

test("someone adds, fills, edits, orders and removes crew in the lens, and the classic Crew tab has the same", async ({ browser, asA, tenants: { a } }) => {
  const id = await project(asA, a);
  await person(asA, id, "Casey Rigger", "Rigger", { ...PRICED, crewAssignments_start: "2036-10-01T08:00", crewAssignments_end: "2036-10-01T16:00" });
  const page = await open(browser, `/project/builder.php?id=${id}#crew`);
  const reloads = async (act: () => Promise<unknown>) => { await Promise.all([page.waitForEvent("load"), act()]); };
  const row = (name: string) => page.locator("#builderCrewTable tr[data-assignment]", { hasText: name });
  const pick = async (modal: string, name: string) => {
    await page.locator(".select2-search__field:visible").fill(name);
    await page.locator(".select2-results__option", { hasText: name }).first().click();
    await expect(page.locator(modal)).toContainText(name);
  };

  await test.step("what each costs and is charged at", async () => {
    await expect(row("Rigger")).toContainText(/Casey Rigger[^]*8 hours[^]*£160\.00[^]*£20\.00\/hour[^]*£240\.00[^]*Margin £80\.00 \(33\.3%\)[^]*Assigned/);
    await expect(page.locator("#builderCrewTotals")).toContainText(/£160\.00[^]*£240\.00[^]*Margin £80\.00/);
  });

  await test.step("two places nobody has yet", async () => {
    await page.getByRole("button", { name: "Add crew" }).click();
    const add = page.locator("#addCrewModal");
    await add.getByLabel("Places to fill").fill("2");
    await add.getByLabel("Role", { exact: true }).fill("Stagehand");
    await add.getByLabel("Time", { exact: true }).fill("4");
    await add.getByLabel("Cost per hour").fill("10");
    await add.getByLabel("Price is").selectOption("direct");
    await add.getByLabel("Client price").fill("15");
    await reloads(() => add.getByRole("button", { name: "Add", exact: true }).click());
    await expect(row("Stagehand")).toHaveCount(2);
    await expect(row("Stagehand").first()).toContainText(/Assign…[^]*4 hours[^]*£60\.00[^]*Unfilled/);
    await expect(page.locator("#builderCrewTotals")).toContainText(/£240\.00[^]*£360\.00/);
  });

  await test.step("one is given to someone, who is told, and its price stays", async () => {
    await row("Stagehand").first().getByRole("button", { name: "Assign…" }).click();
    await expect(page.locator("#builderCrewFillModal")).toContainText("Assign Stagehand");
    await page.locator("#builderCrewFillModal .select2-selection").click();
    const [{ name }] = dbQuery<{ name: string }>("SELECT CONCAT(users_name1, ' ', users_name2) name FROM users WHERE users_userid = ?", [a.users.limited.id]);
    await pick("#builderCrewFillModal", name);
    await reloads(() => page.locator("#builderCrewFillModal").getByRole("button", { name: "Assign", exact: true }).click());
    await expect(row(name)).toContainText(/Stagehand[^]*£60\.00[^]*Assigned/);
    await expect(row("Unfilled")).toHaveCount(1);
    expect(dbQuery("SELECT users_userid, crewAssignments_price FROM crewAssignments WHERE projects_id = ? AND users_userid IS NOT NULL", [id])).toEqual([{ users_userid: a.users.limited.id, crewAssignments_price: 1500 }]);
    await expect(page.locator("#builderCrewTotals")).toContainText(/£240\.00[^]*£360\.00/);
  });

  await test.step("whoever has an email address can be written to", async () => {
    const [who] = dbQuery<{ name: string; email: string }>("SELECT CONCAT(users_name1, ' ', users_name2) name, users_email email FROM users WHERE users_userid = ?", [a.users.limited.id]);
    const [{ name }] = dbQuery<{ name: string }>("SELECT projects_name name FROM projects WHERE projects_id = ?", [id]);
    await page.getByRole("button", { name: "Email crew" }).click();
    const email = page.locator("#emailCrewModal");
    await expect(email.locator("#builderCrewEmails"), "not Casey, who has no account").toHaveText(`${who.name} <${who.email}>`);
    const link = new URL((await email.getByRole("link", { name: "Launch email client" }).getAttribute("href"))!);
    expect([link.protocol, link.pathname, link.searchParams.get("subject"), link.searchParams.get("bcc")]).toEqual(["mailto:", "", name, who.email]);
    const { body } = await asA.page(`/project/?id=${id}`);
    const classic = body.slice(body.indexOf('id="emailCrewModal"'));
    expect(classic.slice(0, classic.indexOf("</pre>")), "as classic lists them").toContain(`<pre>${who.name} &lt;${who.email}&gt;,`);
    await email.getByRole("button", { name: "Close" }).last().click();
    await expect(email).toBeHidden();
  });

  await test.step("a role is muted, which takes it off the quote, and put back", async () => {
    const muted = () => dbQuery("SELECT crewAssignments_muted crew, payments_muted payment FROM crewAssignments LEFT JOIN payments USING (payments_id) WHERE crewAssignments.projects_id = ? AND crewAssignments_role = 'Stagehand' ORDER BY users_userid IS NULL", [id]);
    const bar = page.locator("#purchaseBar");
    const finances = (staff: number) => expectFinances(asA, a, id, { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff, grandTotal: staff, value: 0, mass: 0 });
    await row("Assigned").filter({ hasText: "Stagehand" }).locator(".purchaseLineCheck").check();
    await expect(page.locator("#purchaseBarCount")).toHaveText("1 line selected");
    await reloads(() => bar.getByRole("button", { name: "Mute", exact: true }).click());
    await expect(row("Muted")).toContainText(/Stagehand[^]*Assigned[^]*Muted/);
    await expect(page.locator("#builderCrewTotals")).toContainText(/£300\.00[^]*Muted crew aren't in the price|Muted crew aren't in the price[^]*£300\.00/);
    await expect(page.locator("#builderTotal-staff"), "as the Quote lens has it").toContainText("£300.00");
    expect(muted(), "only the one selected").toEqual([{ crew: 1, payment: 1 }, { crew: 0, payment: 0 }]);
    await finances(30000);
    const { body } = await asA.page(`/project/?id=${id}`);
    const tab = body.slice(body.indexOf('id="crewList"'), body.indexOf("Crew Role Vacancies"));
    expect(tab.match(/class="purchaseMuted"[^]*?<\/tr>/g), "as the classic tab has it").toEqual([expect.stringMatching(/Stagehand[^]*>Muted</)]);
    await row("Muted").locator(".purchaseLineCheck").check();
    await reloads(() => bar.getByRole("button", { name: "Unmute" }).click());
    await expect(row("Muted")).toHaveCount(0);
    expect(muted()).toEqual([{ crew: 0, payment: 0 }, { crew: 0, payment: 0 }]);
    await finances(36000);
  });

  await test.step("edited", async () => {
    await row("Casey Rigger").getByRole("button", { name: "Edit Rigger" }).click();
    const edit = page.locator("#editCrewModal");
    await edit.getByLabel("Role", { exact: true }).fill("Head rigger");
    await edit.getByLabel("Time", { exact: true }).fill("10");
    await reloads(() => edit.getByRole("button", { name: "Save" }).click());
    await expect(row("Casey Rigger")).toContainText(/Head rigger[^]*10 hours[^]*£200\.00[^]*£300\.00/);
  });

  await test.step("dragged to the end", async () => {
    const saved = page.waitForResponse("**/projects/crew/sortRank.php");
    await row("Casey Rigger").locator(".handle").dragTo(row("Unfilled"), { targetPosition: { x: 20, y: 40 } });
    expect(await (await saved).json()).toMatchObject({ result: true });
    await page.reload();
    await expect(page.locator("#builderCrewTable tr[data-assignment]").last()).toContainText("Casey Rigger");
  });

  await test.step("and the unfilled one taken off", async () => {
    await row("Unfilled").getByRole("button", { name: "Remove" }).click();
    await expect(page.locator(".bootbox")).toContainText("Remove this role and take its price off the quote?");
    await reloads(() => page.locator(".bootbox-accept").click());
    await expect(page.locator("#builderCrewTable tr[data-assignment]")).toHaveCount(2);
    await expect(page.locator("#builderCrewTotals")).toContainText("£360.00");
    await expect(page.locator("#builderTotal-staff"), "as the Quote lens has it").toContainText("£360.00");
  });

  await test.step("it fits a phone", async () => {
    await page.setViewportSize(PHONE);
    await expect(row("Casey Rigger")).toBeVisible();
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), "once the sidebar has slid away").toBe(true);
    expect(await page.locator("#builderCrewTable").evaluate((table) => table.parentElement!.scrollWidth <= table.parentElement!.clientWidth), "nor does the table scroll").toBe(true);
  });
  await page.context().close();

  resetBetas();
  const { body } = await asA.page(`/project/?id=${id}`);
  const tab = body.slice(body.indexOf('id="crewList"'), body.indexOf("Crew Role Vacancies")).replace(/<[^>]*>/g, " ");
  expect(tab).toMatch(/Stagehand[^]*4 hours[^]*£60\.00[^]*Head rigger[^]*Casey Rigger[^]*10 hours[^]*£300\.00[^]*Total[^]*£240\.00[^]*£360\.00/);
});

test("the lens and its amounts are only for those the classic tab gives them to", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  await person(asA, id, "Casey Rigger", "Rigger", PRICED);
  const { response } = await addRole(asA, id, "Stagehand", { crewAssignments_quantity: "4", crewAssignments_rateUnit: "hour", crewAssignments_price: "15" });
  const [unfilled] = response.crewAssignments;
  const before = crewRow(unfilled);
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [["PROJECTS:VIEW", ...permissions].join(","), a.positions.limited]);
  const [PRICE, COST, MARGIN] = ["£240.00", "£160.00", "£80.00"];
  try {
    allow();
    expect(await lens(asLimitedA, id)).toBeNull();
    expect((await asLimitedA.page(`/project/builder.php?id=${id}`)).body).not.toContain('href="#crew"');

    allow("PROJECTS:PROJECT_CREW:VIEW");
    let seen = (await lens(asLimitedA, id))!;
    expect(seen).toContain("Casey Rigger");
    expect(seen).toContain("Unfilled");
    for (const hidden of [PRICE, COST, MARGIN, "£60.00", 'id="addCrewModal"', 'id="editCrewModal"', "builderCrewFill", "builderCrewPurchase", "Manage vacancies", 'id="emailCrewModal"', 'class="handle']) expect(seen, hidden).not.toContain(hidden);

    allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_PAYMENTS:VIEW");
    seen = (await lens(asLimitedA, id))!;
    expect(seen).toContain(PRICE);
    for (const hidden of [COST, MARGIN]) expect(seen, hidden).not.toContain(hidden);

    // Filling a role adds someone and changes a line, so it needs both
    for (const permission of ["PROJECTS:PROJECT_CREW:CREATE", "PROJECTS:PROJECT_CREW:EDIT"]) {
      allow("PROJECTS:PROJECT_CREW:VIEW", permission);
      expect(await fill(asLimitedA, unfilled, "Sneaky Person"), permission).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    }
    expect(crewRow(unfilled)).toEqual(before);
    allow("PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:CREATE", "PROJECTS:PROJECT_CREW:EDIT");
    expect(await addRole(asLimitedA, id, "Loader", { crewAssignments_price: "10" }), "a price").toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    expect(await addRole(asLimitedA, id, "Loader")).toMatchObject({ result: true });
    expect(await fill(asLimitedA, unfilled, "Robin Loader")).toMatchObject({ result: true });
    expect(crewRow(unfilled)).toEqual({ ...before, crewAssignments_personName: "Robin Loader" });
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
});

test("its endpoints refuse what they should", async ({ asA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  const added = await addRole(asA, id, "Stagehand", {}, { count: "2" });
  expect(added.response.crewAssignments).toHaveLength(2);
  const [first, second] = added.response.crewAssignments as number[];
  expect(crewRow(first)).toMatchObject({ users_userid: null, crewAssignments_personName: null, crewAssignments_price: null });

  for (const [params, why] of [[{ count: "0" }, "no places"], [{ count: "21" }, "too many"], [{ count: "x" }, "not a number"]] as [Params, string][]) expect(await addRole(asA, id, "Stagehand", {}, params), why).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(await addRole(asA, id, " "), "no role").toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });

  dbQuery("INSERT INTO crewAssignments (projects_id, crewAssignments_role) VALUES (?, 'Unfilled in B')", [b.projectId]);
  const [{ theirs }] = dbQuery<{ theirs: number }>("SELECT MAX(crewAssignments_id) theirs FROM crewAssignments WHERE projects_id = ?", [b.projectId]);
  const before = crewRow(theirs);
  expect(await fill(asA, theirs, "Sneaky Person"), "another business's role").toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(crewRow(theirs)).toEqual(before);
  dbQuery("UPDATE crewAssignments SET crewAssignments_deleted = 1 WHERE crewAssignments_id = ?", [theirs]);
  for (const [who, why] of [["", "nobody"], [String(b.users.limited.id), "another business's user"], [String(a.users.deleted.id), "a deleted account"]]) expect(await fill(asA, first, who), why).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(await fill(asA, first, "Robin Loader")).toMatchObject({ result: true });
  expect(await fill(asA, first, "Someone Else")).toMatchObject({ result: false, error: { code: "FILLED" } });
  expect(crewRow(first)).toMatchObject({ crewAssignments_personName: "Robin Loader" });

  await test.step("without the beta", async () => {
    resetBetas();
    expect(await addRole(asA, id, "Stagehand")).toMatchObject({ result: false, error: { code: "NOT-AVAILABLE" } });
    expect(await fill(asA, second, "Robin Loader")).toMatchObject({ result: false, error: { code: "NOT-AVAILABLE" } });
    expect(crewRow(second)).toMatchObject({ crewAssignments_personName: null });
  });
});

test("whoever a role is given to is emailed, with what else they are on", async ({ asA, tenants: { a } }) => {
  const other = await project(asA, a);
  await person(asA, other, String(a.users.limited.id), "Driver");
  const id = await project(asA, a);
  dbQuery("UPDATE projects SET projects_dates_use_start = ?, projects_dates_use_end = ? WHERE projects_id IN (?, ?)", [DATES.start, DATES.end, id, other]);
  const { response } = await addRole(asA, id, "Stagehand", { crewAssignments_comment: "Bring boots" });
  const smtp = await startSmtp();
  try {
    smtp.config();
    expect(await fill(asA, response.crewAssignments[0], String(a.users.limited.id))).toMatchObject({ result: true });
    const [mail] = dbQuery<{ subject: string; html: string }>("SELECT emailSent_subject subject, emailSent_html html FROM emailSent WHERE users_userid = ? ORDER BY emailSent_id DESC LIMIT 1", [a.users.limited.id]);
    expect(mail.subject).toContain("added you as Stagehand");
    expect(mail.html).toContain("Bring boots");
    expect(mail.html).toContain("(Driver)");
  } finally {
    smtp.unconfig();
    await smtp.stop();
  }
});

test("weekly overtime counts from when a role is filled", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const rules = { crewAssignments_rateUnit: "hour", crewAssignments_cost: "10", crewAssignments_price: "20", crewAssignments_overtimeOverride: JSON.stringify({ weeklyAfter: "40", weeklyMultiplier: "1.5", weeklyCharge: "1" }) };
  const worker = `Weekly Worker ${id}`; // Not one with hours from an earlier run
  await person(asA, id, worker, "Rigger", { ...rules, crewAssignments_quantity: "38", crewAssignments_start: "2036-10-01T08:00" });
  const { response } = await addRole(asA, id, "Rigger", { ...rules, crewAssignments_quantity: "8", crewAssignments_start: "2036-10-02T08:00" });
  const staff = () => dbQuery<{ total: string }>("SELECT SUM(payments_amount) total FROM payments WHERE projects_id = ? AND payments_deleted = 0", [id]).map(({ total }) => Number(total))[0];
  expect(staff()).toBe((38 + 8) * 2000);
  expect(await fill(asA, response.crewAssignments[0], worker)).toMatchObject({ result: true });
  expect(staff(), "6 of the 8 hours are past 40").toBe((38 + 2) * 2000 + 6 * 3000);
  const { json } = await asA.api("/api/projects/data.php", { id });
  expect(json.response.project.crewTotals).toMatchObject({ price: 98000, cost: 49000 });
});

test("vacancies are listed with who is waiting, for a type of project that has them", async ({ asA, asLimitedA, tenants: { a } }) => {
  const seen = (await lens(asA, a.projectId))!;
  const card = seen.slice(seen.indexOf('id="builderVacancies"'));
  expect(card).toContain(`${a.marker} vacancy`);
  expect(card).toContain("1 applicant waiting");
  expect(card).toContain(`/project/crew/applications.php?id=${a.vacantRoleId}`);
  expect(card).toContain(`/project/crew/vacantCrew.php?id=${a.projectId}`);
  const limited = await lens(asLimitedA, a.projectId);
  if (limited) expect(limited).not.toContain("applicant waiting");

  dbQuery("UPDATE projectsTypes SET projectsTypes_config_vacancies = 0 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  try {
    expect(await lens(asA, a.projectId)).not.toContain('id="builderVacancies"');
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_vacancies = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  }
});

test("a labor PO is made from the crew chosen in the lens, and vendors asked for quotes", async ({ browser, asA, tenants: { a } }) => {
  const id = await project(asA, a);
  const crew = await person(asA, id, "Casey Rigger", "Rigger", PRICED);
  await asA.api("/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: 4, payments_amount: "50.00", payments_quantity: 1, payments_date: "2036-10-01", payments_comment: "By hand" }) });
  const page = await open(browser, `/project/builder.php?id=${id}#crew`);
  await expect(page.locator("#builderCrewOther"), "a staff line that isn't crew").toContainText("The quote's labor is £290.00, with £50.00 of staff lines");
  await page.getByLabel("Select Rigger, Casey Rigger").check();
  await page.locator("#builderCrewPurchase").click();
  await expect(page.locator("#purchaseModalLines tbody tr"), "only the crew").toHaveCount(1);
  await expect(page.locator("#purchaseSummary")).toHaveText("This makes 1 purchase order: Labor for Casey Rigger.");
  await page.locator("#purchaseCreate").click();
  await page.waitForURL("**/purchaseOrder.php?id=*");
  await page.goto(`/project/builder.php?id=${id}#crew`);
  await expect(page.locator(`#builderCrewTable tr[data-assignment="${crew}"] .purchaseLinePo`)).toContainText("Draft");

  await test.step("two vendors are asked to quote for the same shift", async () => {
    await page.getByLabel("Select Rigger, Casey Rigger").check();
    await page.locator("#purchaseBar").getByRole("button", { name: "Request quotes" }).click();
    const modal = page.locator("#purchaseModal");
    await expect(modal.getByLabel("Rigger, Casey Rigger"), "though it is on a purchase order already").toBeChecked();
    await expect(page.locator("#purchaseCreate")).toBeDisabled();
    for (const vendor of [`Crew Co ${id}`, `Labor Co ${id}`]) {
      await modal.locator("#purchaseQuoteGroup .select2-selection").click();
      await page.keyboard.type(vendor);
      await page.locator(".select2-results__option--highlighted", { hasText: vendor }).click();
    }
    await expect(page.locator("#purchaseSummary")).toHaveText(`This makes 2 purchase orders: Labor for Crew Co ${id}; Labor for Labor Co ${id}.`);
    await page.locator("#purchaseCreate").click();
    // Several are listed on the classic page's Documents tab, so it goes there
    await expect(page.locator("#projectPurchaseOrders tbody tr")).toHaveCount(3);
    expect(dbQuery("SELECT purchaseOrders_payeeName who, purchaseOrders_status status, purchaseOrderLines_timeQuantity hours, purchaseOrderLines_rate rate FROM purchaseOrders JOIN purchaseOrderLines USING (purchaseOrders_id) WHERE projects_id = ? AND purchaseOrders_status = 'quoteRequested' ORDER BY 1", [id]), "with no word of what it costs now")
      .toEqual([`Crew Co ${id}`, `Labor Co ${id}`].map((who) => ({ who, status: "quoteRequested", hours: "8.000", rate: null })));
    await page.goto(`/project/builder.php?id=${id}#crew`);
    for (const said of ["Other quotes:", `Crew Co ${id}`, `Labor Co ${id}`]) await expect(page.locator(`#builderCrewTable tr[data-assignment="${crew}"] .purchaseLineQuotes`)).toContainText(said);
    expect(crewRow(crew), "what they cost stays until one is chosen").toMatchObject({ crewAssignments_cost: 2000 });
  });

  await page.getByRole("button", { name: "Call Sheet" }).click();
  await expect(page.locator("#callSheetModal")).toContainText("Crew without a start time");
  await page.context().close();
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE projects_id = ?", [id]); // So the first page of the list stays the seeded one
});

// Select2 measures its search box while the dialog is hidden, so it has no width and the placeholder in it can't be seen until someone
// is chosen. Clicking and typing work. It is so on the classic page too, as the dialog is classic's (project/twigIncludes/purchaseOrderFromLines.twig)
test.fixme("the quote request dialog says that vendors can be chosen or names typed", async ({ browser, asA, tenants: { a } }) => {
  const id = await project(asA, a);
  await person(asA, id, "Casey Rigger", "Rigger", PRICED);
  resetBetas();
  const page = await open(browser, `/project/?id=${id}`);
  await page.locator('#nav-bar a[href="#crew-view"]').click();
  await page.locator("#crew-view").getByLabel("Select Rigger, Casey Rigger").check();
  await page.locator("#purchaseBar").getByRole("button", { name: "Request quotes" }).click();
  await expect(page.getByPlaceholder("Choose vendors or type names")).toBeVisible();
  await page.context().close();
});
