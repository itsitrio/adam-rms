import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { PHONE } from "../pages";
import { assign, expectFinances, newProject } from "../projects";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's Gear lens (src/project/twigIncludes/quoteBuilder/gearLens.twig): the same assets as the classic
 * Assets List, changed with its endpoints. What those do is tested with them (project-finance.spec.ts, project-assets.spec.ts).
 */

const DATES = { start: "2036-08-05 09:00:00", end: "2036-08-05 18:00:00" }; // One day, so each asset is charged its day rate

let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser, seeded: { a, password } }) => {
  resetBetas();
  state = await loggedInState(browser, a.users.full.email, password);
});
test.beforeEach(({ tenants: { a } }) => {
  setServer("all");
  setBusiness(a.instanceId, "on");
});
test.afterEach(() => resetBetas());

const ok = async (session: Session, endpoint: string, params: Params) => {
  const { json } = await session.api(endpoint, params);
  expect(json, endpoint).toMatchObject({ result: true });
  return json.response;
};
const assignment = (id: number) => dbQuery<Record<string, unknown>>("SELECT * FROM assetsAssignments WHERE assetsAssignments_id = ?", [id])[0];

/** A type of its own at £10.00 a day with this many assets */
async function newType(session: Session, t: Tenant, name: string, assets: Record<string, string>[]) {
  const { assetTypes_id: type } = await ok(session, "/api/assets/newAssetType.php", { formData: formData({
    manufacturers_id: t.manufacturerId, assetCategories_id: t.categoryId, assetTypes_name: name, assetTypes_dayRate: "10.00", assetTypes_mass: "2", asset_definableFields_1: "Lens",
  }) });
  const made = [];
  for (const asset of assets) {
    const { assets_id: id } = await ok(session, "/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: type, ...asset }) });
    made.push({ id: id as number, tag: dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [id])[0].tag });
  }
  return made;
}
async function put(session: Session, t: Tenant, project: number, asset: number, quantity?: number): Promise<number> {
  if (quantity) await ok(session, "/api/projects/assets/assign.php", { projects_id: project, assets_id: asset, assetsAssignments_quantity: quantity });
  else expect((await assign(session, t, project, asset)).json).toMatchObject({ result: true });
  return dbQuery<{ id: number }>("SELECT MAX(assetsAssignments_id) id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ?", [project, asset])[0].id;
}
/** The lens in the builder's page, without the rest of it */
const lens = async (session: Session, id: number) => {
  const { body } = await session.page(`/project/builder.php?id=${id}`);
  return body.slice(body.indexOf('id="builderGear"'), body.indexOf('id="crew"') > 0 ? body.indexOf('id="crew"') : undefined);
};

