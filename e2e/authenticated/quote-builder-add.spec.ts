import type { Locator, Page } from "@playwright/test";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { bookings, expectFinances, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's "Add equipment" panel (src/common/libs/QuoteBuilder/addPanel.php, static-assets/js/quoteBuilderAdd.js):
 * that it puts the same on a project as the classic Add Assets page, and counts and refuses what isn't free as that does.
 */

const DATES = { start: "2037-03-02 09:00:00", end: "2037-03-02 18:00:00" }; // One day, so each asset is charged its day rate
const LATER = { start: "2037-04-02 09:00:00", end: "2037-04-02 18:00:00" };

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  state = await loggedInState(browser, a.users.full.email, password);
});
test.beforeEach(({ tenants: { a } }) => {
  setServer("all");
  setBusiness(a.instanceId, "on");
});
test.afterEach(() => resetBetas());

async function ok(session: Session, endpoint: string, params: Params) {
  const { json } = await session.api(endpoint, params);
  expect(json, endpoint).toMatchObject({ result: true });
  return json.response;
}
/** A type of its own at £10.00 a day, with these assets */
async function newType(session: Session, t: Tenant, name: string, assets: Record<string, string>[]) {
  const { assetTypes_id: id } = await ok(session, "/api/assets/newAssetType.php", { formData: formData({
    manufacturers_id: t.manufacturerId, assetCategories_id: t.categoryId, assetTypes_name: name, assetTypes_dayRate: "10.00", assetTypes_value: "100.00", assetTypes_mass: "2",
  }) });
  const ids: number[] = [];
  for (const asset of assets) ids.push((await ok(session, "/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: id, ...asset }) })).assets_id);
  return { id: id as number, assets: ids };
}
const link = (session: Session, child: number, parent: number) => ok(session, "/api/assets/editAsset.php", { formData: formData({ assets_id: child, assets_linkedTo: parent }) });
const newHeading = async (session: Session, project: number, name: string) => (await ok(session, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: name })).projectsQuoteSections_id as number;
/** What is on a project, without what differs between any two */
const booked = (project: number) => dbQuery(
  `SELECT assets_id, assetsAssignments_quantity q, assetsAssignments_dayRate d, assetsAssignments_weekRate w, assetsAssignments_customPrice p, assetsAssignments_discount off, assetsAssignmentsStatus_id s,
     assetsAssignments_hidden h, assetsAssignments_excludedFromTotals x, assetsAssignments_publishedName n, (SELECT parent.assets_id FROM assetsAssignments parent WHERE parent.assetsAssignments_id = child.assetsAssignments_linkedTo) parent,
     (SELECT GROUP_CONCAT(CONCAT(projectsQuoteSections_name, projectsQuoteAllocations_quantity)) FROM projectsQuoteAllocations JOIN projectsQuoteSections USING (projectsQuoteSections_id) WHERE projectsQuoteAllocations.assetsAssignments_id = child.assetsAssignments_id AND projectsQuoteAllocations_quantity > 0) headings
   FROM assetsAssignments child WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id`, [project]);
const actions = (project: number) => dbQuery("SELECT auditLog_actionType t, COUNT(*) n FROM auditLog WHERE projects_id = ? AND auditLog_actionTable = 'assetsAssignments' GROUP BY 1 ORDER BY 1", [project]);

test("equipment is searched for and added from the Quote and Gear lenses", async ({ browser, asA, tenants: { a } }) => {
  test.slow();
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const light = await newType(asA, a, `Add light ${project}`, [{}, {}, {}, {}]);
  const cable = await newType(asA, a, `Add cable ${project}`, [{ assets_unserialized: "1", assets_quantity: "20" }]);
  await link(asA, (await newType(asA, a, `Add case ${project}`, [{}])).assets[0], light.assets[0]);
  const audio = await newHeading(asA, project, "Audio");
  const video = await newHeading(asA, project, "Video");
  await ok(asA, "/api/projects/quote/newLine.php", { projects_id: project, projectsQuoteLines_text: "Tested on site", projectsQuoteSections_id: video });

  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1700, height: 1000 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(`/project/builder.php?id=${project}`);
  const item = (name: string) => page.locator(".builderAddItem", { hasText: `${name} ${project}` });
  const line = (name: string, section: number) => page.locator(`.builderBucket[data-section="${section}"] .builderLine`, { hasText: `${name} ${project}` });
  const search = page.getByLabel("Search equipment");
  const status = page.locator("#builderAddStatus");
  const add = async (name: string, quantity: number) => {
    await item(name).getByRole("spinbutton").fill(String(quantity));
    await item(name).locator(".builderAddSubmit").click();
  };
  const fits = (of: Page) => of.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

  await test.step("it is beside the quote, with what is free, and adds under a heading", async () => {
    await expect(page.locator("#builderAddColumn #builderAdd"), "open where there is room").toBeVisible();
    await search.fill(`add ${project}`); // Every word, in any order
    await expect(page.locator(".builderAddItem")).toHaveCount(2); // Not the case, which goes with the light it is linked to
    await expect(item("Add light")).toContainText(/£10\.00\/day[^]*4 of 4 free/);
    await page.getByLabel("Add to").selectOption("Audio");
    await add("Add light", 9);
    await expect(status).toContainText("Only 4 free");
    await add("Add light", 2);
    await expect(status).toHaveText(new RegExp(`Added 2x .*Add light ${project} to Audio: \\S+, \\S+\\. 1 linked asset came too\\.`));
    await expect(line("Add light", audio)).toContainText(/2\s+1 day/);
    await expect(line("Add case", audio)).toBeVisible();
    await expect(item("Add light")).toContainText(/2 of 4 free\s+2 on this quote/);
    await expect(page.locator("#builderTotal-equipment")).toContainText("£20.00"); // The business takes 100% off linked assets
  });

  await test.step("more of a counted asset goes on the booking it has, under another heading", async () => {
    await add("Add cable", 5);
    await expect(line("Add cable", audio)).toContainText(/5\s+1 day/);
    // Dragged this time, above what is there
    await item("Add cable").getByRole("spinbutton").fill("3");
    const to = page.locator(`.builderBucket[data-section="${video}"] .builderLine`).first();
    await drag(page, item("Add cable").locator(".builderAddGrip"), to, async () => (await page.locator(`.builderBucket[data-section="${video}"] .builderAddItem`).count()) === 1);
    await expect(line("Add cable", video)).toContainText(/3\s+1 day/);
    await expect(line("Add cable", audio)).toContainText(/5\s+1 day/);
    expect(booked(project).filter((row) => row.assets_id === cable.assets[0])).toMatchObject([{ q: 8 }]);
    await expect(item("Add cable")).toContainText(/12 of 20 free\s+8 on this quote/);
  });

  await test.step("on a phone it is a sheet, which a heading's menu opens too", async () => {
    await page.setViewportSize(PHONE);
    await expect(page.locator("#builderAdd")).toBeHidden();
    await page.locator(`#builderSection-${video} .builderSectionMenu > button`).click();
    await page.getByRole("button", { name: "Add equipment…" }).click();
    await expect(page.getByLabel("Add to")).toHaveValue(String(video));
    await expect.poll(async () => page.locator("#builderAdd").boundingBox()).toMatchObject({ x: 0, y: 0, width: PHONE.width, height: PHONE.height });
    expect(await fits(page)).toBe(true);
    await add("Add light", 1);
    await expect(status).toContainText("to Video: ");
    await page.locator("#builderAdd").getByRole("button", { name: "Close" }).click();
    await expect(line("Add light", video)).toBeVisible();
  });

  await test.step("the Gear lens has it too, and shows what was added", async () => {
    await page.setViewportSize({ width: 1700, height: 1000 });
    await Promise.all([page.waitForEvent("load"), page.locator("#lens-gear-tab").click()]); // As it was drawn before any of this
    await expect(page.locator("#builderGearTotals")).toContainText("12 assets");
    await page.locator("#builderGearAddEquipment button").click();
    await search.fill(`add light ${project}`);
    await expect(item("Add cable")).toHaveCount(0);
    await add("Add light", 1);
    await expect(item("Add light")).toContainText(/0 of 4 free\s+4 on this quote/);
    await expect(item("Add light").locator(".builderAddSubmit")).toHaveCount(0);
    await Promise.all([page.waitForEvent("load"), page.locator("#builderAddClose").click()]);
    await expect(page.locator("#builderGearTotals")).toContainText("13 assets");
  });
  await context.close();
  await expectFinances(asA, a, project, { subTotal: 13000, discounts: 1000, total: 12000, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 12000, value: 130000, mass: 26 });
});

/** Drags until `there`, as what it is over moves out of the way first */
async function drag(page: Page, grip: Locator, to: Locator, there: () => Promise<boolean>) {
  await grip.hover();
  await page.mouse.down();
  const over = (await to.boundingBox())!;
  let nudge = 0;
  await expect(async () => {
    await page.mouse.move(over.x + 60 + (nudge++ % 2), over.y + 4, { steps: 6 });
    expect(await there()).toBe(true);
  }).toPass({ timeout: 10_000 });
  await page.mouse.up();
}

test("adding makes the same records as the classic page", async ({ asA, tenants: { a } }) => {
  const [classic, builder] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, LATER)];
  const light = await newType(asA, a, `Same light ${classic}`, [{}, {}, {}]);
  dbQuery("UPDATE assets SET assets_dayRate = 1250 WHERE assets_id = ?", [light.assets[0]]);
  const cable = await newType(asA, a, `Same cable ${classic}`, [{ assets_unserialized: "1", assets_quantity: "20" }]);
  await link(asA, (await newType(asA, a, `Same case ${classic}`, [{}])).assets[0], light.assets[0]);
  dbQuery("UPDATE projects SET projects_defaultDiscount = 10 WHERE projects_id IN (?, ?)", [classic, builder]);
  const [there, here] = [await newHeading(asA, classic, "Audio"), await newHeading(asA, builder, "Audio")];

  // Classic: the assets ticked in the asset type's list, then a quantity of the cable, then placed in Quote Layout
  await ok(asA, "/api/projects/assets/assign.php", { projects_id: classic, assetTypes_id: light.id, assets_ids: light.assets.slice(0, 2).join(",") });
  await ok(asA, "/api/projects/assets/assign.php", { projects_id: classic, assets_id: cable.assets[0], assetsAssignments_quantity: 6 });
  const items = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ?", [classic]).map(({ id }) => `asset:${id}`).join(",");
  await ok(asA, "/api/projects/quote/place.php", { projects_id: classic, projectsQuoteSections_id: there, items });

  const lights = await ok(asA, "/api/projects/builder/addEquipment.php", { projects_id: builder, assetTypes_id: light.id, quantity: 2 });
  expect(lights).toMatchObject({ units: 3, more: [], failed: 0 });
  const cables = await ok(asA, "/api/projects/builder/addEquipment.php", { projects_id: builder, assetTypes_id: cable.id, quantity: 6 });
  await ok(asA, "/api/projects/quote/place.php", { projects_id: builder, projectsQuoteSections_id: here, items: [...lights.assignments, ...cables.assignments].map((id) => `asset:${id}:0`).join(",") });

  expect(booked(builder)).toHaveLength(4);
  expect(booked(builder)).toEqual(booked(classic));
  expect(actions(builder)).toEqual(actions(classic));
  // 10% off as the project gives, and 100% off the linked case
  const finances = { subTotal: 9250, discounts: 1825, total: 7425, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 7425, value: 90000, mass: 18 };
  for (const project of [classic, builder]) await expectFinances(asA, a, project, finances);
  resetBetas();
  const { body } = await asA.page(`/project/?id=${builder}&list`);
  for (const id of [...lights.assignments, ...cables.assignments]) expect(body, "in the classic Assets List").toContain(`id="assetRow${id}"`);
});

