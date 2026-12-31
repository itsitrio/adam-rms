import type { Browser, Locator, Page } from "@playwright/test";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { printedPage } from "../documents";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { assign, expectFinances, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's Quote lens (src/common/libs/QuoteBuilder/quoteLens.php, static-assets/js/quoteBuilderQuote.js): laying out
 * and pricing a quote. It uses the classic endpoints, which have tests of their own, so these are of the lens: that each control
 * makes the change it says, that only those who can have it, and that the totals follow.
 */

const DATES = { start: "2036-12-01 09:00:00", end: "2036-12-01 18:00:00" };

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  state = await loggedInState(browser, a.users.full.email, password);
});
test.beforeEach(({ tenants: { a } }) => {
  setServer("all");
  setBusiness(a.instanceId, "on");
});
test.afterEach(() => resetBetas());

async function open(browser: Browser, project: number): Promise<Page> {
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1500, height: 1000 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(`/project/builder.php?id=${project}`);
  return page;
}
async function ok(session: Session, endpoint: string, params: Params) {
  const { json } = await session.api(endpoint, params);
  expect(json, endpoint).toMatchObject({ result: true });
  return json.response;
}
const one = <T>(sql: string, params: (string | number)[]) => dbQuery<{ v: T }>(sql, params)[0].v;

/** A project with ten of a counted asset at £10.00 each, an asset with a tag, a subrental and a note line, and the heading Audio */
async function show(session: Session, a: Tenant) {
  const project = await newProject(session, a, a.users.full.id, DATES);
  const counted = await newAsset(session, a);
  dbQuery("UPDATE assets SET assets_unserialized = 1, assets_quantity = 20 WHERE assets_id = ?", [counted]);
  await ok(session, "/api/projects/assets/assign.php", { projects_id: project, assets_id: counted });
  const assignment = one<number>("SELECT assetsAssignments_id v FROM assetsAssignments WHERE projects_id = ?", [project]);
  await ok(session, "/api/projects/assets/setQuantity.php", { assetsAssignments_id: assignment, assetsAssignments_quantity: 10 });
  const { projectsQuoteSections_id: audio } = await ok(session, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: "Audio" }) as { projectsQuoteSections_id: number };
  await ok(session, "/api/projects/quote/newLine.php", { projects_id: project, projectsQuoteLines_text: "Tested on site", projectsQuoteLines_price: "5.00", projectsQuoteSections_id: audio });
  await ok(session, "/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_type: 3, payments_amount: "400.00", payments_quantity: 1, payments_date: "2036-12-01", payments_comment: "LED wall panels", payments_supplier: "Some Rental House", payments_cost: "300.00" }) });
  return { project, counted, assignment, audio };
}
const line = (page: Page | Locator, name: string | RegExp) => page.locator(".builderLine", { hasText: name });
const heading = (page: Page, name: string) => page.locator(`.builderSection[data-name="${name}"]`);
/** The names of the lines under a heading */
const under = async (page: Page, name: string) => heading(page, name).locator(".builderLineName").allInnerTexts();
/** Does something, and waits for the lens it makes the server draw */
async function saved(page: Page, action: () => Promise<unknown>) {
  await page.evaluate(() => document.getElementById("builderLens")!.setAttribute("data-old", "1"));
  await action();
  await expect(page.locator("#builderLens:not([data-old]):not(.builderBusy)")).toBeVisible();
}
const menu = async (of: Locator, choice: string) => {
  await of.locator("[data-toggle=dropdown]").first().click();
  await of.locator(".dropdown-menu.show").getByText(choice, { exact: true }).click();
};
/** The lines under each heading of the classic Quote Layout tab, and those under none, by what kind they are and their names */
async function classicBoard(session: Session, project: number) {
  const { body } = await session.page(`/project/?id=${project}`);
  const from = body.indexOf('id="quoteBoard"');
  const board: Record<string, string[]> = {};
  let lines: string[] = [];
  for (const [, heading, name, unplaced] of body.slice(from, body.indexOf("</table>", from)).matchAll(/data-sectionid="\d+" data-name="([^"]*)"|<tr class="quoteRow[^>]*data-name="([^"]*)"|class="(quoteUnplaced)"/g)) {
    if (name === undefined) board[unplaced ? "Unplaced" : heading] = lines = [];
    else lines.push(name);
  }
  return board;
}
const lineMenu = (page: Page, name: string | RegExp, choice: string) => menu(line(page, name).locator(".builderLineMenu"), choice);
/** Changes a value where it is in the line */
async function change(page: Page, name: string | RegExp, field: string, value: string) {
  await line(page, name).locator(`.builderValue[data-field=${field}]`).click();
  const input = line(page, name).locator(".builderCellField");
  if (field === "charge") return saved(page, () => input.selectOption({ label: value }));
  await input.fill(value);
  await saved(page, () => input.press("Enter"));
}
/** Fills in the dialog's only field and presses its button */
async function answer(page: Page, value: string, button = "OK") {
  const dialog = page.locator(".bootbox");
  await dialog.locator("input").first().fill(value);
  await saved(page, () => dialog.getByRole("button", { name: button }).click());
  await expect(dialog).toHaveCount(0);
}