test("someone changes, swaps and removes assets in the lens, and the classic Assets List has the same", async ({ browser, asA, tenants: { a } }) => {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  const lights = await newType(asA, a, `Gear light ${id}`, [{ asset_definableFields_1: "26 degree" }, {}, {}, {}]);
  const [cable] = await newType(asA, a, `Gear cable ${id}`, [{ assets_unserialized: "1", assets_quantity: "8" }]);
  const [first, second, third] = [await put(asA, a, id, lights[0].id), await put(asA, a, id, lights[1].id), await put(asA, a, id, lights[2].id)];
  const cables = await put(asA, a, id, cable.id, 5);
  await ok(asA, "/api/projects/quote/newSection.php", { projects_id: id, projectsQuoteSections_name: "Front of house" });
  const [{ section }] = dbQuery<{ section: number }>("SELECT MAX(projectsQuoteSections_id) section FROM projectsQuoteSections WHERE projects_id = ?", [id]);

  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1280, height: 900 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(`/project/builder.php?id=${id}#gear`);
  const reloads = async (act: () => Promise<unknown>) => { await Promise.all([page.waitForEvent("load"), act()]); };
  const row = (assignmentId: number) => page.locator(`#builderGearTable tr[data-assignment="${assignmentId}"]`);
  const type = page.locator("#builderGearTable tr[data-type]", { hasText: `Gear light ${id}` });
  const totals = page.locator("#builderGearTotals");
  const button = (name: string) => page.locator("#builderGearBar").getByRole("button", { name });
  const select = (tag: string) => page.getByLabel(`Select ${tag}`, { exact: true });
  const answer = async (value: string) => {
    await page.locator(".bootbox-input").fill(value);
    await reloads(() => page.locator(".bootbox-accept").click());
  };

  await test.step("each line opens to its assets", async () => {
    await expect(totals).toHaveText("8 assets · 16.00kg · £80.00");
    await expect(type).toContainText(/3x[^]*Gear light[^]*6.00kg[^]*£30\.00/);
    await expect(row(first)).toBeHidden();
    await expect(row(cables), "one asset has no line above it").toContainText(new RegExp(`Gear cable ${id}[^]*5x[^]*${cable.tag}[^]*£50\\.00`));
    await type.getByRole("button").click();
    await expect(row(first)).toContainText(new RegExp(`${lights[0].tag}[^]*Lens: 26 degree[^]*2.00kg[^]*£10\\.00`));
    await expect(button("Discount")).toBeDisabled();
    await page.getByRole("button", { name: "Update to current rates" }).click();
    await expect(page.locator(".bootbox")).toContainText("already priced at their current rates");
    await page.locator(".bootbox-accept").click();
  });

  await test.step("a custom price for one, and a discount for all of them", async () => {
    await select(lights[0].tag).check();
    await expect(page.locator("#builderGearSelected")).toHaveText("1 selected");
    await button("Custom price").click();
    await answer("20");
    await expect(row(first), "its line is still open").toContainText(/£20\.00[^]*Custom price/);
    await page.getByLabel(`Select every ${a.marker} manufacturer - Gear light ${id}`).check();
    await expect(page.locator("#builderGearSelected")).toHaveText("3 selected");
    await button("Discount").click();
    await answer("50");
    await expect(row(first)).toContainText(/£10\.00[^]*£20\.00 less 50%/);
    await expect(type).toContainText(/£20\.00[^]*£40\.00 before discount/);
    await expect(totals).toContainText("£70.00");
  });

  await test.step("a comment, asked about when it looks like a price", async () => {
    await select(lights[1].tag).check();
    await button("Comment").click();
    await page.locator(".bootbox-input").fill("101");
    await page.locator(".bootbox-accept").click();
    await reloads(() => page.getByRole("button", { name: "Save comment" }).click());
    await expect(row(second).locator(".builderGearComment")).toHaveText("101");
  });

  await test.step("under a quote heading, some units of one", async () => {
    await select(cable.tag).check();
    await button("Quote heading").click();
    await page.locator(`.builderGearAllocation[data-heading="${section}"]`).fill("2");
    await reloads(() => page.getByRole("button", { name: "Save" }).click());
    const heading = page.locator(`#builderGearTable tbody[data-group="heading${section}"]`);
    await expect(heading).toContainText(/Front of house[^]*5 units[^]*Gear cable[^]*Front of house: 2/);
    await expect(row(cables)).toHaveCount(1);
  });

  await test.step("under a quote heading, several at once", async () => {
    const under = () => dbQuery("SELECT assetsAssignments_id a, projectsQuoteSections_id s, projectsQuoteAllocations_quantity q FROM projectsQuoteAllocations WHERE assetsAssignments_id IN (?, ?, ?) AND projectsQuoteAllocations_quantity > 0 ORDER BY 1", [first, second, third]);
    const choose = async (heading: string) => {
      await button("Quote heading").click();
      await page.locator(".bootbox-input").selectOption({ label: heading });
      await reloads(() => page.locator(".bootbox-accept").click());
      if (await row(first).isHidden()) await page.locator("#builderGearExpand").click(); // Its line is another one there
    };
    await page.getByLabel(`Select every ${a.marker} manufacturer - Gear light ${id}`).check();
    await choose("Front of house");
    expect(under()).toEqual([first, second, third].map((line) => ({ a: line, s: section, q: 1 })));
    await expect(page.locator(`#builderGearTable tbody[data-group="heading${section}"]`)).toContainText(/Front of house[^]*8 units/);
    await select(lights[1].tag).check();
    await select(lights[2].tag).check();
    await choose("No heading - print under the asset's category");
    expect(under(), "only those selected").toEqual([{ a: first, s: section, q: 1 }]);
    await expect(type).toContainText("2x");
    await ok(asA, "/api/projects/quote/allocate.php", { assetsAssignments: [second, third], projectsQuoteSections_id: section }); // Together again for what is next
  });

  await test.step("hidden and not charged for", async () => {
    await select(cable.tag).check();
    await button("Hide from quote").click();
    await page.locator(".bootbox").getByLabel("On quotes and invoices").selectOption("1");
    await page.getByLabel("In the project's totals").selectOption("1");
    await reloads(() => page.getByRole("button", { name: "Save" }).click());
    await expect(row(cables)).toContainText(/Hidden[^]*£0\.00[^]*Not charged/);
  });

  await test.step("the units needed, a status, a swap and a removal", async () => {
    await row(cables).getByRole("button", { name: `5 units of ${cable.tag}` }).click();
    await answer("7");
    await expect(row(cables)).toContainText("7x");

    const statuses = dbQuery<{ id: number; name: string }>("SELECT assetsAssignmentsStatus_id id, assetsAssignmentsStatus_name name FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order LIMIT 2", [a.instanceId]);
    const setStatus = async ({ id, name }: { id: number; name: string }, title: string, lines: number[]) => {
      await button("Set status").click();
      await expect(page.locator(".bootbox .modal-title")).toHaveText(title);
      await page.locator(".bootbox-input").selectOption(String(id));
      await reloads(() => page.locator(".bootbox-accept").click());
      for (const line of lines) await expect(row(line).locator(".builderGearStatus")).toContainText(name);
    };
    const stored = () => [first, second, third, cables].map((line) => assignment(line).assetsAssignmentsStatus_id);
    const everything = "Set status of every asset on this project";
    expect(stored()).not.toContain(statuses[1].id);
    await setStatus(statuses[1], everything, [first, second, third, cables]);
    expect(stored(), "nothing was selected, so all of them").toEqual(Array(4).fill(statuses[1].id));
    await select(lights[0].tag).check();
    await select(cable.tag).check();
    await setStatus(statuses[0], "Set status of the selected assets", [first, cables]);
    expect(stored(), "only those selected").toEqual([statuses[0].id, statuses[1].id, statuses[1].id, statuses[0].id]);

    await page.getByRole("button", { name: `Swap ${lights[2].tag}`, exact: true }).click();
    await page.locator(".bootbox-input").selectOption({ label: lights[3].tag });
    await reloads(() => page.locator(".bootbox-accept").click());
    await expect(row(third)).toContainText(lights[3].tag);

    await page.getByRole("button", { name: `Remove ${lights[1].tag}`, exact: true }).click();
    await reloads(() => page.locator(".bootbox-accept").click());
    await expect(row(second)).toHaveCount(0);
    await expect(type).toContainText("2x");
    await expect(totals).toHaveText("9 assets · 18.00kg · £15.00");
  });

  await test.step("published names", async () => {
    dbQuery("UPDATE assets SET assets_publishedName = 'Follow spot' WHERE assets_id = ?", [lights[0].id]);
    const stored = () => [dbQuery<{ whole: number }>("SELECT projects_publishedNames whole FROM projects WHERE projects_id = ?", [id])[0].whole, assignment(first).assetsAssignments_publishedName, assignment(third).assetsAssignments_publishedName];
    await button("Published names").click();
    await expect(page.locator(".bootbox")).toContainText("To choose assets one by one, select them first.");
    await page.getByLabel("For this whole project").selectOption("Use published names for every asset");
    await reloads(() => page.getByRole("button", { name: "Save" }).click());
    await expect(row(first)).toContainText("Shown as Follow spot");
    await expect(row(third), "it has none").not.toContainText("Shown as");
    expect(stored()).toEqual([1, 0, 0]);
    // Both settings at once: no longer for them all, but for one
    await select(lights[0].tag).check();
    await button("Published names").click();
    await expect(page.getByLabel("For this whole project")).toHaveValue("1");
    await page.getByLabel("For this whole project").selectOption("0");
    await page.getByLabel("For the 1 selected").selectOption("1");
    await reloads(() => page.getByRole("button", { name: "Save" }).click());
    await expect(row(first)).toContainText("Shown as Follow spot");
    expect(stored()).toEqual([0, 1, 0]);
  });

  await test.step("it fits a phone", async () => {
    await page.setViewportSize(PHONE);
    await expect(row(first)).toBeVisible();
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), "once the sidebar has slid away").toBe(true);
    expect(await page.locator("#builderGearTable").evaluate((table) => table.parentElement!.scrollWidth <= table.parentElement!.clientWidth), "nor does the table scroll").toBe(true);
  });

  resetBetas();
  const { body } = await asA.page(`/project/?id=${id}&list`);
  const classic = (assignmentId: number) => {
    const from = body.indexOf(`id="assetRow${assignmentId}"`);
    return from < 0 ? null : body.slice(from, body.indexOf("</tr>", from)).replace(/<[^>]*>/g, " ");
  };
  const [picked, unused] = dbQuery<{ name: string }>("SELECT assetsAssignmentsStatus_name name FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order LIMIT 2", [a.instanceId]);
  expect(classic(first)).toMatch(new RegExp(`${lights[0].tag}[^]*Front of house[^]*Follow spot[^]*${picked.name}/[^]*£20\\.00[^]*£10\\.00[^]*50`));
  expect(classic(second)).toBeNull();
  expect(classic(third)).toMatch(new RegExp(`${lights[3].tag}[^]*Front of house[^]*${unused.name}/`));
  expect(classic(cables)).toMatch(new RegExp(`7x[^]*Front of house[^]*Hidden[^]*${picked.name}/[^]*Not charged`));

  await test.step("all of it is removed at once", async () => {
    setServer("all");
    setBusiness(a.instanceId, "on");
    await page.getByLabel("Select every asset").check();
    await button("Remove from project").click();
    await expect(page.locator(".bootbox")).toContainText("Remove these 3 assets");
    await reloads(() => page.locator(".bootbox-accept").click());
    await expect(page.locator("#builderGear")).toContainText("No equipment on this project yet.");
    expect([first, second, third, cables].map((line) => assignment(line).assetsAssignments_deleted)).toEqual([1, 1, 1, 1]);
    await expectFinances(asA, a, id, { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 });
  });
  await context.close();
});

