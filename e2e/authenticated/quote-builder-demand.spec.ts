import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { bookings, expectFinances, newProject, releasedStatus } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * Choosing assets by their tags in the Quote Builder's "Add equipment" panel (src/common/libs/QuoteBuilder/addPanel.php), and
 * noting that a project is short of what isn't free (demand.php), which nothing but the builder may know about.
 */

const DATES = { start: "2037-05-04 09:00:00", end: "2037-05-04 18:00:00" }; // One day, so each asset is charged its day rate
const LATER = { start: "2037-07-04 09:00:00", end: "2037-07-04 18:00:00" };

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  state = await loggedInState(browser, a.users.full.email, password);
});
const betaOn = (t: Tenant) => {
  setServer("all");
  setBusiness(t.instanceId, "on");
};
test.beforeEach(({ tenants: { a } }) => betaOn(a));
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
  const made: { id: number; tag: string }[] = [];
  for (const asset of assets) {
    const { assets_id } = await ok(session, "/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: id, ...asset }) });
    made.push({ id: assets_id, tag: dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [assets_id])[0].tag });
  }
  return { id: id as number, assets: made };
}
const newHeading = async (session: Session, project: number, name: string) => (await ok(session, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: name })).projectsQuoteSections_id as number;
const book = (session: Session, project: number, asset: number, quantity = 1) => ok(session, "/api/projects/assets/assign.php", { projects_id: project, assets_id: asset, assetsAssignments_quantity: quantity });
const addTo = (session: Session, project: number, type: number, params: Params) => session.api("/api/projects/builder/addEquipment.php", { projects_id: project, assetTypes_id: type, ...params });
const onProject = (project: number) => dbQuery<{ id: number }>("SELECT assets_id id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]).map(({ id }) => id);
const short = (project: number) => dbQuery("SELECT assetTypes_id type, projectsQuoteSections_id heading, projectsQuoteDemand_quantity quantity FROM projectsQuoteDemand WHERE projects_id = ? AND projectsQuoteDemand_deleted = 0 ORDER BY projectsQuoteDemand_id", [project]);

test("someone picks assets by tag, notes what is short, and adds it once it is free", async ({ browser, asA, tenants: { a } }) => {
  test.slow();
  const [project, other] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, DATES)];
  await ok(asA, "/api/projects/changeName.php", { projects_id: other, projects_name: `Spring Gala ${project}` });
  const light = await newType(asA, a, `Pick light ${project}`, [{}, {}, {}, {}]);
  const speaker = await newType(asA, a, `Pick speaker ${project}`, [{}, {}]);
  const audio = await newHeading(asA, project, "Audio");
  await book(asA, other, light.assets[3].id);
  for (const { id } of speaker.assets) await book(asA, other, id);

  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1700, height: 1000 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(`/project/builder.php?id=${project}`);
  const item = (name: string) => page.locator(".builderAddItem", { hasText: `Pick ${name} ${project}` });
  const search = page.getByLabel("Search equipment");
  const status = page.locator("#builderAddStatus");
  const shortLine = page.locator("#quote .builderShort");

  await test.step("the assets ticked are those added", async () => {
    await search.fill(`pick ${project}`);
    await expect(page.locator(".builderAddItem")).toHaveCount(2);
    await item("light").getByRole("button", { name: "Choose assets" }).click();
    await expect(item("light").locator(".builderAddUnits li")).toHaveCount(4);
    await expect(item("light").getByRole("checkbox", { name: light.assets[3].tag })).toBeDisabled();
    await expect(item("light").locator(".builderAddUnits li").last()).toContainText(`On Spring Gala ${project}`);
    await page.getByLabel("Add to").selectOption("Audio");
    await item("light").getByRole("checkbox", { name: light.assets[1].tag }).check();
    await expect(item("light").getByRole("spinbutton"), "a quantity or a choice, not both").toBeHidden();
    await item("light").getByRole("button", { name: "Add 1 chosen" }).click();
    await expect(status).toContainText(`to Audio: ${light.assets[1].tag}.`);
    expect(onProject(project)).toEqual([light.assets[1].id]);
    await expect(item("light").locator(".builderAddUnits li").nth(1), "still open").toContainText("On this quote");
  });

  await test.step("scanning or typing a tag finds its asset, already ticked", async () => {
    await page.getByRole("button", { name: "Scan an asset" }).click();
    await page.locator("#barcodeScanTextInputBuilderAdd").fill(light.assets[2].tag);
    await page.locator("#barcodeScanTextInputBuilderAdd").press("Enter");
    await expect(page.locator("#builderAddScanModal")).toBeHidden();
    await expect(search).toHaveValue(light.assets[2].tag);
    await expect(item("light").getByRole("checkbox", { name: light.assets[2].tag })).toBeChecked();
    await item("light").getByRole("button", { name: "Add 1 chosen" }).click();
    await expect(status).toContainText(light.assets[2].tag);
    expect(onProject(project)).toEqual([light.assets[1].id, light.assets[2].id]);
  });

  await test.step("more than is free adds what there is and notes the rest", async () => {
    await search.fill(`pick ${project}`);
    await expect(page.locator(".builderAddItem")).toHaveCount(2);
    await item("light").getByRole("spinbutton").fill("3");
    await item("light").getByRole("button", { name: "Add the 1 free and note 2 short" }).click();
    await expect(status).toContainText(`${light.assets[0].tag}. Noted 2 short.`);
    await expect(item("light")).toContainText("2 short on this project");
    await item("speaker").getByRole("spinbutton").fill("2");
    await item("speaker").getByRole("button", { name: "Note all 2 as short" }).click();
    await expect(status).toContainText("as short under Audio.");
    expect(short(project)).toEqual([{ type: light.id, heading: audio, quantity: 2 }, { type: speaker.id, heading: audio, quantity: 2 }]);
    await expect(shortLine).toHaveCount(2);
    await expect(page.locator(`#builderSection-${audio} .builderShort`).last()).toContainText(/Short[^]*Pick speaker[^]*Not priced or printed · noted by[^]*2[^]*None free yet/);
    await expect(page.locator("[data-check=short]")).toContainText(/4 short[^]*2 × .*Pick light .*, 2 × .*Pick speaker/);
    await expect(page.locator("#builderTotal-equipment"), "only for what is booked").toContainText("£30.00");
  });

  await test.step("its quantity changes, and it goes when dismissed", async () => {
    await shortLine.last().getByRole("button", { name: "Options for" }).click();
    await page.getByRole("button", { name: "Change quantity…" }).click();
    await page.locator(".bootbox-input-number").fill("1");
    await page.locator(".bootbox-accept").click();
    await expect(shortLine.last().locator(".builderQuantity")).toHaveText("1");
    await page.getByLabel("Add to").selectOption("Unplaced");
    await shortLine.last().getByRole("button", { name: "Options for" }).click();
    await page.getByRole("button", { name: "Choose which assets…" }).click();
    await expect(page.locator(".builderAddItem"), "only what the line is for").toHaveCount(1);
    await expect(item("speaker").locator(".builderAddUnits li")).toHaveCount(2);
    await expect(page.getByLabel("Add to")).toHaveValue(String(audio));
    await search.fill(`pick ${project}`);
    await expect(page.locator(".builderAddItem")).toHaveCount(2);
    await shortLine.first().getByRole("button", { name: "Options for" }).click();
    await shortLine.first().getByRole("button", { name: "Dismiss" }).click();
    await expect(shortLine).toHaveCount(1);
    expect(short(project)).toEqual([{ type: speaker.id, heading: audio, quantity: 1 }]);
  });

  await test.step("on a phone it all fits", async () => {
    await page.setViewportSize(PHONE);
    await expect(shortLine).toContainText("None free yet");
    await page.locator("#quote .builderAddEquipment").click();
    await item("light").getByRole("button", { name: "Choose assets" }).click();
    await expect(item("light").locator(".builderAddUnits li")).toHaveCount(4);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.setViewportSize({ width: 1700, height: 1000 });
  });

  await test.step("once the other project moves, Add now books it, from the Gear lens too", async () => {
    await ok(asA, "/api/projects/changeProjectDeliverDates.php", { projects_id: other, projects_dates_deliver_start: LATER.start, projects_dates_deliver_end: LATER.end });
    await page.goto(`/project/builder.php?id=${project}&x=1#gear`);
    await page.locator("#lens-gear-tab").click();
    const row = page.locator(".builderGearShort");
    await expect(row).toContainText(/1x .*Pick speaker[^]*Short[^]*1 free now/);
    await Promise.all([page.waitForEvent("load"), row.getByRole("button", { name: "Add 1" }).click()]);
    await expect(page.locator(".swal2-toast")).toContainText(`to Audio: ${speaker.assets[0].tag}.`);
    expect(short(project)).toEqual([]);
    expect(bookings(speaker.assets[0].id)).toEqual([other, project].sort((x, y) => x - y));
    await expect(page.locator("#builderSections .builderShort")).toHaveCount(0);
    expect(dbQuery("SELECT projectsQuoteSections_id s FROM projectsQuoteAllocations JOIN assetsAssignments USING (assetsAssignments_id) WHERE projects_id = ? AND assets_id = ?", [project, speaker.assets[0].id])).toEqual([{ s: audio }]);
  });
  await context.close();
  await expectFinances(asA, a, project, { subTotal: 4000, discounts: 0, total: 4000, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 4000, value: 40000, mass: 8 });
});

