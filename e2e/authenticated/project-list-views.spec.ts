import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { dbQuery, expect, formData, seedTenants, succeeded, test, type Session, type Tenant } from "../tenants";

/**
 * The projects list's three views: List (grouped by when), Table (sorted, with totals) and Board (a column for each
 * status), the filters they share, the table's columns and saved views. The projects all have the same word in their names, which the tests search for,
 * so other specs' projects stay out of the way.
 */

const word = `Views${Date.now()}`;
const DAY = 86_400_000;
const day = (days: number) => new Date(Date.now() + days * DAY).toISOString().slice(0, 16).replace("T", " ");
type Fields = Parameters<typeof formData>[0];
type Made = Record<"soon" | "stageA" | "quiet" | "now" | "later" | "undated" | "recent" | "earlier" | "archived", number>;

let state: Awaited<ReturnType<typeof loggedInState>>;
let made: Made;
let status: { heading: number; invoiced: number; pastDue: number; closed: number };
let max: { type: number; status: number; project: number };

async function ok(as: Session, endpoint: string, params: Parameters<Session["api"]>[1]) {
  const response = await as.api(`/api/${endpoint}`, params);
  expect(succeeded(response), `${endpoint}: ${response.body.slice(0, 300)}`).toBe(true);
  return response.json.response;
}
const settings = (as: Session, endpoint: string, fields: Fields) => ok(as, `instances/${endpoint}`, { formData: formData(fields) });