test("each change is only offered to those who can make it, and prices only where the project has finances", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  const [cable] = await newType(asA, a, `Gear cable ${id}`, [{ assets_unserialized: "1", assets_quantity: "8" }]);
  const line = await put(asA, a, id, cable.id, 2);
  const before = assignment(line);
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const allow = (...permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [["PROJECTS:VIEW", ...permissions].join(","), a.positions.limited]);
  const offers = (html: string) => [...[...html.matchAll(/data-gear-action="(\w+)"/g)].map((match) => match[1]), ...["builderGearSwap", "builderGearRemove", "builderGearQuantity", "refreshProjectAssetRates"].filter((name) => new RegExp(`class="[^"]*${name}[ "]`).test(html))].sort();
  const EDIT = "PROJECTS:PROJECT_ASSETS:EDIT:";
  try {
    allow();
    const seen = await lens(asLimitedA, id);
    expect(seen).toContain(cable.tag);
    expect(seen, "as the classic list shows it").toContain("£20.00");
    expect(offers(seen)).toEqual([]);
    expect(seen).not.toContain("builderGearCheck");
    // The buttons it leaves out are the endpoints', which refuse too
    for (const [endpoint, params] of [["setPrice", { assetsAssignments_customPrice: "1" }], ["setDiscount", { assetsAssignments_discount: "100" }], ["unassign", {}]] as [string, Params][]) await asLimitedA.api(`/api/projects/assets/${endpoint}.php`, { assetsAssignments: [line], ...params });
    expect(assignment(line)).toEqual(before);

    for (const [permission, offered] of [
      [`${EDIT}ASSIGNMNET_COMMENT`, ["comment"]], [`${EDIT}DISCOUNT`, ["discount"]], [`${EDIT}CUSTOM_PRICE`, ["hide", "price", "refreshProjectAssetRates"]],
      [`${EDIT}QUOTE_SECTIONS_AND_LINES`, ["heading", "hide", "published"]], [`${EDIT}ASSIGNMENT_STATUS`, ["status"]],
      ["PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", ["builderGearQuantity", "builderGearRemove", "builderGearSwap", "remove"]],
    ] as [string, string[]][]) {
      allow(permission);
      expect(offers(await lens(asLimitedA, id)), permission).toEqual(offered);
    }
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }

  const type = (column: string, on: number) => dbQuery(`UPDATE projectsTypes SET ${column} = ? WHERE projectsTypes_id = ?`, [on, a.projectTypeId]);
  type("projectsTypes_config_finance", 0);
  try {
    const seen = await lens(asA, id);
    expect(seen).toContain(cable.tag);
    expect(seen).not.toContain("£");
    expect(offers(seen)).not.toContain("price");
  } finally {
    type("projectsTypes_config_finance", 1);
  }
});

