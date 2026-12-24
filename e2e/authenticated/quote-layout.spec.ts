import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { printed } from "../documents";
import { login } from "../fixtures";
import { assign, expectFinances, newAsset, newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Layout tab (src/common/libs/bCMS/quoteLayout.php): lines of every kind placed under a project's own headings, in the
 * order chosen, on the tab and on its documents.
 */

const DATES = { start: "2036-12-01 09:00:00", end: "2036-12-01 18:00:00" };
const ALL = "&assets=1&prices=1&finance=1&staff=1&sales=1&subHires=1&groupCrew=on";

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

async function ok(session: Session, endpoint: string, params: Params) {
  const { json } = await session.api(endpoint, params);
  expect(json, endpoint).toMatchObject({ result: true });
  return json.response;
}
const heading = async (session: Session, project: number, name: string) => {
  await ok(session, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: name });
  return dbQuery<{ id: number }>("SELECT MAX(projectsQuoteSections_id) id FROM projectsQuoteSections WHERE projects_id = ?", [project])[0].id;
};
const note = async (session: Session, project: number, text: string, section: number) => {
  await ok(session, "/api/projects/quote/newLine.php", { projects_id: project, projectsQuoteLines_text: text, projectsQuoteLines_price: "5.00", projectsQuoteSections_id: section });
  return dbQuery<{ id: number }>("SELECT MAX(projectsQuoteLines_id) id FROM projectsQuoteLines WHERE projects_id = ?", [project])[0].id;
};
const payment = async (session: Session, project: number, type: number, comment: string, amount: string) => {
  await ok(session, "/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_type: type, payments_amount: amount, payments_quantity: 1, payments_date: "2036-12-01", payments_comment: comment, payments_supplier: "Some Rental House" }) });
  return dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [project])[0].id;
};