test("a quote is laid out and priced in the lens", async ({ browser, asA, tenants: { a } }) => {
  const { project, assignment, audio } = await show(asA, a);
  const page = await open(browser, project);
  const type = new RegExp(`${a.marker} asset type`);
  const total = (name: string) => page.locator(`#builderTotal-${name} span`).last();
  const check = (id: string) => page.locator(`.builderCheckItem[data-check=${id}]`);
  await expect(line(page, type)).toHaveText(/Equipment[^]*10\s+1 day\s+—\s+£100\.00/);
  await expect(total("costs")).toHaveText("£300.00");
  await expect(total("margin")).toHaveText("£205.00 · 40.6%");
  await expect(check("unplaced")).toContainText("2 lines under no heading");

  await test.step("the filter, and what there is to check before sending", async () => {
    const filter = page.locator("#builderFilter");
    const shown = page.locator(".builderLine:visible .builderLineName");
    const close = async (name: string) => { await heading(page, name).locator(".builderToggle").click(); await expect(heading(page, name).locator(".builderBucket")).toBeHidden(); };
    await close("Audio");
    await filter.fill("tested ON"); // Those under a heading that is shut are found too
    await expect(shown).toHaveText(["Tested on site"]);
    await expect(heading(page, "Unplaced")).toBeHidden();
    await filter.fill(" led wall ");
    await expect(shown).toHaveText(["LED wall panels"]);
    await expect(heading(page, "Audio")).toBeHidden();
    await expect(page.locator(".builderKindName:visible")).toHaveCount(1);
    await change(page, "LED wall panels", "quantity", "2");
    await expect(filter, "it stays through a change").toHaveValue(" led wall ");
    await expect(shown).toHaveText(["LED wall panels"]);
    await filter.fill("nothing like this");
    await expect(shown).toHaveCount(0);
    await filter.fill("");
    await expect(heading(page, "Audio")).toBeVisible();
    await expect(heading(page, "Audio").locator(".builderBucket"), "and is shut again after").toBeHidden();

    await close("Unplaced");
    await filter.fill("tested");
    await check("unplaced").getByRole("button").click();
    await expect(filter).toHaveValue("");
    await expect(page.locator(".builderFound .builderLineName"), "the two lines it is about, and no others").toHaveText([type, "LED wall panels"]);
    await expect(line(page, type)).toBeInViewport();
    await expect(heading(page, "Audio").locator(".builderBucket"), "what it isn't about stays shut").toBeHidden();
    await heading(page, "Audio").locator(".builderToggle").click();
  });

  await test.step("values are changed where they are", async () => {
    await change(page, type, "discount", "10");
    await expect(line(page, type)).toHaveText(/1 day\s+10%\s+£90\.00/);
    await expect(line(page, type).locator("[data-field=discount]"), "the focus stays where it was").toBeFocused();
    await change(page, type, "price", "20");
    await expect(line(page, type)).toHaveText(/Set price: £20\.00 each[^]*Set price\s+10%\s+£180\.00/);
    await change(page, "LED wall panels", "price", "350.50");
    await expect(line(page, "LED wall panels")).toHaveText(/Subrental[^]*2\s+Fixed\s+—\s+£701\.00/);
    expect(dbQuery("SELECT payments_supplier, payments_cost FROM payments WHERE projects_id = ?", [project]), "what the lens doesn't show is kept").toEqual([{ payments_supplier: "Some Rental House", payments_cost: 30000 }]);
    await change(page, "Tested on site", "price", "");
    await expect(line(page, "Tested on site")).toHaveText(/1\s+—\s*$/);
    await expect(total("total")).toHaveText("£881.00");
    // Escape, and a value that isn't allowed, change nothing
    await line(page, type).locator("[data-field=discount]").click();
    await line(page, type).locator(".builderCellField").fill("150");
    await line(page, type).locator(".builderCellField").press("Enter");
    await expect(line(page, type).locator(".builderCellField")).toHaveClass(/is-invalid/);
    await line(page, type).locator(".builderCellField").press("Escape");
    await expect(line(page, type).locator("[data-field=discount]")).toHaveText("10%");
  });

  await test.step("lines are moved from their menus, and the units added to one stay under its heading", async () => {
    await saved(page, () => lineMenu(page, type, "Audio"));
    expect(await under(page, "Audio")).toEqual(["Tested on site", expect.stringMatching(type)]);
    await saved(page, () => lineMenu(page, type, "Up"));
    expect(await under(page, "Audio")).toEqual([expect.stringMatching(type), "Tested on site"]);
    await change(page, type, "quantity", "12");
    await expect(line(page, type)).toHaveCount(1);
    await expect(line(page, type)).toHaveText(/12\s+Set price/);
    expect(dbQuery("SELECT projectsQuoteSections_id s, projectsQuoteAllocations_quantity q FROM projectsQuoteAllocations WHERE assetsAssignments_id = ?", [assignment])).toEqual([{ s: audio, q: 12 }]);
    await lineMenu(page, "LED wall panels", "New heading…");
    await answer(page, "Video");
    expect(await under(page, "Video")).toEqual(["LED wall panels"]);
    await expect(check("unplaced")).toHaveCount(0);
  });

  await test.step("everything else is in the line's form", async () => {
    await lineMenu(page, type, "Edit…");
    const form = page.locator(".builderEditor");
    await form.getByLabel("Comment").fill("Handle with care");
    await form.getByLabel("Charge for").selectOption("Don't charge for it");
    await saved(page, () => form.getByRole("button", { name: "Save" }).click());
    await expect(line(page, type)).toHaveText(/Handle with care[^]*Not charged\s+10%\s+£0\.00/);
    await expect(check("unpriced"), "it is meant to be").toHaveCount(0);
    await change(page, type, "charge", "1 day");
    await expect(line(page, type)).toHaveText(/£216\.00/);
  });

  await test.step("headings and note lines", async () => {
    await page.locator("#builderNewSection").click();
    await answer(page, "Lighting");
    await expect(check("empty")).toContainText("Lighting");
    await menu(heading(page, "Lighting").locator(".builderSectionMenu"), "Rename…");
    await answer(page, "Light & <b>haze</b>");
    await saved(page, () => menu(heading(page, "Light & <b>haze</b>").locator(".builderSectionMenu"), "Move up"));
    await menu(heading(page, "Light & <b>haze</b>").locator(".builderSectionMenu"), "Add note line…");
    await answer(page, "Haze is subject to the venue", "Save");
    expect(await page.locator("#builderSections h3").allInnerTexts()).toEqual(["Audio", "Light & <b>haze</b>", "Video"]);
    expect(await under(page, "Light & <b>haze</b>")).toEqual(["Haze is subject to the venue"]);
    await page.locator("#builderNewNote").click();
    const note = page.locator(".bootbox");
    await note.getByLabel("Text").fill("Haze fluid");
    await note.getByLabel("Heading").selectOption("Video");
    await note.getByLabel("Quantity").fill("3");
    await note.getByLabel("Price each").fill("2.50");
    await saved(page, () => note.getByRole("button", { name: "Save" }).click());
    await expect(line(heading(page, "Video"), "Haze fluid")).toHaveText(/3\s+Fixed\s+£7\.50/);
    await menu(heading(page, "Video").locator(".builderSectionMenu"), "Delete…");
    await saved(page, () => page.locator(".bootbox").getByRole("button", { name: "Delete" }).click());
    expect((await under(page, "Unplaced")).sort()).toEqual(["Haze fluid", "LED wall panels"]);
  });

  await test.step("lines and headings are dragged", async () => {
    await expect(page.locator(".bootbox, .modal-backdrop")).toHaveCount(0);
    /** Until `there`, as it ignores the pointer while what it has just moved is still sliding into place */
    const drag = async (grip: Locator, to: Locator, there: () => Promise<boolean>) => {
      await grip.hover();
      await page.mouse.down();
      const over = (await to.boundingBox())!;
      let nudge = 0;
      await expect(async () => {
        await page.mouse.move(over.x + 40 + (nudge++ % 2), over.y + over.height / 2, { steps: 6 });
        expect(await there()).toBe(true);
      }).toPass({ timeout: 10_000 });
      await page.mouse.up();
    };
    const haze = "Light & <b>haze</b>";
    const names = () => page.locator("#builderSections h3").allInnerTexts();
    await saved(page, () => drag(line(page, "LED wall panels").locator(".builderGrip"), line(page, "Haze is subject"), async () => (await under(page, haze)).length === 2));
    expect((await under(page, haze)).sort()).toEqual(["Haze is subject to the venue", "LED wall panels"]);
    await saved(page, () => drag(heading(page, "Audio").locator(".builderSectionGrip"), heading(page, haze).locator(".builderLine").last(), async () => (await names())[1] === "Audio"));
    expect(await names()).toEqual(["Light & <b>haze</b>", "Audio"]);
  });

  await test.step("several lines at once", async () => {
    for (const name of [type, "LED wall panels", "Haze is subject"]) await line(page, name).locator(".builderCheck").check();
    await expect(page.locator("#builderSelectedCount")).toHaveText("3 lines selected");
    await page.locator("#builderSelectedClear").click();
    await expect(page.locator("#builderSelected")).toBeHidden();
    await expect(page.locator(".builderCheck:checked")).toHaveCount(0);
    for (const name of [type, "LED wall panels", "Haze is subject"]) await line(page, name).locator(".builderCheck").check();
    await page.locator("#builderSelectedDiscount").click();
    await expect(page.locator(".bootbox")).toContainText("1 line can't be discounted");
    await answer(page, "50");
    await expect(line(page, type)).toHaveText(/50%\s+£120\.00/);
    await expect(line(page, "LED wall panels")).toHaveText(/50%\s+£350\.50/);
    expect(one("SELECT assetsAssignments_discount v FROM assetsAssignments WHERE assetsAssignments_id = ?", [assignment])).toBe(50);
    expect(dbQuery("SELECT payments_discount d, payments_amount a, payments_quantity q FROM payments WHERE projects_id = ?", [project])).toEqual([{ d: "50.00", a: 35050, q: 2 }]);

    // Moved together, then one by one
    for (const name of ["LED wall panels", "Haze is subject"]) await line(page, name).locator(".builderCheck").check();
    await saved(page, () => menu(page.locator(".builderSelectedMove"), "Audio"));
    await expect(page.locator("#builderSelected")).toBeHidden();
    const both = await under(page, "Audio");
    expect([both.slice(0, 2), both.slice(2).sort()]).toEqual([[expect.stringMatching(type), "Tested on site"], ["Haze is subject to the venue", "LED wall panels"]]);
    await saved(page, () => lineMenu(page, "LED wall panels", "To the top"));
    await saved(page, () => lineMenu(page, "LED wall panels", "Down"));
    const order = [expect.stringMatching(type), "LED wall panels", "Tested on site", "Haze is subject to the venue"];
    expect(await under(page, "Audio")).toEqual(order);
    expect(await classicBoard(asA, project), "as classic has them").toEqual({ "Light &amp; &lt;b&gt;haze&lt;/b&gt;": [], Audio: order, Unplaced: ["Haze fluid"] });
    await check("empty").getByRole("button").click();
    await expect(page.locator(".builderFound h3")).toHaveText(["Light & <b>haze</b>"]);

    for (const name of ["LED wall panels", "Haze fluid", "Haze is subject"]) await line(page, name).locator(".builderCheck").check();
    await page.locator("#builderSelectedRemove").click();
    await saved(page, () => page.locator(".bootbox").getByRole("button", { name: "Remove" }).click());
    await expect(line(page, /LED|Haze/)).toHaveCount(0);
    await expect(total("total")).toHaveText("£120.00");
  });

  await test.step("how long equipment is charged for", async () => {
    await change(page, type, "price", "");
    await page.locator("#builderPeriodChange").click();
    await page.locator("#builderPeriodDays").fill("3");
    await saved(page, () => page.locator(".bootbox").getByRole("button", { name: "Save" }).click());
    await expect(page.locator("#builderPeriod")).toHaveText("3 days");
    await expect(line(page, type)).toHaveText(/3 days\s+50%\s+£180\.00/);
  });
  await expectFinances(asA, a, project, { subTotal: 36000, discounts: 18000, total: 18000, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 18000, value: 120000, mass: 12 });

  await test.step("on a phone it fits, with the same menus", async () => {
    await page.setViewportSize(PHONE);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), "once the sidebar has slid away").toBe(true);
    const [name, price, total] = await Promise.all([line(page, type).locator(".builderName"), line(page, type).locator(".builderPrice"), page.locator(".builderPhoneTotal")].map((part) => part.boundingBox()));
    expect(name!.width, "names have most of the width").toBeGreaterThan(PHONE.width / 2);
    expect(price!.y, "with the values under them").toBeGreaterThanOrEqual(name!.y + name!.height);
    expect(total!.y + total!.height, "the total is above the app's bar").toBeLessThanOrEqual((await page.locator(".bottom-bar").boundingBox())!.y);
    await expect(line(page, type).locator("[data-field=discount]")).toHaveText("50%");
    await lineMenu(page, type, "Edit…");
    await expect(page.locator(".builderEditor").getByLabel("Discount (%)")).toHaveValue("50");
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  });
  await test.step("a crew line's menu opens the Crew lens, with what has changed since the page was loaded", async () => {
    await ok(asA, "/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00" }), users: ["Crew One"] });
    await saved(page, () => page.evaluate(() => (window as any).quoteLens.refresh()));
    await lineMenu(page, "Stagehand", "Edit in Crew");
    await expect(page.locator("#builderCrewList")).toContainText("Crew One");
    expect(new URL(page.url()).hash).toBe("#crew");
  });
  await page.context().close();
});