test("only the builder knows what is short", async ({ asA, tenants: { a } }) => {
  const [project, other] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, DATES)];
  const light = await newType(asA, a, `Real light ${project}`, [{}]);
  const name = `Wanted speaker ${project}`;
  const speaker = await newType(asA, a, name, [{}]);
  const audio = await newHeading(asA, project, "Audio");
  await book(asA, project, light.assets[0].id);
  await book(asA, other, speaker.assets[0].id);

  const documents = async () => {
    const options = "&preview=1&assets=on&prices=on&sales=on&staff=on&subHires=on";
    const pages = ["quote", "deliveryNote", "invoice"].flatMap((type) => [`/project/projectInvoice.php?id=${project}&type=${type}${options}`, `/project/builderPdf.php?id=${project}&type=${type}${options}`]);
    const bodies = [];
    for (const url of pages) bodies.push((await asA.page(url)).body);
    return bodies;
  };
  const finances = { subTotal: 1000, discounts: 0, total: 1000, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 1000, value: 10000, mass: 2 };
  const everything = async () => (await asA.api("/api/projects/data.php", { id: project })).json.response.FINANCIALS;
  await expectFinances(asA, a, project, finances);
  const [before, totals] = [await documents(), await everything()];

  await ok(asA, "/api/projects/builder/addEquipment.php", { projects_id: project, assetTypes_id: speaker.id, quantity: 3, noteShort: 1, projectsQuoteSections_id: audio });
  expect(short(project)).toEqual([{ type: speaker.id, heading: audio, quantity: 3 }]);
  const builder = (await asA.page(`/project/builder.php?id=${project}`)).body;
  expect(builder.split("builderShort\"").length - 1, "in the Quote lens").toBe(1);
  expect(builder, "in Before you send").toMatch(new RegExp(`data-check="short"[^]*3 short[^]*3 × [^<]*${name}`));
  expect(builder, "in the Gear lens").toMatch(new RegExp(`builderGearShort[^]*3x [^<]*${name}`));

  const after = await documents();
  after.forEach((body, index) => {
    expect(body, "a document").toContain("docDefinition");
    if (index < 2) expect(body).toMatch(new RegExp(`Real(\\\\u0020| )light(\\\\u0020| )${project}`));
    expect(body).not.toMatch(new RegExp(`Wanted(\\\\u0020| )speaker`));
    expect(body.length, "the same document as before").toBe(before[index].length);
  });
  expect(await everything()).toEqual(totals);
  await expectFinances(asA, a, project, finances);
  resetBetas();
  for (const tab of ["", "&list"]) {
    const { body } = await asA.page(`/project/?id=${project}${tab}`);
    expect(body, "classic").toContain(`Real light ${project}`);
    expect(body, "classic").not.toContain("Wanted speaker");
  }

  // Under a heading that classic has deleted, it is under none
  await ok(asA, "/api/projects/quote/deleteSection.php", { projectsQuoteSections_id: audio });
  betaOn(a);
  const { html } = await ok(asA, "/api/projects/builder/quoteLens.php", { projects_id: project });
  expect(html.slice(html.indexOf('id="builderSection-0"'))).toContain('class="builderShort"');
});