/** A project with ten of an asset at £10.00 each, a subrental, a sale, two of the same crew and the headings Audio and Video, with a note line under Audio */
async function show(session: Session, a: Tenant) {
  const project = await newProject(session, a, a.users.full.id, DATES);
  const asset = await newAsset(session, a);
  expect((await assign(session, a, project, asset)).json).toMatchObject({ result: true });
  const [{ id: assignment }] = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ?", [project]);
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_quantity = 10 WHERE assetsAssignments_id = ?", [assignment]);
  const audio = await heading(session, project, "Audio");
  const video = await heading(session, project, "Video");
  const noteLine = await note(session, project, "Tested on site", audio);
  const wall = await payment(session, project, 3, "LED wall panels", "400.00");
  const tape = await payment(session, project, 2, "Gaffer tape", "20.00");
  const { crewAssignments: crew } = await ok(session, "/api/projects/crew/assign.php", {
    formData: formData({ projects_id: project, crewAssignments_comment: "", crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00" }), users: ["Crew One", "Crew Two"],
  }) as { crewAssignments: number[] };
  const place = (params: Params) => session.api("/api/projects/quote/place.php", { projects_id: project, ...params });
  return { project, assignment, audio, video, noteLine, wall, tape, crew, place, type: `${dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [a.assetTypeId])[0].name}` };
}
/** The board as [heading or group, its lines], as someone sees it */
async function board(session: Session, project: number) {
  const { body } = await session.page(`/project/?id=${project}`);
  const table = body.slice(body.indexOf('id="quoteBoard"'), body.indexOf("</table>", body.indexOf('id="quoteBoard"')));
  return [...table.matchAll(/<tbody class="quoteBucket[^>]*>([\s\S]*?)<\/tbody>/g)].map(([, bucket]) => {
    const name = (bucket.match(/<b>(.*?)<\/b>/) ?? bucket.match(/<\/i> (.*?) \(\d+\)<\/button>/))![1];
    return [name, [...bucket.matchAll(/<td class="quoteRowName">\s*<span class="badge[^>]*>([\s\S]*?)<\/td>/g)].map(([, cell]) => cell.replace(/<small[\s\S]*?<\/small>/g, "").replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim())] as [string, string[]];
  });
}
/** What a document prints under a heading of its equipment, down to its total */
const under = (rows: string[], name: string) => {
  const from = rows.findIndex((row) => row === name || row === `${name} | `);
  return from < 0 ? null : rows.slice(from + 1, rows.findIndex((row, index) => index > from && row.startsWith(`${name} Total`)) + 1).join("\n");
};

test("lines of every kind are printed where they are placed, and still count as what they are", async ({ asA, tenants: { a } }) => {
  const { project, assignment, audio, video, noteLine, wall, tape, crew, place, type } = await show(asA, a);
  const asset = expect.stringContaining(type);

  // To start with everything is where it has always been
  const before = await board(asA, project);
  expect(before.slice(0, 2)).toEqual([["Audio", ["Note Tested on site"]], ["Video", []]]);
  expect(before[2][1]).toEqual([expect.stringMatching(new RegExp(`^Equipment 10x .*${type}`))]);
  expect(before.slice(3).map(([, rows]) => rows)).toEqual([["Subrental LED wall panels"], ["Sale Gaffer tape"], ["Labor 2x Stagehand - 10 hours @ £45.00"]]);
  const plain = await printed(asA, project, "quote", ALL);
  const { response: { FINANCIALS: financials } } = (await asA.api("/api/projects/data.php", { id: project })).json;
  await asA.api("/api/projects/data.php", { id: project }); // Has put the running totals right for the quantity set above
  const finances = { subTotal: 10500, discounts: 0, total: 10500, received: 0, sales: 2000, subHire: 40000, staff: 90000, grandTotal: 142500, value: 100000, mass: 10 };
  await expectFinances(asA, a, project, finances);

  await test.step("placed at the end, then in an order", async () => {
    expect((await place({ projectsQuoteSections_id: audio, items: `payment:${wall},crew:${crew[0]},crew:${crew[1]},asset:${assignment}:0` })).json).toMatchObject({ result: true });
    // Without an order they go in the usual one
    expect((await board(asA, project))[0]).toEqual(["Audio", [asset, "Subrental LED wall panels", "Labor 2x Stagehand - 10 hours @ £45.00", "Note Tested on site"]]);
    expect((await place({ projectsQuoteSections_id: audio, items: `payment:${tape}`, order: `note:${noteLine}|crew:${crew[0]},crew:${crew[1]}|payment:${wall}|asset:${assignment}|payment:${tape}` })).json).toMatchObject({ result: true });
    const after = await board(asA, project);
    expect(after).toEqual([["Audio", ["Note Tested on site", "Labor 2x Stagehand - 10 hours @ £45.00", "Subrental LED wall panels", asset, "Sale Gaffer tape"]], ["Video", []]]);
    // What invoices bill and revisions compare is as it was
    expect((await asA.api("/api/projects/data.php", { id: project })).json.response.FINANCIALS.payments).toEqual(financials.payments);
    await expectFinances(asA, a, project, finances);
  });

  for (const layout of ["current", "ruled"]) await test.step(`printed in the ${layout} layout`, async () => {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    for (const document of ["quote", "invoice"]) {
      const { rows, text } = await printed(asA, project, document, ALL);
      const lines = under(rows, "Audio")!;
      expect(lines, document).toMatch(new RegExp(`Tested on site[^]*Stagehand - 10 hours @ £45.00[^]*£900.00[^]*LED wall panels[^]*£400.00[^]*${type}[^]*£100.00[^]*Gaffer tape[^]*£20.00[^]*Audio Total[^]*£1,425.00`));
      for (const once of ["Stagehand - ", "LED wall panels", "Gaffer tape"]) expect(text.split(once), `${once} is printed once`).toHaveLength(2);
      // The totals at the end are of each kind, wherever its lines are
      expect(text).toMatch(/£1,425.00/);
    }
    // Its tick box still says whether a kind is printed at all
    const without = await printed(asA, project, "quote", ALL.replace("&subHires=1", ""));
    expect(without.text).not.toContain("LED wall panels");
    expect(under(without.rows, "Audio")).toContain("£1,025.00");
    // Nor is anything lost from a document without the equipment, which has no headings
    const noEquipment = await printed(asA, project, "quote", ALL.replace("&assets=1", ""));
    for (const line of ["LED wall panels", "Gaffer tape", "Stagehand - "]) expect(noEquipment.text.split(line)).toHaveLength(2);
    // A delivery note has the kinds it is asked for, as it always did
    const delivery = await printed(asA, project, "deliveryNote", "&assets=1&subHires=1");
    expect(delivery.text).toContain("LED wall panels");
    expect(delivery.text).not.toMatch(/Gaffer tape|Stagehand - /);
  });

  await test.step("some of a line's units, and other headings", async () => {
    expect((await place({ projectsQuoteSections_id: video, items: `asset:${assignment}:${audio}`, quantity: 4 })).json).toMatchObject({ result: true });
    expect((await place({ projectsQuoteSections_id: -1, items: `asset:${assignment}:${video}`, quantity: 1 })).json).toMatchObject({ result: true });
    const split = await board(asA, project);
    expect(split[0][1][3]).toContain("Equipment 6x");
    expect(split[1][1]).toEqual([expect.stringContaining("Equipment 3x")]);
    expect(split[2][1]).toEqual([expect.not.stringContaining("x ")]);
    await ok(asA, "/api/projects/quote/orderSections.php", { projects_id: project, order: `${video},${audio}` });
    expect((await board(asA, project)).slice(0, 2).map(([name]) => name)).toEqual(["Video", "Audio"]);
  });

  await test.step("a crew line stays put when its price is taken off and put back", async () => {
    for (const price of ["", "45.00"]) await ok(asA, "/api/projects/crew/edit.php", { crewAssignments_id: crew[0], crewAssignments_price: price });
    expect((await board(asA, project))[1][1]).toContain("Labor 2x Stagehand - 10 hours @ £45.00");
  });

  await test.step("everything back again prints as it did at first", async () => {
    await ok(asA, "/api/projects/quote/deleteSection.php", { projectsQuoteSections_id: video });
    expect((await place({ projectsQuoteSections_id: -1, items: `asset:${assignment},crew:${crew[0]},crew:${crew[1]},payment:${wall},payment:${tape}` })).json).toMatchObject({ result: true });
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout: "current" });
    expect((await printed(asA, project, "quote", ALL)).rows).toEqual(plain.rows);
    await expectFinances(asA, a, project, finances);
  });
});

test("a line that isn't the project's, or a place that isn't, is refused and nothing moves", async ({ asA, tenants: { a } }) => {
  const { project, assignment, audio, noteLine, wall, crew, place } = await show(asA, a);
  const other = await show(asA, a);
  const crewPayment = dbQuery<{ id: number }>("SELECT payments_id id FROM crewAssignments WHERE crewAssignments_id = ?", [crew[0]])[0].id;
  const received = await payment(asA, project, 1, "Deposit", "10.00");
  const state = () => [
    dbQuery("SELECT * FROM projectsQuotePlacements WHERE projects_id IN (?, ?)", [project, other.project]),
    dbQuery("SELECT * FROM projectsQuoteLines WHERE projects_id IN (?, ?) ORDER BY projectsQuoteLines_id", [project, other.project]),
    dbQuery("SELECT * FROM projectsQuoteAllocations WHERE assetsAssignments_id IN (?, ?)", [assignment, other.assignment]),
  ];
  const before = state();
  const refused: [string, Params][] = [
    ["another project's asset", { projectsQuoteSections_id: audio, items: `payment:${wall},asset:${other.assignment}` }],
    ["another project's subrental", { projectsQuoteSections_id: audio, items: `payment:${other.wall}` }],
    ["another project's crew", { projectsQuoteSections_id: audio, items: `crew:${other.crew[0]}` }],
    ["another project's note", { projectsQuoteSections_id: audio, items: `note:${other.noteLine}` }],
    ["another project's line in the order", { projectsQuoteSections_id: audio, order: `note:${noteLine}|note:${other.noteLine}` }],
    ["another project's heading", { projectsQuoteSections_id: other.audio, items: `payment:${wall}` }],
    ["a crew line by its payment", { projectsQuoteSections_id: audio, items: `payment:${crewPayment}` }],
    ["a payment received", { projectsQuoteSections_id: audio, items: `payment:${received}` }],
    ["what isn't a line", { projectsQuoteSections_id: audio, items: `payment:${wall},project:1` }],
    ["no units", { projectsQuoteSections_id: audio, items: `asset:${assignment}`, quantity: 0 }],
    ["nothing", { projectsQuoteSections_id: audio }],
    ["an order for the unplaced lines", { projectsQuoteSections_id: -1, order: `note:${noteLine}` }],
  ];
  for (const [what, params] of refused) expect((await place(params)).json, what).toMatchObject({ result: false });
  expect(state()).toEqual(before);
  expect((await asA.api("/api/projects/quote/orderSections.php", { projects_id: project, order: `${audio},${other.audio}` })).json).toMatchObject({ result: false });
});

test("the board hides crew prices, shows what isn't printed and can only be changed by those allowed to", async ({ asA, asLimitedA, tenants: { a } }) => {
  const { project, assignment, audio, wall, crew, place, type } = await show(asA, a);
  await ok(asA, "/api/projects/assets/setHidden.php", { assetsAssignments: [assignment], assetsAssignments_hidden: 1 });
  expect((await place({ projectsQuoteSections_id: audio, items: `asset:${assignment},payment:${wall},crew:${crew[0]}` })).json).toMatchObject({ result: true });
  const [, rows] = (await board(asA, project))[0];
  expect(rows).toContainEqual(expect.stringMatching(new RegExp(`^Equipment Hidden 10x .*${type}`)));
  expect(rows).toContain("Labor Stagehand - 10 hours @ £45.00");
  expect((await printed(asA, project, "quote", ALL)).text).not.toContain(type);

  const { body } = await asLimitedA.page(`/project/?id=${project}`);
  const card = body.slice(body.indexOf('id="quoteLayoutCard"'), body.indexOf("</table>", body.indexOf('id="quoteLayoutCard"')));
  expect(card).toContain("LED wall panels");
  expect(card).toContain("2 crew lines aren't shown");
  expect(card).not.toMatch(/Stagehand|£45.00|£400.00|quoteRowGrip|quoteMove/);
});

test("a discounted subrental prints its price before and after, wherever it is placed", async ({ asA, tenants: { a } }) => {
  const { project, audio, wall, crew, place } = await show(asA, a);
  await ok(asA, "/api/projects/crew/edit.php", { crewAssignments_id: crew[1], crewAssignments_price: "" });
  const discount = (percent: string) => ok(asA, "/api/projects/editPayment.php", { formData: formData({ payments_id: wall, payments_amount: "400.00", payments_comment: "LED wall panels", payments_discount: percent }) });
  const options = `${ALL}&discounts=on`;
  const plain: Record<string, string[]> = {};
  for (const layout of ["current", "ruled"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    plain[layout] = (await printed(asA, project, "quote", options)).rows;
    expect(plain[layout].join("\n")).not.toMatch(/After Disc|less £|Subrental.* Discounts/);
  }
  await discount("25");
  // £100.00 of equipment, the £5.00 note, £20.00 of tape, £450.00 of crew and £300.00 of the £400.00 subrental
  for (const layout of ["current", "ruled"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    const { rows, text } = await printed(asA, project, "quote", options);
    expect(text).toContain("After Disc");
    expect(rows).toContainEqual(expect.stringMatching(/LED wall panels .*£400.00 \| £300.00$/));
    expect(text).toContain("£875.00");
    expect(text).toMatch(layout == "current" ? /Subrentals \(less £100.00\) £300.00/ : /Subtotal £400.00 .*Discounts -£100.00 .*Total £300.00/);
    if (layout == "current") expect(text).toMatch(/Total: +£300.00/);
  }
  expect((await place({ projectsQuoteSections_id: audio, items: `payment:${wall}` })).json).toMatchObject({ result: true });
  for (const layout of ["current", "ruled"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    expect(under((await printed(asA, project, "quote", options)).rows, "Audio")).toMatch(/LED wall panels.*£400.00 \| £300.00[^]*Audio Total \| £405.00 \| £305.00/);
  }
  // Nothing of it is left once the discount is taken off
  await discount("");
  expect((await place({ projectsQuoteSections_id: -1, items: `payment:${wall}` })).json).toMatchObject({ result: true });
  for (const layout of ["current", "ruled"]) {
    await ok(asA, "/api/instances/editInstanceDocuments.php", { layout });
    expect((await printed(asA, project, "quote", options)).rows).toEqual(plain[layout]);
  }
});

test("a line's discount and names are edited on the board", async ({ page, asA, asLimitedA, tenants: { a, password } }) => {
  const { project, assignment, audio, wall, place } = await show(asA, a);
  dbQuery("UPDATE assets SET assets_publishedName = 'Stage light' WHERE assets_id = (SELECT assets_id FROM assetsAssignments WHERE assetsAssignments_id = ?)", [assignment]);
  expect((await place({ projectsQuoteSections_id: audio, items: `asset:${assignment}:0,payment:${wall}` })).json).toMatchObject({ result: true });
  await cacheCdn(page.context());
  await login(page as Page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  await openTab(page, "#quote-layout");
  const row = (items: string) => page.locator(`#quoteBoard .quoteRow[data-items="${items}"]`);
  const total = page.locator("#quoteBoard .quoteSection", { hasText: "Audio" });
  const save = async () => {
    await page.locator(".quoteEditForm").getByRole("button", { name: "Save" }).click();
    await expect(page.locator(".quoteEditForm")).toHaveCount(0);
    await expect(page.locator("#quoteLayoutCard")).not.toHaveClass(/quoteBusy/);
  };

  await row(`payment:${wall}`).getByRole("button", { name: "Edit LED wall panels" }).click();
  await page.getByLabel("Discount (%)").fill("25");
  await page.getByLabel("Printed name").fill("LED wall");
  await save();
  await expect(row(`payment:${wall}`)).toContainText(/LED wall\s+25% off\s+£300.00/);
  await expect(total).toContainText("£405.00");

  const asset = row(`asset:${assignment}:${audio}`);
  await asset.locator(".quoteRowEdit").click();
  await page.getByLabel("Name to print").selectOption("1");
  await page.getByLabel("Set price each").fill("20");
  await page.getByLabel("Discount (%)").fill("10");
  await save();
  await expect(asset).toContainText(/10x Stage light/);
  await expect(asset).toContainText("£180.00");
  await expect(total).toContainText("£485.00");
  expect(dbQuery("SELECT assetsAssignments_discount d, assetsAssignments_customPrice p, assetsAssignments_publishedName n, assetsAssignments_hidden h FROM assetsAssignments WHERE assetsAssignments_id = ?", [assignment])).toEqual([{ d: 10, p: 2000, n: 1, h: 0 }]);

  await page.locator("label", { hasText: "Use published names for every asset" }).click();
  await expect.poll(() => dbQuery("SELECT projects_publishedNames n FROM projects WHERE projects_id = ?", [project])[0].n).toBe(1);

  // Someone who can't change anything sees what is set, without the controls
  const { body } = await asLimitedA.page(`/project/?id=${project}`);
  const card = body.slice(body.indexOf('id="quoteLayoutCard"'), body.indexOf("</table>", body.indexOf('id="quoteLayoutCard"')));
  expect(card).toContain("Stage light");
  expect(card).not.toMatch(/quoteRowEdit"|data-edit|quotePublishedNames|£300.00|25% off/);
});

test("a line can be moved with its menu, or by dragging it", async ({ page, asA, tenants: { a, password } }) => {
  const { project } = await show(asA, a);
  await cacheCdn(page.context());
  await login(page as Page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  await openTab(page, "#quote-layout");
  const bucket = (name: string) => page.locator("#quoteBoard .quoteHeading", { has: page.locator(".quoteSection", { hasText: name }) });
  const row = (name: string) => page.locator("#quoteBoard .quoteRow", { hasText: name });

  await row("LED wall panels").getByRole("button", { name: "Move LED wall panels to…" }).click();
  await row("LED wall panels").getByRole("button", { name: "Video", exact: true }).click();
  await expect(bucket("Video").locator(".quoteRow")).toHaveText([/LED wall panels/]);
  await expect(bucket("Video").locator(".quoteSection")).toContainText("£400.00");

  // Above the note line that is there already
  await expect(page.locator("#quoteLayoutCard")).not.toHaveClass(/quoteBusy/);
  await row("LED wall panels").locator(".quoteRowGrip").hover();
  await page.mouse.down();
  const target = (await row("Tested on site").boundingBox())!;
  await page.mouse.move(target.x + 30, target.y + target.height - 4, { steps: 6 });
  // The board ignores the pointer while a row it has just moved is still sliding into place, so keep nudging until the row
  // is above the note line
  let nudge = 0;
  await expect(async () => {
    await page.mouse.move(target.x + 30 + (nudge++ % 2), target.y + 4, { steps: 4 });
    await expect(bucket("Audio").locator(".quoteRow").first()).toContainText("LED wall panels", { timeout: 500 });
  }).toPass();
  const saved = page.waitForResponse((response) => response.url().includes("/api/projects/quote/place.php"));
  await page.mouse.up();
  expect(await (await saved).json()).toMatchObject({ result: true });
  await expect(bucket("Audio").locator(".quoteRow")).toHaveText([/LED wall panels/, /Tested on site/]);
  await expect(bucket("Audio").locator(".quoteSection")).toContainText("£405.00");
});