test("people only get the controls their permissions let them use", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const { project } = await show(asA, a);
  await ok(asA, "/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00" }), users: ["Crew One"] });
  expect((await assign(asA, a, project, await newAsset(asA, a))).json).toMatchObject({ result: true });
  const lens = async (session: Session, id = project) => (await session.api("/api/projects/builder/quoteLens.php", { projects_id: id })).json;
  const full: string = (await lens(asA)).response.html;
  for (const text of ["builderNewSection", "builderSelectedRemove", "builderPeriodChange", 'data-field="price"', "Stagehand", "builderTotal-margin"]) expect(full).toContain(text);
  // Assets with tags are booked one by one, so only the counted one's line would have a quantity to change: they are one line here, as they are the same type
  expect(full.match(/data-kind="equipment"[^]*?builderQuantity">\s*(\d+)</)![1]).toBe("11");

  const limited: string = (await lens(asLimitedA)).response.html;
  expect(limited).toContain("Tested on site");
  for (const text of ["builderNewSection", "builderSelected", "builderPeriodChange", "builderCheck\"", "data-field=", "builderGrip", "Stagehand", "£400.00", "builderTotal-total", "builderTotal-costs"]) expect(limited).not.toContain(text);

  // Another business's project, and anyone who doesn't have the beta
  expect(await lens(asA, b.projectId)).toMatchObject({ result: false, error: { message: "Cannot find project" } });
  setBusiness(a.instanceId, "off");
  expect(await lens(asA)).toMatchObject({ result: false, error: { code: "BETA-OFF" } });
});