test("what isn't free is shown as that and refused", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const [project, other] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, { start: "2037-03-01 09:00:00", end: "2037-03-02 10:00:00" })];
  await ok(asA, "/api/projects/changeName.php", { projects_id: other, projects_name: `Other show ${project}` });
  const light = await newType(asA, a, `Busy light ${project}`, [{}, {}]);
  const cable = await newType(asA, a, `Busy cable ${project}`, [{ assets_unserialized: "1", assets_quantity: "20" }]);
  const held = await newType(asA, a, `Held <b>light</b> ${project}`, [{}]);
  const item = async (type: { id: number }, session = asA) => {
    const { html } = await ok(session, "/api/projects/builder/equipment.php", { projects_id: project, search: `${project}` });
    const from = html.indexOf(`data-type="${type.id}"`);
    expect(from).toBeGreaterThan(0);
    return html.slice(from, html.indexOf("</form>", from)) as string;
  };
  const refused = async (type: { id: number }, quantity: number | string, message: string | RegExp, params: Params = {}) => {
    const before = booked(project);
    const { json } = await asA.api("/api/projects/builder/addEquipment.php", { projects_id: project, assetTypes_id: type.id, quantity, ...params });
    expect(json).toMatchObject({ result: false, error: { message: expect.stringMatching(message) } });
    expect(booked(project), "nothing is added").toEqual(before);
  };
  const book = (assets_id: number, quantity = 1) => ok(asA, "/api/projects/assets/assign.php", { projects_id: other, assets_id, assetsAssignments_quantity: quantity });

  await book(light.assets[0]);
  await book(cable.assets[0], 15);
  expect(await item(light)).toContain("1 of 2 free");
  expect(await item(cable)).toContain("5 of 20 free");
  await refused(light, 2, "Only 1 of the 2 held are free");
  await refused(cable, 6, "Only 5 of the 20 held are free");
  await refused(light, 0, "at least one");
  // The one that is free is the one that is taken
  await ok(asA, "/api/projects/builder/addEquipment.php", { projects_id: project, assetTypes_id: light.id, quantity: 1 });
  expect(bookings(light.assets[1])).toEqual([project]);
  const none = await item(light);
  expect(none).toMatch(new RegExp(`0 of 2 free[^]*1 on this quote[^]*Booked on Other show ${project}`));
  expect(none).not.toContain("builderAddSubmit");
  await refused(light, 1, "None of these are free");
  expect(bookings(light.assets[0])).toEqual([other]);
  // The classic endpoint says the same
  expect((await asA.api("/api/projects/assets/assign.php", { projects_id: project, assets_id: light.assets[0] })).json).toMatchObject({ result: false });

  // Something stopping it going on a project
  await ok(asA, "/api/assets/holds/save.php", { assets_id: held.assets[0], assetHolds_reason: "Lamp out", assetHolds_assignMode: "BLOCK", assetHolds_dispatchMode: "BLOCK" });
  expect(await item(held)).toMatch(/0 of 1 free[^]*Blocked by maintenance or a hold/);
  expect(await item(held)).not.toContain("<b>light");
  await refused(held, 1, "None of these are free");

  // Another business's equipment, a project without dates, and those who can't
  await refused({ id: b.assetTypeId }, 1, "Equipment not found");
  dbQuery("UPDATE projects SET projects_dates_deliver_start = NULL WHERE projects_id = ?", [project]);
  await refused(cable, 1, "set the dates");
  expect((await asA.page(`/project/builder.php?id=${project}`)).body).toMatch(/id="builderAdd"[^]*Please set the dates for the project[^]*Go to Overview/);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = ? WHERE projects_id = ?", [DATES.start, project]);
  expect((await asLimitedA.page(`/project/builder.php?id=${project}`)).body).not.toMatch(/id="builderAdd"|builderAddEquipment"/);
  for (const endpoint of ["equipment", "addEquipment"]) {
    const send = async (session: Session) => (await session.api(`/api/projects/builder/${endpoint}.php`, { projects_id: project, assetTypes_id: cable.id })).json;
    expect(await send(asLimitedA)).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
    setBusiness(a.instanceId, "off");
    expect(await send(asA)).toMatchObject({ result: false, error: { code: "BETA-OFF" } });
    setBusiness(a.instanceId, "on");
  }
});