test("another business's assets and blocked ones are shown as they are", async ({ asA, tenants: { a, b } }) => {
  const id = await newProject(asA, a, a.users.full.id, DATES);
  const [light] = await newType(asA, a, `Gear light ${id}`, [{}]);
  const line = await put(asA, a, id, light.id);
  // As someone in both businesses can add them
  dbQuery("INSERT INTO assetsAssignments (assets_id, projects_id, assetsAssignments_linkedTo) VALUES (?, ?, ?)", [b.assetId, id, line]);
  await ok(asA, "/api/assets/holds/save.php", { assets_id: light.id, assetHolds_reason: "Lamp out", assetHolds_assignMode: "BLOCK", assetHolds_dispatchMode: "BLOCK" });

  const { body } = await asA.page(`/project/builder.php?id=${id}`);
  expect(body.slice(body.indexOf('id="builderGearBlocked"'))).toMatch(new RegExp(`${light.tag}</a> Gear light ${id}: On hold - Lamp out`));
  const seen = await lens(asA, id);
  const theirs = seen.slice(seen.indexOf(`${b.marker} Ltd Equipment:`));
  expect(theirs).toContain(b.assetTag);
  expect(theirs).toContain("Linked");
  expect(theirs).toContain(`instance=${b.instanceId}`);
});