test.beforeAll(async ({ browser, asA, seeded: { a, password } }) => {
  max = dbQuery<typeof max>("SELECT (SELECT MAX(projectsTypes_id) FROM projectsTypes) type, (SELECT MAX(projectsStatuses_id) FROM projectsStatuses) status, (SELECT MAX(projects_id) FROM projects) project")[0];
  state = await loggedInState(browser, a.users.full.email, password);

  const newStatus = async (fields: Fields) => (await settings(asA, "projectStatus/new.php", fields)).projectsStatuses_id as number;
  const heading = await newStatus({ projectsStatuses_name: `${word} Returned` });
  status = {
    heading,
    invoiced: await newStatus({ projectsStatuses_name: "Invoiced", projectsStatuses_parent: heading }),
    pastDue: await newStatus({ projectsStatuses_name: "Past due", projectsStatuses_parent: heading }),
    closed: await newStatus({ projectsStatuses_name: `${word} Closed`, projectsStatuses_assetsReleased: 1 }),
  };
  const noFinance = (await settings(asA, "projectTypes/new.php", { projectsTypes_name: `${word} quiet`, projectsTypes_config_finance: 0, projectsTypes_config_subrentals: 0, projectsTypes_config_sales: 0, projectsTypes_config_purchasing: 0 })).projectsTypes_id as number;

  const project = async (name: string, dates: [number, number] | null, more = {}) => {
    const { projects_id: id } = await ok(asA, "projects/new.php", {
      projects_name: `${word} ${name}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, ...more,
      ...(dates ? { projects_dates_use_start: day(dates[0]), projects_dates_use_end: day(dates[1]) } : {}),
    });
    await ok(asA, "projects/data.php", { id }); // Opening a project starts its running totals
    return id as number;
  };
  const pay = (id: number, type: number, amount: string) =>
    ok(asA, "projects/newPayment.php", { formData: formData({ projects_id: id, payments_type: type, payments_amount: amount, payments_quantity: 1, payments_date: "2030-01-02" }) });

  const soon = await project("Festival", [5, 7]);
  made = {
    soon,
    stageA: await project("Main Stage", [5, 6], { projects_parent_project_id: soon }),
    quiet: await project("Green Room", [5, 6], { projects_parent_project_id: soon, projectsType_id: noFinance }),
    now: await project("Running", [-1, 1]),
    later: await project("Summer", [60, 62], { projects_manager: a.users.limited.id }),
    undated: await project("Undated", null),
    recent: await project("Finished", [-10, -8]),
    earlier: await project("Old", [-90, -88]),
    archived: await project("Shelved", [-200, -199]),
  };
  await pay(made.soon, 2, "100.00");
  await pay(made.soon, 1, "25.00");
  await pay(made.stageA, 2, "72.50");
  await pay(made.recent, 2, "40.00");
  await pay(made.recent, 1, "40.00");
  await pay(made.archived, 2, "10.00");
  dbQuery("UPDATE projectsFinanceCache SET projectsFinanceCache_grandTotal = 99900 WHERE projects_id = ?", [made.quiet]); // Its type has finance off, so it isn't counted
  await ok(asA, "projects/changeClient.php", { projects_id: made.later, clients_id: a.clientId });
  await ok(asA, "projects/changeStatus.php", { projects_id: made.recent, projectsStatuses_id: status.closed });
  await ok(asA, "projects/changeStatus.php", { projects_id: made.now, projectsStatuses_id: status.invoiced });
  await ok(asA, "projects/archive.php", { projects_id: made.archived });
});
test.afterAll(() => {
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id > ?", [max.project]);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE projectsStatuses_id > ?", [max.status]);
  dbQuery("UPDATE projectsTypes SET projectsTypes_deleted = 1 WHERE projectsTypes_id > ?", [max.type]);
  seedTenants();
});
test.beforeEach(async ({ page }) => {
  await cacheCdn(page.context());
  await page.context().addCookies(state.cookies);
});

const open = (page: Page, query = "") => page.goto(`/project/list.php?q=${word}${query}`, { waitUntil: "domcontentloaded" });
/** The projects shown, in order, without the word they all have */
const shown = async (page: Page) => (await page.locator(".projectName:visible").allInnerTexts()).map((name) => name.replace(`${word} `, ""));
/** Answers the question that's open, once it has faded in: Bootstrap ignores a dialog being closed before then */
const answer = async (page: Page, button: "accept" | "cancel" | "delete") => {
  await page.waitForFunction(() => { const modal = (window as any).$(".bootbox").data("bs.modal"); return modal && modal._isShown && !modal._isTransitioning; });
  await page.locator(`.bootbox-${button}`).click();
};
const row = (page: Page, id: number) => page.locator("tr", { has: page.locator(`a.projectName[href$="/project/?id=${id}"]`) });

test("the list groups projects by when they are, folds sub-projects under their parent and archives finished ones", async ({ page }) => {
  await open(page, "&view=list");
  await expect(page.locator(".projectsGroupTitle")).toHaveText([
    "Happening now · 1 project", "Next 30 days · 1 project", "Later · 1 project", "No dates yet · 1 project", "Recently finished · 1 project", "Earlier · 1 project",
  ]);
  await expect.poll(() => shown(page)).toEqual(["Running", "Festival", "Summer", "Undated", "Finished", "Old"]);
  await expect(row(page, made.soon).locator(".projectSoon")).toHaveText("In 5 days");
  await expect(row(page, made.recent)).toContainText("8 days ago");
  await expect(row(page, made.undated)).toContainText("No charges yet");
  await expect(row(page, made.now)).toContainText(`${word} Returned / Invoiced`);

  // Folded until asked for, with its money in its parent's
  await expect(row(page, made.soon)).toContainText(/£25\.00 of £172\.50\s*£147\.50 due/);
  await expect(row(page, made.soon)).toContainText("Includes sub-projects");
  const toggle = row(page, made.soon).getByRole("button", { name: "2 sub-projects" });
  await expect(toggle).toHaveAttribute("aria-expanded", "false");
  await toggle.click();
  await expect(toggle).toHaveAttribute("aria-expanded", "true");
  await expect(row(page, made.stageA)).toBeVisible();
  await expect(row(page, made.stageA)).toContainText("£72.50 due");
  await expect(row(page, made.quiet)).toBeVisible();
  await expect(row(page, made.quiet)).not.toContainText("£");

  // Only the finished, closed and paid one can be archived from here. Archived projects are apart from the rest
  await expect(page.locator(".projectArchive")).toHaveCount(1);
  await row(page, made.recent).getByRole("button", { name: "Archive" }).click();
  await answer(page, "accept");
  await expect(row(page, made.recent)).toHaveCount(0);
  const archiveToggle = page.getByRole("navigation", { name: "Active or archived" });
  await expect(archiveToggle.getByRole("link")).toHaveText(["Active 5", "Archived 2"]);
  await archiveToggle.getByRole("link", { name: "Archived" }).click();
  await expect(page).toHaveURL(/archived=1/);
  await expect.poll(() => shown(page)).toEqual(["Finished", "Shelved"]);
  dbQuery("UPDATE projects SET projects_archived = 0 WHERE projects_id = ?", [made.recent]);

  await open(page);
  await page.getByRole("link", { name: `${word} Festival` }).first().click();
  await expect(page).toHaveURL(new RegExp(`/project/\\?id=${made.soon}$`));
});

test("projects are found by name, client and number, and narrowed by status and manager", async ({ page, seeded: { a, b } }) => {
  const names = async (query: string) => {
    await page.goto(`/project/list.php?${query}`, { waitUntil: "domcontentloaded" });
    return shown(page);
  };
  expect(await names(`view=list&q=${encodeURIComponent(`#${made.now}`)}`)).toEqual(["Running"]);
  expect(await names(`q=${made.later}`)).toContain("Summer");
  // The client's name finds the project. A sub-project brings its parent, opened to show it
  expect(await names(`q=${a.marker}+client`)).toContain("Summer");
  expect(await names(`q=${word}+Main`)).toEqual(["Festival", "Green Room", "Main Stage"]);
  expect(await names(`q=${word}+%25`)).toEqual([]); // Not a wildcard
  // Another business's client, status or manager is no filter of ours: it finds nothing, rather than everything
  for (const filter of [`client=${b.clientId}`, `status=${b.projectStatusIds.first}`, `manager=${b.users.full.id}`]) expect(await names(filter), filter).toEqual([]);

  await open(page);
  const chips = page.getByRole("navigation", { name: "Status" });
  await chips.getByRole("link", { name: `${word} Returned 1` }).click();
  await expect(page).toHaveURL(new RegExp(`status=${status.heading}`));
  await expect.poll(() => shown(page)).toEqual(["Running"]);
  await page.getByRole("link", { name: `Remove filter: Status: ${word} Returned` }).click();
  await expect(page).not.toHaveURL(/status=/);

  await page.getByRole("combobox", { name: "Manager" }).selectOption(String(a.users.limited.id));
  await expect(page).toHaveURL(new RegExp(`manager=${a.users.limited.id}`));
  await expect.poll(() => shown(page)).toEqual(["Summer"]);
});

test("the table sorts by any column, totals every match and has its quick views", async ({ page, asA }) => {
  await open(page, "&view=table&pageLimit=2");
  await expect.poll(() => shown(page)).toEqual(["Summer", "Festival"]); // The latest start first
  // The totals are of every active project, not only the two on this page, and are what the projects themselves say
  const sums = { total: 0, paid: 0 };
  for (const id of [made.soon, made.stageA, made.now, made.later, made.undated, made.recent, made.earlier]) {
    const { payments } = (await ok(asA, "projects/data.php", { id })).FINANCIALS;
    sums.total += Number(payments.total.amount) + Number(payments.received.total.amount);
    sums.paid += Number(payments.received.total.amount);
  }
  expect(sums).toEqual({ total: 21250, paid: 6500 });
  await expect(page.locator(".projectsTable tfoot td")).toHaveText(["", "6 projects", "£212.50", "£65.00", "£147.50"]);

  await open(page); // Remembers the table
  await page.getByRole("link", { name: "Project", exact: true }).click();
  await expect(page.getByRole("columnheader", { name: "Project" })).toHaveAttribute("aria-sort", "ascending");
  await expect.poll(() => shown(page)).toEqual(["Festival", "Finished", "Old", "Running", "Summer", "Undated"]);
  await page.getByRole("link", { name: "Total", exact: true }).click();
  await expect(page).toHaveURL(/sort=total&dir=desc/);
  await expect.poll(async () => (await shown(page)).slice(0, 2)).toEqual(["Festival", "Finished"]);

  const presets = page.getByRole("navigation", { name: "Quick views" });
  await presets.getByRole("link", { name: "Unpaid balances" }).click();
  await expect(presets.locator("[aria-current]")).toHaveText("Unpaid balances");
  await expect.poll(() => shown(page)).toEqual(["Festival", "Shelved"]);
  await expect(row(page, made.archived)).toContainText("· archived");
  await presets.getByRole("link", { name: "Upcoming" }).click();
  await expect(presets.locator("[aria-current]")).toHaveText("Upcoming");
  await expect.poll(() => shown(page)).toEqual(["Running", "Festival", "Summer", "Undated"]);
  await presets.getByRole("link", { name: "Everything" }).click();
  await expect(page.locator(".projectsTable tfoot")).toContainText("7 projects");
  await presets.getByRole("link", { name: "My projects" }).click();
  await expect(page).toHaveURL(/manager=/);
  await expect.poll(() => shown(page)).not.toContain("Summer");
  // Sorted by every column without an error, including ones with nothing in them
  for (const sort of ["id", "client", "end", "status", "paid", "balance", "nonsense"]) {
    await open(page, `&view=table&sort=${sort}&dir=asc`);
    expect(await shown(page), sort).toHaveLength(6);
  }
});

test("the table's columns are chosen, stay chosen, and are kept with everything else in a saved view", async ({ page, asA, asLimitedA, tenants: { a } }) => {
  const heads = page.locator(".projectsTable thead th");
  /** How many columns the heading, the first project and the totals each have, counting a cell across several as several */
  const widths = () => page.locator(".projectsTable").evaluate((table: HTMLTableElement) =>
    [table.tHead!, table.tBodies[0], table.tFoot!].map((part) => [...part.rows[0].cells].reduce((sum, cell) => sum + cell.colSpan, 0)));
  await open(page, "&view=table");
  await expect(heads).toHaveText(["#", "Project", "Client", "Starts", "Ends", "Status", "Total", "Paid", "Balance"]);
  await page.getByRole("button", { name: "Columns" }).click();
  for (const name of ["Client", "Paid"]) await page.getByRole("checkbox", { name }).uncheck();
  await page.getByRole("checkbox", { name: "Manager" }).check();
  await page.getByRole("button", { name: "Apply" }).click();
  await expect(heads).toHaveText(["#", "Project", "Manager", "Starts", "Ends", "Status", "Total", "Balance"]);
  expect(await widths()).toEqual([8, 8, 8]);
  await expect(page.locator(".projectsTable tfoot td")).toHaveText(["", "6 projects", "£212.50", "£147.50"]);
  await expect(row(page, made.soon).locator("td").nth(6)).toHaveText("£172.50");
  await page.getByRole("link", { name: "Total", exact: true }).click();
  await expect(page).toHaveURL(/cols=manager%2Cstart%2Cend%2Cstatus%2Ctotal%2Cbalance.*sort=total&dir=desc/);
  await expect(heads).toHaveCount(8);

  // Saved, it's what the page opens with, but only when nothing else is asked for
  const saved = page.locator(".projectsSaved-button");
  const name = `<b>${word}</b> & "owed"`;
  await saved.click();
  await page.getByRole("button", { name: "Save as new view" }).click();
  await page.locator("#savedViewName").fill(name);
  await page.getByLabel("Open this when I open Projects").check();
  await page.getByLabel("Share with everyone in the business").check();
  await answer(page, "accept");
  await expect(saved).toHaveText(name);
  const address = new URL(page.url()).searchParams;
  await page.goto("/project/list.php", { waitUntil: "domcontentloaded" });
  const opened = new URL(page.url()).searchParams;
  for (const params of [address, opened]) params.sort();
  expect(opened.toString()).toBe(address.toString());
  await expect(heads).toHaveText(["#", "Project", "Manager", "Starts", "Ends", "Status", "Total", "Balance"]);
  await expect(page.getByRole("columnheader", { name: "Total" })).toHaveAttribute("aria-sort", "descending");
  await expect(page.getByRole("navigation", { name: "Quick views" }).locator("[aria-current]")).toHaveText(name);

  // Somebody else has it as a shared view, which isn't their default and which they can't change
  const theirs = await asLimitedA.request.get("/project/list.php");
  expect(new URL(theirs.url()).search).toBe("");
  const limited = await theirs.text();
  expect(limited).toContain(`&lt;b&gt;${word}&lt;/b&gt; &amp; &quot;owed&quot;`);
  expect(limited).toContain(`Shared by Full ${a.marker}`);
  expect(limited).not.toMatch(/class="[^"]*projectsSavedEdit|private view|Opens by default/);
  const id = Number(opened.get("saved"));
  for (const endpoint of ["save", "delete"]) expect(succeeded(await asLimitedA.api(`/api/projects/listViews/${endpoint}.php`, { projectsListViews_id: id, name: "Theirs" })), endpoint).toBe(false);
  // One of their own takes over as their default from the last, and never holds anything but the page's parameters
  const own = async (label: string) => (await ok(asLimitedA, "projects/listViews/save.php", { name: label, params: JSON.stringify({ view: "board", evil: "1", page: 3 }), isDefault: 1 })).projectsListViews_id;
  const ids = [await own("First"), await own("Second")];
  expect(dbQuery("SELECT projectsListViews_id id, projectsListViews_isDefault d, projectsListViews_params p FROM projectsListViews WHERE users_userid = ? ORDER BY 1", [a.users.limited.id]))
    .toEqual(ids.map((id, i) => ({ id, d: i, p: '{"view":"board"}' })));
  for (const params of ['{"view":"nonsense"}', '{"q":["x"]}', "[", JSON.stringify({ q: "x".repeat(256) })]) expect(succeeded(await asA.api("/api/projects/listViews/save.php", { name: "Bad", params })), params).toBe(false);
  dbQuery("DELETE FROM projectsListViews WHERE users_userid = ?", [a.users.limited.id]);

  expect((await asLimitedA.page("/project/list.php?view=table&sort=balance&cols=none")).body).toContain("Sorted by Balance, which is hidden.");

  // Changed, and the change saved to it
  await page.getByRole("navigation", { name: "View" }).getByRole("link", { name: "List" }).click();
  await expect(saved).toHaveText(`${name}· changed`);
  await saved.click();
  await page.getByRole("button", { name: "Save changes" }).click();
  await expect(saved).toHaveText(name);
  // On a phone the menu fits. Opened from it, then renamed, then deleted, which leaves the page as it was before
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto("/project/list.php?view=list", { waitUntil: "domcontentloaded" });
  await saved.click();
  const box = (await page.locator(".projectsSaved-menu").boundingBox())!;
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(390);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  await page.locator(".projectsSaved-menu").getByRole("link", { name }).click();
  await expect(page).toHaveURL(new RegExp(`saved=${id}`));
  await expect(page.locator(".projectName").first()).toContainText(word);
  const edit = async () => {
    await saved.click();
    await page.locator(`.projectsSavedEdit[data-id="${id}"]`).click();
    await expect(page.getByLabel("Open this when I open Projects")).toBeChecked();
  };
  await edit();
  await page.locator("#savedViewName").fill("Renamed");
  await answer(page, "accept");
  await expect(saved).toHaveText("Renamed");
  await edit();
  await answer(page, "delete");
  await answer(page, "accept");
  await expect(saved).toHaveText("Saved views");
  await page.goto("/project/list.php", { waitUntil: "domcontentloaded" });
  expect(new URL(page.url()).search).toBe("");
});

test("the board has a column for each status, and moving a card changes the project's", async ({ page, asLimitedA, tenants: { a } }) => {
  await page.setViewportSize({ width: 1500, height: 1600 }); // The whole board on the screen, to drag across
  await open(page, "&view=board");
  const column = (id: number) => page.locator(`.projectsBoardCards[data-status="${id}"]`);
  const card = (id: number) => page.locator(`.projectsBoardCard[data-id="${id}"]`);
  const first = column(a.projectStatusIds.first);
  await expect(first.locator(".projectName")).toHaveText(["Old", "Festival", "Summer", "Undated"].map((name) => `${word} ${name}`));
  await expect(card(made.soon).locator(".projectsBoardSub")).toHaveText([`${word} Green Room`, `${word} Main Stage`]);
  // A sub-status's projects are in its heading's column, and the card says which
  await expect(column(status.heading).locator(card(made.now))).toContainText(`${word} Returned / Invoiced`);

  // From the menu, and still there after the page loads again
  await card(made.soon).getByRole("button", { name: /^Move/ }).click();
  await card(made.soon).getByRole("button", { name: `${word} Returned / Past due` }).click();
  await expect(column(status.heading).locator(card(made.soon))).toContainText("Past due");
  await page.reload({ waitUntil: "domcontentloaded" });
  await expect(column(status.heading).locator(card(made.soon))).toBeVisible();

  const drag = async (id: number, to: number) => {
    const target = column(to);
    await card(id).scrollIntoViewIfNeeded();
    const from = (await card(id).boundingBox())!;
    const end = (await target.boundingBox())!;
    await page.mouse.move(from.x + from.width / 2, from.y + 40);
    await page.mouse.down();
    for (let step = 1; step <= 15; step++) {
      await page.mouse.move(from.x + from.width / 2 + ((end.x + end.width / 2 - from.x - from.width / 2) * step) / 15, from.y + 40 + ((end.y + 20 - from.y - 40) * step) / 15);
      await page.waitForTimeout(20);
    }
    await page.waitForTimeout(200); // Let Sortable settle on the drop position
    await page.mouse.up();
  };
  // Dragged onto a heading, it asks which sub-status, and goes back if none is chosen
  await drag(made.undated, status.heading);
  await expect(page.locator(".bootbox")).toContainText(`Which ${word} Returned status?`);
  await answer(page, "cancel");
  await expect(first.locator(card(made.undated))).toBeVisible();
  // One that can't be changed goes back too, and says why
  await expect(page.locator(".bootbox")).toHaveCount(0);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_retired = 1 WHERE projectsStatuses_id = ?", [a.projectStatusIds.second]);
  await drag(made.undated, a.projectStatusIds.second);
  await expect(page.locator(".bootbox")).toContainText("no longer used");
  await expect(first.locator(card(made.undated))).toBeVisible();
  await answer(page, "accept");
  await expect(page.locator(".bootbox")).toHaveCount(0);
  dbQuery("UPDATE projectsStatuses SET projectsStatuses_retired = 0 WHERE projectsStatuses_id = ?", [a.projectStatusIds.second]);
  await drag(made.undated, a.projectStatusIds.second);
  await expect.poll(() => dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projects WHERE projects_id = ?", [made.undated])[0].id).toBe(a.projectStatusIds.second);

  // Without the permission there's nothing to move a card with
  const limited = (await asLimitedA.page(`/project/list.php?q=${word}&view=board`)).body;
  expect(limited).toContain(`${word} Festival`);
  expect(limited).not.toMatch(/Move to|projectMove|Sortable\.min\.js/);
  await asLimitedA.page("/project/list.php?view=list"); // The view is remembered, and other specs open this page
});