test("equipment is hidden on the quote and stays on the project", async ({ browser, asA, asLimitedA, tenants: { a } }) => {
  const { project, assignment } = await show(asA, a);
  const page = await open(browser, project);
  const type = new RegExp(`${a.marker} asset type`);
  const total = page.locator("#builderTotal-total span").last();
  const hidden = () => one<number>("SELECT assetsAssignments_hidden v FROM assetsAssignments WHERE assetsAssignments_id = ? AND assetsAssignments_deleted = 0", [assignment]);
  /** Which lines the client's quote names */
  const printed = async () => {
    const { body } = await asA.page(`/project/builderPdf.php?id=${project}&type=quote&preview=1&finance=on&assets=on&prices=on&subHires=on`);
    const { text } = printedPage(body);
    return { equipment: text.includes(`${a.marker} asset type`), subrental: text.includes("LED wall panels") };
  };

  await test.step("from a line's menu, beside the one that takes it off the project", async () => {
    expect(await printed()).toEqual({ equipment: true, subrental: true });
    await line(page, type).locator(".builderLineMenu > .btn").click();
    await expect(line(page, type).locator(".dropdown-item").filter({ hasText: /quote|project/ })).toHaveText(["Hide on quote", "Remove from project…"]);
    await saved(page, () => line(page, type).getByText("Hide on quote").click());
    await expect(line(page, type).locator(".badge-warning")).toHaveText("Hidden");
    expect(hidden(), "it is still on the project").toBe(1);
    await expect(total, "and charged for").toHaveText("£505.00");
    expect(await printed()).toEqual({ equipment: false, subrental: true });
    await saved(page, () => lineMenu(page, type, "Show on quote"));
    await expect(line(page, type).locator(".badge-warning")).toHaveCount(0);
    expect(hidden()).toBe(0);
    expect(await printed()).toEqual({ equipment: true, subrental: true });
    await line(page, "LED wall panels").locator(".builderLineMenu > .btn").click();
    await expect(line(page, "LED wall panels").locator(".dropdown-menu.show")).not.toContainText("on quote"); // A subrental is muted instead, which also stops charging for it
    await page.keyboard.press("Escape");
  });

  await test.step("for several lines", async () => {
    const button = page.locator("#builderSelectedHide");
    await line(page, "LED wall panels").locator(".builderCheck").check();
    await expect(button).toBeHidden();
    await line(page, type).locator(".builderCheck").check();
    await expect(button).toHaveText("Hide on quote");
    await saved(page, () => button.click());
    expect(hidden()).toBe(1);
    await line(page, type).locator(".builderCheck").check();
    await expect(button).toHaveText("Show on quote");
    await saved(page, () => button.click());
    expect(hidden()).toBe(0);
  });

  await test.step("some units are split off, and both parts moved to the same heading are one line again", async () => {
    await lineMenu(page, type, "Split…");
    await answer(page, "4", "Split");
    await expect(line(page, type).locator(".builderQuantity")).toHaveText(["4", "6"]);
    expect(await under(page, "Audio")).toHaveLength(2);
    // Hiding is of the whole booking, wherever its units are
    await saved(page, () => menu(line(heading(page, "Audio"), type).locator(".builderLineMenu"), "Hide on quote"));
    await expect(line(page, type).locator(".badge-warning")).toHaveCount(2);
    await saved(page, () => menu(line(heading(page, "Unplaced"), type).locator(".builderLineMenu"), "Audio"));
    await expect(line(page, type)).toHaveCount(1);
    await expect(line(page, type).locator(".builderQuantity")).toHaveText("10");
  });

  await test.step("published names for the whole project, and the length of its dates again", async () => {
    dbQuery("UPDATE assets SET assets_publishedName = 'Wash light' WHERE assets_id = (SELECT assets_id FROM assetsAssignments WHERE assetsAssignments_id = ?)", [assignment]);
    await saved(page, () => page.locator('label[for="builderPublished"]').click());
    await expect(line(page, "Wash light")).toHaveCount(1);
    await saved(page, () => page.locator('label[for="builderPublished"]').click());
    await expect(line(page, "Wash light")).toHaveCount(0);
    await lineMenu(page, type, "Edit…");
    await page.getByLabel("Name to print").selectOption("Published name: Wash light");
    await saved(page, () => page.locator(".builderEditor").getByRole("button", { name: "Save" }).click());
    await expect(line(page, "Wash light")).toHaveCount(1);
    expect(dbQuery("SELECT assetsAssignments_publishedName asset, projects_publishedNames whole FROM assetsAssignments JOIN projects USING (projects_id) WHERE assetsAssignments_id = ?", [assignment]), "this one, not the whole project").toEqual([{ asset: 1, whole: 0 }]);
    await lineMenu(page, "Wash light", "Edit…");
    await page.getByLabel("Name to print").selectOption({ value: "0" });
    await saved(page, () => page.locator(".builderEditor").getByRole("button", { name: "Save" }).click());
    for (const [button, period, price] of [["Save", "2 days", "£200.00"], ["Use the project's dates (1 day)", "1 day", "£100.00"]]) {
      await page.locator("#builderPeriodChange").click();
      await page.locator("#builderPeriodDays").fill("2");
      await saved(page, () => page.locator(".bootbox").getByRole("button", { name: button }).click());
      await expect(page.locator(".bootbox, .modal-backdrop")).toHaveCount(0);
      await expect(page.locator("#builderPeriod")).toHaveText(period);
      await expect(line(page, type).locator(".builderPrice")).toHaveText(price);
    }
  });
  await page.context().close();

  await test.step("someone who can only lay out the quote can hide lines and manage templates, but not remove equipment", async () => {
    const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
    try {
      dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", ["PROJECTS:VIEW,PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", a.positions.limited]);
      const { html } = await ok(asLimitedA, "/api/projects/builder/quoteLens.php", { projects_id: project }) as { html: string };
      expect(html).toContain("builderSelectedHide");
      expect(html).toMatch(/id="builderTemplates" data-manage="1"/);
      expect(html).toMatch(/data-kind="equipment"[^>]*&quot;remove&quot;:null/);
      const { projectsQuoteGroups_id: group } = await ok(asLimitedA, "/api/projects/builder/newGroup.php", { projects_id: project, projectsQuoteGroups_name: "Stage" }) as { projectsQuoteGroups_id: number };
      await ok(asLimitedA, "/api/projects/builder/newSection.php", { projectsQuoteGroups_id: group, projectsQuoteSections_name: "Video" });
      const { projectsQuoteGroupTemplates_id: template } = await ok(asLimitedA, "/api/projects/builder/newGroupTemplate.php", { projectsQuoteGroups_id: group, projectsQuoteGroupTemplates_name: "Layout only" }) as { projectsQuoteGroupTemplates_id: number };
      await ok(asLimitedA, "/api/projects/builder/deleteGroupTemplate.php", { projectsQuoteGroupTemplates_id: template });
    } finally {
      dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
    }
  });
});