test("updating to the current rates re-prices the project, as the classic Assets List does", async ({ browser, asA, tenants: { a } }) => {
  const WEEK_AND_2_DAYS = [{ start: "2036-08-11 09:00:00", end: "2036-08-19 18:00:00" }, { start: "2036-09-11 09:00:00", end: "2036-09-19 18:00:00" }];
  const [mine, classic] = [await newProject(asA, a, a.users.full.id, WEEK_AND_2_DAYS[0]), await newProject(asA, a, a.users.full.id, WEEK_AND_2_DAYS[1])];
  const lights = await newType(asA, a, `Rerate light ${mine}`, [{}, {}, {}, {}, {}]);
  const [cable] = await newType(asA, a, `Rerate cable ${mine}`, [{ assets_unserialized: "1", assets_quantity: "8" }]);
  const types = dbQuery<Record<string, string>>("SELECT assetTypes_id, assetTypes_name, manufacturers_id, assetCategories_id FROM assetTypes WHERE assetTypes_id IN (SELECT assetTypes_id FROM assets WHERE assets_id IN (?, ?))", [lights[0].id, cable.id]);
  const rates = async (day: string, week: string) => {
    for (const type of types) await ok(asA, "/api/assets/editAssetType.php", { formData: formData({ ...type, assetTypes_mass: "2", assetTypes_dayRate: day, assetTypes_weekRate: week }) });
  };
  await rates("10.00", "40.00");
  for (const project of [mine, classic]) await ok(asA, "/api/projects/changeProjectFinanceDurationMaths.php", { projects_id: project, projects_dates_finances_weeks: 1, projects_dates_finances_days: 2 });
  // The same on both: one at its rates, one with 25% off, one with a price of its own, one with both, one not charged for, and three of a counted one
  const book = async (project: number) => {
    const lines: number[] = [];
    for (const { id } of lights) lines.push(await put(asA, a, project, id));
    lines.push(await put(asA, a, project, cable.id, 3));
    const [, discounted, custom, both, free] = lines;
    await ok(asA, "/api/projects/assets/setPrice.php", { assetsAssignments: [custom], assetsAssignments_customPrice: "80" });
    await ok(asA, "/api/projects/assets/setPrice.php", { assetsAssignments: [both], assetsAssignments_customPrice: "100" });
    await ok(asA, "/api/projects/assets/setDiscount.php", { assetsAssignments: [discounted], assetsAssignments_discount: "25" });
    await ok(asA, "/api/projects/assets/setDiscount.php", { assetsAssignments: [both], assetsAssignments_discount: "50" });
    await ok(asA, "/api/projects/assets/setHidden.php", { assetsAssignments: [free], assetsAssignments_excludedFromTotals: 1 });
    return lines;
  };
  const [[plain, discounted, custom, both, free, cables]] = [await book(mine), await book(classic)];
  const none = { received: 0, sales: 0, subHire: 0, staff: 0, value: 0, mass: 16 };
  const before = { ...none, subTotal: 48000, discounts: 6500, total: 41500, grandTotal: 41500 };
  // A week and two days of the new rates is £74.00: 74 + (74 less 25%) + 80 + (100 less 50%) + 0 + 3 x 74
  const after = { ...none, subTotal: 55000, discounts: 6850, total: 48150, grandTotal: 48150 };
  for (const project of [mine, classic]) await expectFinances(asA, a, project, before);
  await rates("12.00", "50.00");
  for (const project of [mine, classic]) await expectFinances(asA, a, project, before); // Until they are updated

  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1280, height: 900 }, storageState: state });
  await cacheCdn(context);
  const page = await context.newPage();
  const dialog = page.locator(".bootbox.modal");
  /** Presses a view's button and accepts, and gives what it said would change. The page works out the finances again as it reloads, so they are checked first */
  const update = async (project: number, button: string) => {
    await page.locator(button).click();
    await expect(dialog.locator(".refreshRatesLines tbody tr")).toHaveCount(6);
    const said = await dialog.locator(".refreshRatesLines tbody tr, .refreshRatesTotals tbody tr").allInnerTexts();
    let checked: Promise<void> | undefined;
    await page.route("**/project/*", async (route) => {
      checked ??= expectFinances(asA, a, project, after);
      await checked.catch(() => {}); // It fails the test below
      await route.continue();
    });
    await Promise.all([page.waitForEvent("load"), dialog.locator(".bootbox-accept").click()]);
    await page.unroute("**/project/*");
    expect(checked).toBeDefined();
    await checked;
    return said;
  };

  await page.goto(`/project/builder.php?id=${mine}#gear`);
  const totals = page.locator("#builderGearTotals");
  const row = (assignmentId: number) => page.locator(`#builderGearTable tr[data-assignment="${assignmentId}"]`);
  await expect(totals).toHaveText("8 assets · 16.00kg · £415.00");
  const said = await update(mine, "#builderGear .refreshProjectAssetRates");
  await expect(totals).toHaveText("8 assets · 16.00kg · £481.50");
  await page.locator("#builderGearExpand").click();
  await expect(row(plain)).toContainText("£74.00");
  await expect(row(discounted), "the same percentage off the new price").toContainText(/£55\.50[^]*£74\.00 less 25%/);
  await expect(row(custom), "a price of its own is kept").toContainText(/£80\.00[^]*Custom price/);
  await expect(row(both)).toContainText(/£50\.00[^]*£100\.00 less 50%[^]*Custom price/);
  await expect(row(free)).toContainText(/£0\.00[^]*Not charged/);
  await expect(row(cables)).toContainText(/3x[^]*£222\.00/);

  await test.step("the Quote lens has the new prices", async () => {
    await page.locator("#lens-quote-tab").click();
    await expect(page.locator("#builderPeriod")).toHaveText("1 week and 2 days");
    await expect(page.locator(".builderLine", { hasText: "Rerate light" }).locator(".builderPrice")).toHaveText("£259.50");
    await expect(page.locator(".builderLine", { hasText: "Rerate cable" }).locator(".builderPrice")).toHaveText("£222.00");
    await expect(page.locator("#builderTotal-equipment")).toContainText("£481.50");
    await expect(page.locator("#builderTotal-total")).toContainText("£481.50");
  });

  await test.step("the classic Assets List says and does the same", async () => {
    resetBetas();
    await page.goto(`/project/?id=${classic}&list`);
    expect(await update(classic, ".refreshProjectAssetRates")).toEqual(said);
    const saved = (project: number) => dbQuery("SELECT assets_id, assetsAssignments_quantity, assetsAssignments_dayRate, assetsAssignments_weekRate, assetsAssignments_customPrice, assetsAssignments_discount, assetsAssignments_excludedFromTotals FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]);
    expect(saved(mine)).toEqual(saved(classic));
    expect(saved(mine)[0]).toMatchObject({ assetsAssignments_dayRate: 1200, assetsAssignments_weekRate: 5000 });
  });
  await context.close();
});