test("what was chosen is refused if it can't go, and adding reduces what is short", async ({ asA, tenants: { a, b } }) => {
  const [project, other] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, DATES)];
  await ok(asA, "/api/projects/changeName.php", { projects_id: other, projects_name: "Winter Ball" });
  const light = await newType(asA, a, `Exact light ${project}`, [{}, {}, {}]);
  const cable = await newType(asA, a, `Exact cable ${project}`, [{ assets_unserialized: "1", assets_quantity: "10" }]);
  const [audio, video] = [await newHeading(asA, project, "Audio"), await newHeading(asA, project, "Video")];
  const [free, busy, held] = light.assets;
  await book(asA, other, busy.id);
  await ok(asA, "/api/assets/holds/save.php", { assets_id: held.id, assetHolds_reason: "Lamp out", assetHolds_assignMode: "BLOCK", assetHolds_dispatchMode: "BLOCK" });

  const refused = async (type: number, params: Params, message: string) => {
    const now = [onProject(project), short(project)];
    expect((await addTo(asA, project, type, params)).json).toMatchObject({ result: false, error: { message: expect.stringContaining(message) } });
    expect([onProject(project), short(project)], "nothing changes").toEqual(now);
  };
  await refused(light.id, { assets_ids: `${free.id},${busy.id}` }, `${busy.tag} isn't free: on Winter Ball`);
  await refused(light.id, { assets_ids: `${free.id},${held.id}` }, `${held.tag} isn't free: On hold: Lamp out`);
  await refused(light.id, { assets_ids: String(cable.assets[0].id) }, "Asset not found");
  await refused(light.id, { assets_ids: String(b.spareAssetId) }, "Asset not found");
  await refused(cable.id, { assets_ids: String(cable.assets[0].id) }, "Asset not found"); // Counted, so it takes a quantity
  await refused(light.id, { assets_ids: "1;2" }, "aren't valid");
  await refused(b.assetTypeId, { quantity: 2, noteShort: 1 }, "Equipment not found");
  await refused(light.id, { quantity: 2, noteShort: 1, projectsQuoteSections_id: b.quoteSectionId }, "Cannot find section");
  await refused(light.id, { quantity: 1000000000, noteShort: 1 }, "too many");

  // An asset that isn't free is listed when its tag is searched for, but not as one that can be ticked
  const { html } = await ok(asA, "/api/projects/builder/equipment.php", { projects_id: project, search: held.tag });
  expect(html).toMatch(new RegExp(`value="${held.id}" disabled data-found[^]*Lamp out`));
  expect(html).toMatch(new RegExp(`value="${free.id}">`));

  // A counted asset: 4 booked elsewhere, so 6 of the 8 wanted. Then more of it goes on the booking the project has
  await book(asA, other, cable.assets[0].id, 4);
  expect((await addTo(asA, project, cable.id, { quantity: 8, noteShort: 1, projectsQuoteSections_id: audio })).json.response).toMatchObject({ added: 6, short: 2, tags: [] });
  await addTo(asA, project, cable.id, { quantity: 5, noteShort: 1, projectsQuoteSections_id: video });
  expect(short(project)).toEqual([{ type: cable.id, heading: audio, quantity: 2 }, { type: cable.id, heading: video, quantity: 5 }]);
  const assignment = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [other, cable.assets[0].id])[0].id;
  await ok(asA, "/api/projects/assets/unassign.php", { assetsAssignments: [assignment] });
  const { response } = (await addTo(asA, project, cable.id, { quantity: 4, projectsQuoteSections_id: audio })).json;
  // Its own heading's first, then what is left over to the other, once setQuantity.php has made the change
  expect(response).toMatchObject({ units: 0, more: [{ quantity: 10, units: 4 }], settle: [{ quantity: 0 }, { quantity: 3 }] });
  expect(short(project)).toHaveLength(2);
  for (const { id, quantity } of response.settle) await ok(asA, "/api/projects/builder/editDemand.php", { projectsQuoteDemand_id: id, projectsQuoteDemand_quantity: quantity });
  expect(short(project)).toEqual([{ type: cable.id, heading: video, quantity: 3 }]);

  // Others who want it at the same time are told, unless that project has let its equipment go
  const wanted = async (from: number) => (await ok(asA, "/api/projects/builder/equipment.php", { projects_id: from, assetTypes_id: cable.id })).html as string;
  expect(await wanted(project)).toContain("3 short</span> on this project");
  expect(await wanted(other)).toContain("3 short on other projects at the same time");
  dbQuery("UPDATE projects SET projectsStatuses_id = ? WHERE projects_id = ?", [releasedStatus(a), project]);
  expect(await wanted(other)).not.toContain("short on other");

  const demand = short(project).length && dbQuery<{ id: number }>("SELECT projectsQuoteDemand_id id FROM projectsQuoteDemand WHERE projects_id = ? AND projectsQuoteDemand_deleted = 0", [project])[0].id;
  const edit = async (quantity: string) => (await asA.api("/api/projects/builder/editDemand.php", { projectsQuoteDemand_id: demand, projectsQuoteDemand_quantity: quantity })).json;
  for (const quantity of ["-1", "2.5", "x", ""]) expect(await edit(quantity)).toMatchObject({ result: false });
  setBusiness(a.instanceId, "off");
  expect(await edit("0")).toMatchObject({ result: false, error: { code: "BETA-OFF" } });
  expect(short(project)).toHaveLength(1);
});
