import type { Browser, Page } from "@playwright/test";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL, TEST_USER } from "../env";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, seedTenants, Session, type Tenant, test } from "../tenants";

/**
 * Beta features (src/common/libs/BetaFeatures/BetaFeatures.php): who has one at each of the server's and business's
 * settings, and each person's own choice. Tested with the Quote Builder (src/project/builder.php), the first of them, along
 * with what it shows, and that the classic project page is as it was for everyone without it.
 */

const DATES = { start: "2036-12-01 09:00:00", end: "2036-12-01 18:00:00" };
const BETA = "quote-builder";
const INVITATION = 'betaInvitation';
const TAB = "quoteBuilderTab";
const SWITCH = 'betaSwitch';

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  resetBetas();
  state = await loggedInState(browser, a.users.full.email, password);
});
test.afterEach(() => resetBetas());

const project = (session: Session, a: Tenant) => newProject(session, a, a.users.full.id, DATES);
const choose = async (session: Session, choice: string) => (await session.api("/api/account/betaFeature.php", { beta: BETA, choice })).json;
const settings = async (session: Session, params: Params) => (await session.api("/api/instances/betaFeature.php", { beta: BETA, ...params })).json;

/** What the classic project page and the builder's address give someone */
async function sees(session: Session, id: number) {
  const { body } = await session.page(`/project/?id=${id}`);
  const response = await session.request.get(`/project/builder.php?id=${id}`, { maxRedirects: 0 });
  return { invited: body.includes(INVITATION), tab: body.includes(TAB), switch: body.includes(SWITCH), builder: response.status() === 200 };
}
const NOTHING = { invited: false, tab: false, switch: false, builder: false };
const INVITED = { invited: true, tab: false, switch: true, builder: false };
const OFFERED = { invited: false, tab: false, switch: true, builder: false };
const USING = { invited: false, tab: true, switch: true, builder: true };

async function open(browser: Browser, url: string, viewport = { width: 1280, height: 900 }): Promise<Page> {
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(url);
  return page;
}
/** The tabs someone can see on a project, those under More included */
async function tabs(page: Page) {
  const more = page.locator("#nav-bar .tab-bar-more > .nav-link");
  if (await more.isVisible()) await more.click();
  const names = await page.locator("#nav-bar a:visible:not(.dropdown-toggle)").allInnerTexts();
  if (await more.isVisible()) await more.click();
  return names.map((name) => name.replace(/\s+/g, " ").replace(/ \(\d+\)$/, "").trim());
}

