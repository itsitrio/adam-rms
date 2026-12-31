import type { Locator, Page } from "@playwright/test";
import { resetBetas, setBusiness, setServer } from "../betaFeatures";
import { cacheCdn } from "../cdn";
import { printed } from "../documents";
import { BASE_URL } from "../env";
import { loggedInState } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * The Quote Builder's groups of headings (src/common/libs/QuoteBuilder/groups.php). Only the Quote Builder has them, so above
 * all these check that the classic Quote Layout tab and the documents are the same with and without them.
 */

const DATES = { start: "2036-12-01 09:00:00", end: "2036-12-01 18:00:00" };
const ALL = "&assets=1&prices=1&finance=1&staff=1&sales=1&subHires=1";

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
const builder = (session: Session, endpoint: string, params: Params) => ok(session, `/api/projects/builder/${endpoint}.php`, params);

/** A project with a priced note line under each of these headings, in this order, and an asset under the first: name => id */
async function show(session: Session, a: Tenant, names: string[]) {
  const project = await newProject(session, a, a.users.full.id, DATES);
  const ids: Record<string, number> = {};
  for (const [index, name] of names.entries()) {
    ids[name] = (await ok(session, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: name })).projectsQuoteSections_id;
    await ok(session, "/api/projects/quote/newLine.php", { projects_id: project, projectsQuoteLines_text: `${name} line`, projectsQuoteLines_price: `${index + 1}.00`, projectsQuoteSections_id: ids[name] });
  }
  expect((await assign(session, a, project, await newAsset(session, a))).json).toMatchObject({ result: true });
  const [{ id }] = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ?", [project]);
  await ok(session, "/api/projects/quote/place.php", { projects_id: project, projectsQuoteSections_id: ids[names[0]], items: `asset:${id}` });
  return { project, ids };
}
/** The classic Quote Layout tab's board, as it is drawn */
async function board(session: Session, project: number) {
  setServer("hidden");
  const { body } = await session.page(`/project/?id=${project}`);
  setServer("all");
  const from = body.indexOf('id="quoteBoard"');
  expect(from).toBeGreaterThan(0);
  return body.slice(from, body.indexOf("</table>", from)).replace(/\s+/g, " ");
}
const document = async (session: Session, project: number) => (await printed(session, project, "quote", ALL)).rows;
/** The headings in the order the classic page and documents have them */
const flat = (project: number) => dbQuery<{ n: string }>("SELECT projectsQuoteSections_name n FROM projectsQuoteSections WHERE projects_id = ? AND projectsQuoteSections_deleted = 0 ORDER BY projectsQuoteSections_rank, projectsQuoteSections_id", [project]).map(({ n }) => n);
/** The lens's groups, as "Main stage: Video, Audio", and headings outside one as their names */
async function groups(session: Session, project: number): Promise<string[]> {
  const { html } = await builder(session, "quoteLens", { projects_id: project });
  const list: string[] = [];
  let left = 0;
  for (const [, attribute, name] of html.slice(html.indexOf('id="builderSections"'), html.indexOf('class="builderAdd"')).matchAll(/<section class="[^"]*" data-(group|section)="\d+" data-name="([^"]*)"|class="(builderGroupAdd)"/g)) {
    if (attribute === "group") { list.push(`${name}:`); left = 1; }
    else if (!attribute) left = 0;
    else if (left) list[list.length - 1] += (left++ > 1 ? ", " : " ") + name;
    else list.push(name);
  }
  return list;
}

test("the classic tab and documents don't change when headings are grouped", async ({ asA, tenants: { a } }) => {
  const { project, ids: { Video, Audio, Trucking } } = await show(asA, a, ["Video", "Audio", "Trucking"]);
  const [before, printedBefore] = [await board(asA, project), await document(asA, project)];
  expect(printedBefore.join("\n")).toMatch(/Video line[^]*Audio line[^]*Trucking line/);
  const { projectsQuoteGroups_id: main } = await builder(asA, "newGroup", { projects_id: project, projectsQuoteGroups_name: "E2E main stage" });
  await builder(asA, "arrange", { projects_id: project, order: `${main}:${Video},${Audio}|0:${Trucking}` });
  expect(await groups(asA, project)).toEqual(["E2E main stage: Video, Audio", "Trucking"]);
  expect(await board(asA, project)).toBe(before);
  expect(await document(asA, project)).toEqual(printedBefore);

  await test.step("the classic order is the groups read from top to bottom", async () => {
    await builder(asA, "arrange", { projects_id: project, order: `0:${Trucking}|${main}:${Audio},${Video}` });
    expect(flat(project)).toEqual(["Trucking", "Audio", "Video"]);
    expect((await document(asA, project)).join("\n")).toMatch(/Trucking line[^]*Audio line[^]*Video line/);
    expect((await document(asA, project)).join("\n")).not.toContain("E2E main stage");
    expect(await board(asA, project)).not.toContain("E2E main stage");
  });

  await test.step("what classic does to the headings wins", async () => {
    await ok(asA, "/api/projects/quote/newSection.php", { projects_id: project, projectsQuoteSections_name: "Rigging" });
    await ok(asA, "/api/projects/quote/orderSections.php", { projects_id: project, order: `${Video},${Trucking},${Audio}` });
    expect(flat(project)).toEqual(["Video", "Trucking", "Audio", "Rigging"]);
    expect(await groups(asA, project)).toEqual(["E2E main stage: Video, Audio", "Trucking", "Rigging"]);
    expect(flat(project), "looking changes nothing").toEqual(["Video", "Trucking", "Audio", "Rigging"]);
    // The next change here puts them next to each other again
    await builder(asA, "newSection", { projectsQuoteGroups_id: main, projectsQuoteSections_name: "Haze" });
    expect(await groups(asA, project)).toEqual(["E2E main stage: Video, Audio, Haze", "Trucking", "Rigging"]);
    expect(flat(project)).toEqual(["Video", "Audio", "Haze", "Trucking", "Rigging"]);
  });

  await test.step("groups that are empty keep their place, and what isn't listed stays where it was", async () => {
    const { projectsQuoteGroups_id: copy } = await builder(asA, "newGroup", { projects_id: project, projectsQuoteGroups_name: "Second", copy: main });
    expect(await groups(asA, project)).toEqual(["E2E main stage: Video, Audio, Haze", "Second: Video, Audio, Haze", "Trucking", "Rigging"]);
    expect(dbQuery("SELECT COUNT(*) n FROM projectsQuoteLines WHERE projects_id = ?", [project]), "only the headings are copied").toEqual([{ n: 3 }]);
    await builder(asA, "deleteGroup", { projectsQuoteGroups_id: copy, deleteSections: 1 });
    const { projectsQuoteGroups_id: empty } = await builder(asA, "newGroup", { projects_id: project, projectsQuoteGroups_name: "Empty" });
    await builder(asA, "arrange", { projects_id: project, order: `${main}:${Audio}|${empty}:` });
    expect(await groups(asA, project)).toEqual(["E2E main stage: Audio, Video, Haze", "Empty:", "Trucking", "Rigging"]);
    await builder(asA, "deleteGroup", { projectsQuoteGroups_id: main });
    expect(await groups(asA, project)).toEqual(["Audio", "Video", "Haze", "Empty:", "Trucking", "Rigging"]);
    expect(flat(project)).toEqual(["Audio", "Video", "Haze", "Trucking", "Rigging"]);
  });

  await test.step("what doesn't belong is refused", async () => {
    const [state, bad] = [await groups(asA, project), async (endpoint: string, params: Params) => expect((await asA.api(`/api/projects/builder/${endpoint}.php`, params)).json, `${endpoint} ${JSON.stringify(params)}`).toMatchObject({ result: false })];
    for (const order of [`0:${a.quoteSectionId}`, `${a.quoteGroupId}:${Audio}`, `${main}:${Audio}`, `0:${Audio},${Audio}`, `0:${Audio}|0:${Audio}`, "0", "", "x"]) await bad("arrange", { projects_id: project, order });
    await bad("newGroup", { projects_id: project, projectsQuoteGroups_name: "Copy", copy: a.quoteGroupId });
    await bad("newGroup", { projects_id: project, projectsQuoteGroups_name: " " });
    setBusiness(a.instanceId, "off");
    for (const endpoint of ["newGroup", "editGroup", "deleteGroup", "arrange", "newSection", "newGroupTemplate", "deleteGroupTemplate"]) {
      expect((await asA.api(`/api/projects/builder/${endpoint}.php`, { projects_id: project })).json, endpoint).toMatchObject({ error: { code: "BETA-OFF" } });
    }
    setBusiness(a.instanceId, "on");
    expect(await groups(asA, project)).toEqual(state);
  });
});

test("groups are made, moved and saved as templates in the lens", async ({ browser, asA, tenants: { a }, seeded: { password } }) => {
  const { project } = await show(asA, a, ["Video", "Audio"]);
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: { width: 1500, height: 1100 }, storageState: await loggedInState(browser, a.users.full.email, password) });
  await cacheCdn(context);
  const page = await context.newPage();
  await page.goto(`/project/builder.php?id=${project}`);
  const group = (name: string) => page.locator(`.builderGroup[data-name="${name}"]`);
  const heading = (name: string, inside: Page | Locator = page) => inside.locator(`.builderSection[data-name="${name}"]`);
  const saved = async (action: () => Promise<unknown>) => {
    await page.evaluate(() => window.document.getElementById("builderLens")!.setAttribute("data-old", "1"));
    await action();
    await expect(page.locator("#builderLens:not([data-old]):not(.builderBusy)")).toBeVisible();
  };
  const answer = async (value: string) => {
    await page.locator(".bootbox input").fill(value);
    await saved(() => page.locator(".bootbox").getByRole("button", { name: "OK" }).click());
    await expect(page.locator(".bootbox, .modal-backdrop")).toHaveCount(0);
  };
  const menu = async (of: Locator, choice: string) => {
    await of.locator("[data-toggle=dropdown]").click();
    await of.locator(".dropdown-menu.show").getByText(choice, { exact: true }).click();
  };

  await page.locator("#builderQuote .builderTools .builderNewGroup").click();
  await answer("Main stage");
  await saved(() => menu(heading("Video").locator(".builderSectionMenu"), "Main stage"));
  await expect(heading("Video", group("Main stage"))).toBeVisible();

  await test.step("a heading is dragged into a group", async () => {
    await heading("Audio").locator(".builderSectionGrip").hover();
    await page.mouse.down();
    let nudge = 0;
    await expect(async () => {
      const over = (await heading("Video").locator(".builderLine").last().boundingBox())!; // It moves up as the heading passes the group
      await page.mouse.move(over.x + 60 + (nudge++ % 2), over.y + over.height / 2, { steps: 6 });
      await expect(heading("Audio", group("Main stage"))).toHaveCount(1, { timeout: 300 });
    }).toPass({ timeout: 10_000 });
    await saved(() => page.mouse.up());
    expect((await groups(asA, project)).map((name) => name.replace("Audio, Video", "Video, Audio"))).toEqual(["Main stage: Video, Audio"]);
  });
  await expect(group("Main stage").locator(".builderGroupHead")).toContainText(/2 headings · 3 lines\s+£13\.00/);

  await test.step("a group is duplicated, renamed, and a heading taken out of it", async () => {
    await group("Main stage").getByRole("button", { name: "Duplicate" }).click();
    await expect(page.locator(".bootbox input")).toHaveValue("Main stage copy");
    await answer("Main stage 2");
    const headings = (await group("Main stage").locator("h3").allInnerTexts()).join(", ");
    expect(await groups(asA, project)).toEqual([`Main stage: ${headings}`, `Main stage 2: ${headings}`]);
    await expect(group("Main stage 2").locator(".builderGroupHead")).toContainText(/2 headings · 0 lines\s+£0\.00/);
    await expect(group("Main stage").locator(".builderGroupHead"), "the lines stay where they were").toContainText(/2 headings · 3 lines\s+£13\.00/);
    await menu(group("Main stage 2").locator(".builderGroupMenu"), "Rename…");
    await answer("Spare");
    await saved(() => menu(heading("Video", group("Spare")).locator(".builderSectionMenu"), "Outside a group"));
    await expect(page.locator('#builderSections > .builderSection[data-name="Video"]')).toHaveCount(1);
    expect(await groups(asA, project)).toEqual([`Main stage: ${headings}`, "Spare: Audio", "Video"]);
    expect(flat(project), "classic has the headings in the same order").toEqual([...headings.split(", "), "Audio", "Video"]);
    const id = async (of: Locator, name: string) => Number(await of.getAttribute(name));
    await builder(asA, "deleteGroup", { projectsQuoteGroups_id: await id(group("Spare"), "data-group"), deleteSections: 1 });
    await ok(asA, "/api/projects/quote/deleteSection.php", { projectsQuoteSections_id: await id(page.locator('#builderSections > .builderSection[data-name="Video"]'), "data-section") });
    await saved(() => page.evaluate(() => (window as any).quoteLens.refresh()));
    await expect(page.locator("#builderSections > *")).toHaveCount(1);
  });

  await test.step("a template is saved, used and deleted", async () => {
    await menu(group("Main stage").locator(".builderGroupMenu"), "Save as a template…");
    await answer("E2E stage");
    await page.locator('.builderTemplate[data-name="E2E stage"] .builderTemplateUse').click();
    await answer("Second <b>stage</b>");
    await expect(group("Second <b>stage</b>").locator(".builderSection")).toHaveCount(2);
    await group("Second <b>stage</b>").locator(".builderGroupNewSection").click();
    await answer("Lighting");
    await page.locator('.builderTemplate[data-name="E2E stage"] .builderTemplateDelete').click();
    await saved(() => page.locator(".bootbox").getByRole("button", { name: "Delete" }).click());
    await expect(page.locator('.builderTemplate[data-name="E2E stage"]')).toHaveCount(0);
  });

  await test.step("a group is shut, found from the outline and moved", async () => {
    await expect(page.locator(".bootbox, .modal-backdrop")).toHaveCount(0);
    await page.locator("#builderCloseAll").click();
    await expect(heading("Lighting")).toBeHidden();
    await expect(page.locator("#builderOutline .builderOutlineGroup")).toHaveText([/Main stage\s*£13\.00/, /Second <b>stage<\/b>\s*£0\.00/]);
    await page.locator("#builderOutline").getByRole("button", { name: "Lighting" }).click();
    await expect(heading("Lighting")).toBeInViewport();
    await saved(() => menu(group("Second <b>stage</b>").locator(".builderGroupMenu"), "Move up"));
    await expect(page.locator("#builderSections > .builderGroup h2")).toHaveText(["Second <b>stage</b>", "Main stage"]);
    await expect(heading("Audio", group("Main stage")), "what was shut still is").toBeHidden();
  });

  await test.step("deleted with its headings, and without", async () => {
    await menu(group("Second <b>stage</b>").locator(".builderGroupMenu"), "Delete…");
    await saved(() => page.locator(".bootbox").getByRole("button", { name: "Delete its headings too" }).click());
    await expect(page.locator(".bootbox, .modal-backdrop")).toHaveCount(0);
    await menu(group("Main stage").locator(".builderGroupMenu"), "Delete…");
    await saved(() => page.locator(".bootbox").getByRole("button", { name: "Delete the group only" }).click());
    await expect(page.locator(".builderGroup")).toHaveCount(0);
    expect((await page.locator("#builderSections h3").allInnerTexts()).sort()).toEqual(["Audio", "Video"]);
  });
  await context.close();
});