test("it is hidden until the server and the business both turn it on", async ({ asA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  expect(await sees(asA, id)).toEqual(NOTHING);
  const redirect = await asA.request.get(`/project/builder.php?id=${id}`, { maxRedirects: 0 });
  expect(redirect.status()).toBe(302);
  expect(redirect.headers().location).toMatch(new RegExp(`/project/\\?id=${id}$`));
  expect(await choose(asA, "in")).toMatchObject({ result: false, error: { code: "NOT-OFFERED" } });
  expect((await asA.page("/instances/settings.php")).body).not.toContain("Beta features");
  expect(await settings(asA, { mode: "on" })).toMatchObject({ result: false, error: { code: "NOT-AVAILABLE" } });

  // What the business had set does nothing while the server hides it, even retiring classic
  for (const mode of ["on", "only"] as const) {
    setBusiness(a.instanceId, mode);
    expect(await sees(asA, id), mode).toEqual(NOTHING);
  }
  // Available, but the business hasn't turned it on
  setServer("all");
  setBusiness(a.instanceId, "off");
  expect(await sees(asA, id)).toEqual(NOTHING);
  // For chosen businesses, and another is
  setServer("chosen");
  setBusiness(a.instanceId, "on");
  setBusiness(b.instanceId, "on", true);
  expect(await sees(asA, id)).toEqual(NOTHING);
  setBusiness(a.instanceId, "on", true);
  expect(await sees(asA, id)).toEqual(USING);
});

test("someone tries it from the invitation, and switches back", async ({ browser, asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  const page = await open(browser, `/project/?id=${id}`);
  const classic = await tabs(page);
  expect(classic).toEqual(expect.arrayContaining(["Overview", "Add Assets", "Quote Layout", "Crew", "Documents", "Finance"]));

  setServer("all");
  setBusiness(a.instanceId, "offer");
  await page.reload();
  expect(await tabs(page), "the tabs are untouched by the invitation").toEqual(classic);
  await expect(page.locator(".betaInvitation")).toContainText("Try the beta project Quote Builder");
  await page.getByRole("button", { name: "Try the beta" }).click();
  await page.waitForURL(`**/project/builder.php?id=${id}`);
  await expect(page.locator("#quoteBuilderBar")).toContainText("You are using the beta Quote Builder on this project.");
  await expect(page.locator("#nav-bar .nav-link.active")).toContainText("Quote Builder");

  await test.step("the classic page has the builder in place of the four tabs", async () => {
    await page.locator("#nav-bar").getByText("Documents").click();
    await expect(page.locator("#file-view")).toBeVisible();
    const inBeta = await tabs(page);
    expect(inBeta).toEqual(classic.flatMap((name) => (name === "Overview" ? [name, "Quote Builder BETA"] : ["Assets List", "Add Assets", "Quote Layout", "Crew"].includes(name) ? [] : [name])));
    await expect(page.locator(".betaInvitation")).toHaveCount(0);
  });
  await test.step("only for them", async () => {
    expect(await sees(asLimitedA, id)).toEqual(INVITED);
  });
  await test.step("and back", async () => {
    await page.goto(`/project/builder.php?id=${id}`);
    await page.locator("#quoteBuilderSwitchBack").click();
    await page.waitForURL(`**/project/?id=${id}`);
    expect(await tabs(page)).toEqual(classic);
    expect(await sees(asA, id), "they aren't invited again").toEqual(OFFERED);
  });
  await test.step("the account menu turns it on again", async () => {
    await page.locator("[data-toggle=dropdown]:has(~ .dropdown-menu .betaSwitch)").first().click();
    await Promise.all([page.waitForEvent("load"), page.locator(".betaSwitch").click()]);
    await expect(page.locator(".betaSwitch")).toHaveAttribute("aria-checked", "true");
    expect(await sees(asA, id)).toEqual(USING);
  });
  await page.context().close();
});

test("Not now hides the invitation, and only for the person who said it", async ({ browser, asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  setServer("all");
  setBusiness(a.instanceId, "offer");
  const page = await open(browser, `/project/?id=${id}`);
  await page.getByRole("button", { name: "Not now" }).click();
  await expect(page.locator(".betaInvitation")).toHaveCount(0);
  await page.context().close();
  expect(await sees(asA, id)).toEqual(OFFERED);
  expect(await sees(asLimitedA, id)).toEqual(INVITED);
  // They can still turn it on themselves
  expect(await choose(asA, "in")).toMatchObject({ result: true });
  expect(await sees(asA, id)).toEqual(USING);
  expect(await choose(asA, "sideways")).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
});

test("on for everyone starts in the builder, and anyone can switch back", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  setServer("all");
  setBusiness(a.instanceId, "on");
  expect(await sees(asLimitedA, id)).toEqual(USING);
  expect(await choose(asLimitedA, "out")).toMatchObject({ result: true });
  expect(await sees(asLimitedA, id)).toEqual(OFFERED);
  expect(await sees(asA, id)).toEqual(USING);
});

test("it is only offered to the roles or people the business chooses", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  setServer("all");
  expect(await settings(asA, { mode: "offer", to: "roles", ids: [a.positions.limited] })).toMatchObject({ result: true });
  expect(await sees(asA, id)).toEqual(NOTHING);
  expect(await sees(asLimitedA, id)).toEqual(INVITED);
  expect(await choose(asA, "in")).toMatchObject({ result: false, error: { code: "NOT-OFFERED" } });

  expect(await settings(asA, { mode: "offer", to: "people", ids: [a.users.full.id] })).toMatchObject({ result: true });
  expect(await sees(asA, id)).toEqual(INVITED);
  expect(await sees(asLimitedA, id)).toEqual(NOTHING);

  for (const [params, why] of [
    [{ mode: "offer", to: "roles" }, "no roles"],
    [{ mode: "offer", to: "people", ids: [b.users.full.id] }, "another business's person"],
    [{ mode: "offer", to: "roles", ids: [a.positions.full, b.positions.full] }, "another business's role"],
    [{ mode: "offer", to: "somebody" }, "an unknown choice"],
    [{ mode: "sometimes" }, "an unknown mode"],
  ] as [Params, string][]) expect(await settings(asA, params), why).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(await sees(asA, id)).toEqual(INVITED);

  // Whoever it isn't offered to any more is out of it, whatever they chose
  await choose(asA, "in");
  expect(await settings(asA, { mode: "off" })).toMatchObject({ result: true });
  expect(await sees(asA, id)).toEqual(NOTHING);
});

test("the business settings card sets it, and lists who uses it", async ({ browser, asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  setServer("all");
  const page = await open(browser, "/instances/settings.php");
  const card = page.locator("#betaFeatures");
  await expect(card.locator(".betaOffer")).toBeHidden();
  await expect(card.locator("input[name=mode]"), "retiring classic isn't offered yet").toHaveCount(3);
  await card.getByText("Offer it", { exact: false }).first().click();
  await card.locator("#quote-builder-to").selectOption("people");
  await card.locator(`label[for=quote-builder-person-${a.users.limited.id}]`).click();
  await Promise.all([page.waitForEvent("load"), card.getByRole("button", { name: "Save" }).click()]);
  const row = (user: number) => card.locator(`.betaPeople tr[data-user="${user}"]`);
  await expect(row(a.users.full.id)).toContainText("Not offered");
  await expect(row(a.users.limited.id)).toContainText("Offered");
  await expect(row(a.users.limited.id)).toContainText("Never");

  await choose(asLimitedA, "in");
  await asLimitedA.page(`/project/builder.php?id=${id}`);
  await page.reload();
  await expect(card.locator("#quote-builder-to")).toHaveValue("people");
  await expect(row(a.users.limited.id)).toContainText("Using the beta");
  await expect(row(a.users.limited.id)).not.toContainText("Never");
  await choose(asLimitedA, "out");
  await page.reload();
  await expect(row(a.users.limited.id)).toContainText("Tried it, switched back");
  await page.context().close();
});

test("the Quote lens shows a project's lines under its headings and what they come to", async ({ browser, asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  expect((await assign(asA, a, id, await newAsset(asA, a))).json).toMatchObject({ result: true });
  const ok = async (endpoint: string, params: Params) => expect((await asA.api(endpoint, params)).json, endpoint).toMatchObject({ result: true });
  await ok("/api/projects/quote/newSection.php", { projects_id: id, projectsQuoteSections_name: "Audio" });
  const [{ section }] = dbQuery<{ section: number }>("SELECT MAX(projectsQuoteSections_id) section FROM projectsQuoteSections WHERE projects_id = ?", [id]);
  await ok("/api/projects/quote/newLine.php", { projects_id: id, projectsQuoteLines_text: "Tested on site", projectsQuoteLines_price: "5.00", projectsQuoteSections_id: section });
  await ok("/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: 3, payments_amount: "400.00", payments_quantity: 1, payments_date: "2036-12-01", payments_comment: "LED wall panels", payments_supplier: "Some Rental House" }) });

  setServer("all");
  setBusiness(a.instanceId, "on");
  dbQuery("UPDATE betaFeatures SET betaFeatures_feedbackUrl = 'mailto:beta@example.com'");
  const page = await open(browser, `/project/builder.php?id=${id}`);
  await expect(page.locator("#quoteBuilderFeedback")).toHaveAttribute("href", "mailto:beta@example.com");
  const audio = page.locator(`.builderSection[data-section="${section}"]`);
  await expect(audio.locator(".builderSectionHead")).toContainText(/Audio[^]*£5\.00/);
  await expect(audio.locator(".builderLine")).toHaveText([/Note\s+Tested on site\s+1\s+Fixed\s+£5\.00/]);
  const unplaced = page.locator('.builderSection[data-section="0"]');
  await expect(unplaced.locator(".builderSectionHead")).toContainText(/Unplaced[^]*£410\.00/);
  await expect(unplaced.locator(".builderLine")).toHaveText([new RegExp(`Equipment\\s+[^]*${a.marker} asset type[^]*£10\\.00`), /Subrental\s+LED wall panels[^]*£400\.00/]);
  await expect(page.locator("#builderTotal-equipment")).toContainText("£15.00");
  await expect(page.locator("#builderTotal-subHire")).toContainText("£400.00");
  await expect(page.locator("#builderTotal-total")).toContainText("£415.00");

  await test.step("the lens that isn't there yet says it is coming", async () => {
    for (const lens of ["Gear"]) {
      await page.locator("#quoteBuilderLenses").getByText(lens).click();
      await expect(page.locator(`#${lens.toLowerCase()}`)).toContainText(`${lens} is coming in a later beta update`);
    }
    await page.reload();
    await expect(page.locator("#gear"), "the lens open is in the address").toBeVisible();
  });
  await test.step("it fits a phone, with its tab", async () => {
    await page.setViewportSize(PHONE);
    for (const url of [`/project/builder.php?id=${id}`, `/project/?id=${id}`]) {
      await page.goto(url);
      const bar = (await page.locator("#nav-bar").boundingBox())!;
      const tab = (await page.locator(`#nav-bar .${TAB}`).boundingBox())!;
      const more = (await page.locator("#nav-bar .tab-bar-more").boundingBox())!;
      expect(more.y, `${url}: the tabs are on one row`).toBeCloseTo(tab.y, 0);
      expect(await page.locator("#nav-bar .tab-bar-more > .nav-link").evaluate((link) => link.scrollWidth <= link.clientWidth), `${url}: More isn't cut off`).toBe(true);
      expect(more.x + more.width).toBeLessThanOrEqual(bar.x + bar.width + 1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    }
  });
  await page.context().close();

  await test.step("without permission for payments, only what they can see", async () => {
    const { body } = await asLimitedA.page(`/project/builder.php?id=${id}`);
    expect(body).toContain("Tested on site");
    expect(body).not.toContain('id="builderTotal-total"');
    expect(body).not.toContain(`/project/?id=${id}#payments-view`);
  });
  await test.step("nor any prices, on a type of project without finance", async () => {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_finance = 0 WHERE projectsTypes_id = ?", [a.projectTypeId]);
    try {
      const { body } = await asA.page(`/project/builder.php?id=${id}`);
      expect(body).toContain("Tested on site");
      expect(body).not.toContain("£5.00");
      expect(body).not.toContain('id="builderTotals"');
    } finally {
      seedTenants();
    }
  });
});

test("the builder needs permission to see projects", async ({ asLimitedA, tenants: { a } }) => {
  setServer("all");
  setBusiness(a.instanceId, "on");
  dbQuery("UPDATE instancePositions SET instancePositions_actions = 'CLIENTS:VIEW' WHERE instancePositions_id = ?", [a.positions.limited]);
  try {
    expect((await asLimitedA.page(`/project/builder.php?id=${a.projectId}`)).body).toContain("Oops! Page not found.");
  } finally {
    seedTenants();
  }
});

test("once classic is retired everyone is in the builder, and can't switch back", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a);
  setServer("all");
  setBusiness(a.instanceId, "on");
  await choose(asA, "out");
  expect(await sees(asA, id)).toEqual(OFFERED);
  const RETIRED = { ...USING, switch: false };

  setBusiness(a.instanceId, "only");
  for (const session of [asA, asLimitedA]) {
    expect(await sees(session, id), "whatever they chose before").toEqual(RETIRED);
    const { body } = await session.page(`/project/builder.php?id=${id}`);
    expect(body).toContain('id="builderLines"');
    expect(body).not.toContain("Switch back to classic");
    expect(await choose(session, "out")).toMatchObject({ result: false, error: { code: "NO-CHOICE" } });
  }
  // For every business at once, whatever they have set
  setServer("only");
  setBusiness(a.instanceId, "off");
  expect(await sees(asA, id)).toEqual(RETIRED);
  expect(await choose(asA, "out")).toMatchObject({ result: false, error: { code: "NO-CHOICE" } });

  // Nobody can set it yet, as the builder can't do everything classic does (onlyAllowed in betas.php)
  setServer("all");
  expect(await settings(asA, { mode: "only" })).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
});

test("a server admin sets each beta for the server, and chooses the businesses", async ({ browser, asA, tenants: { a, b } }) => {
  const id = await project(asA, a);
  setBusiness(a.instanceId, "on");
  setBusiness(b.instanceId, "on");
  expect((await asA.api("/api/server/betaFeature.php", { beta: BETA, mode: "all" })).json, "not a business's own user").toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });

  const admin = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), storageState: admin });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto("/server/betaFeatures.php");
  const form = page.locator(`.betaFeatureServer[data-beta=${BETA}]`);
  await expect(form.locator("input[name=mode]"), "retiring classic isn't offered yet").toHaveCount(3);
  await expect(form.locator("input[value=hidden]")).toBeChecked();
  await form.getByText("Chosen businesses only").click();
  await form.locator("[name=businesses]").selectOption([String(a.instanceId)], { force: true });
  await form.locator("[name=feedbackUrl]").fill("https://example.com/feedback");
  await Promise.all([page.waitForEvent("load"), form.getByRole("button", { name: "Save" }).click()]);
  await expect(form.locator("input[value=chosen]")).toBeChecked();
  await expect(form.locator("[name=businesses]")).toHaveValues([String(a.instanceId)]);
  expect(await sees(asA, id)).toEqual(USING);
  expect(dbQuery("SELECT instances_id FROM betaFeaturesInstances WHERE betaFeaturesInstances_allowed = 1")).toEqual([{ instances_id: a.instanceId }]);

  const save = async (params: Params) => (await new Session(context.request).api("/api/server/betaFeature.php", { beta: BETA, ...params })).json;
  for (const [params, why] of [
    [{ beta: "no-such-beta", mode: "all" }, "a beta that doesn't exist"],
    [{ mode: "only" }, "retiring classic, which the builder isn't ready for"],
    [{ mode: "chosen" }, "no businesses"],
    [{ mode: "chosen", businesses: [999999999] }, "a business that doesn't exist"],
    [{ mode: "all", feedbackUrl: "javascript:alert(1)" }, "a link that runs a script"],
  ] as [Params, string][]) expect(await save(params), why).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  // Hiding it again keeps what the businesses had set, and which were chosen
  expect(await save({ mode: "hidden" })).toMatchObject({ result: true });
  expect(await sees(asA, id)).toEqual(NOTHING);
  expect(dbQuery("SELECT instances_id FROM betaFeaturesInstances WHERE betaFeaturesInstances_allowed = 1 AND betaFeaturesInstances_mode = 'on'")).toEqual([{ instances_id: a.instanceId }]);
  await context.close();
});
