import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, test } from "../tenants";
import { openTab } from "../tabs";

/**
 * The Asset Dispatch tab of a project: the statuses are split into the parts of the journey their effects mark
 * (in the warehouse, out on the job, back in the warehouse), shown as a board or a list, and assets are moved with
 * a row's button, by dragging on the board, several at once with the tick boxes, or by scanning. One page load covers all of it.
 */
test("the Asset Dispatch tab splits statuses into the parts of the journey, as a board or a list, and moves assets one, several or by scan", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  // After the business's own two statuses, which have no effect: one more in the warehouse, two out, one back
  const [prep, loaded, onSite, returned] = ([["Dispatch test prepped", null], ["Dispatch test loaded", "LEAVES_WAREHOUSE"], ["Dispatch test on site", null], ["Dispatch test returned", "RETURNS_TO_WAREHOUSE"]] as const).map(([name, effect], i) => {
    dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_order, assetsAssignmentsStatus_deleted, assetsAssignmentsStatus_effect) VALUES (?, ?, ?, 0, ?)", [a.instanceId, name, 920 + i, effect]);
    return dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id;
  });
  try {
    const project = await newProject(asA, a, a.users.full.id, { start: "2037-05-03 09:00:00", end: "2037-05-04 18:00:00" });
    const assets: number[] = [];
    for (let i = 0; i < 3; i++) {
      const asset = await newAsset(asA, a);
      expect((await assign(asA, a, project, asset)).json).toMatchObject({ result: true });
      assets.push(asset);
    }
    expect((await asA.api("/api/projects/assets/setStatus.php", { instances_id: a.instanceId, projects_id: project, assetsAssignments_status: prep })).json).toMatchObject({ result: true });
    const tags = assets.map((asset) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag);
    const statusOf = (asset: number) => dbQuery<{ s: number }>("SELECT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE projects_id = ? AND assets_id = ?", [project, asset])[0].s;

    await page.goto(`/project/?id=${project}`);
    await openTab(page, "#assets-board");
    const tab = page.locator("#asset-board-thisinstance .dispatch");
    const card = (i: number) => tab.locator(`.assetDispatchAssetList-card[data-asset="${assets[i]}"]`);
    const stage = (id: number) => tab.locator(`.dispatch-stage[data-statusid="${id}"]`);
    const phases = tab.locator(".dispatch-phase");
    const counts = () => phases.locator(".dispatch-phaseCount").allTextContents();

    // A wide screen opens on the board, at the first part of the journey with assets in it
    await expect(tab).toHaveAttribute("data-view", "board");
    await expect(phases.locator(".dispatch-phaseName")).toHaveText(["In the warehouse", "Out on the job", "Back in the warehouse"]);
    await expect(phases.nth(0)).toHaveClass(/active/);
    expect(await counts()).toEqual(["3", "0", "0"]);
    await expect(stage(prep)).toBeVisible();
    // The first status of the next part stands beside the board; later ones wait for their part
    await expect(stage(loaded)).toHaveClass(/is-gate/);
    await expect(stage(onSite)).toBeHidden();
    await expect(stage(returned)).toBeHidden();

    // A card dragged onto that strip goes to its status
    const from = (await card(0).locator(".dispatch-name").boundingBox())!, to = (await stage(loaded).boundingBox())!;
    await page.mouse.move(from.x + 20, from.y + from.height / 2);
    await page.mouse.down();
    await page.mouse.move(from.x + 60, from.y + from.height / 2, { steps: 4 });
    await page.mouse.move(to.x + to.width / 2, to.y + 60, { steps: 12 });
    await page.mouse.up();
    await expect.poll(() => statusOf(assets[0])).toBe(loaded);
    await expect.poll(counts).toEqual(["2", "1", "0"]);

    // The list, where ticking assets at one status offers the next for all of them
    await tab.locator('.dispatch-view[data-view="list"]').click();
    await expect(tab).toHaveAttribute("data-view", "list");
    await expect(card(0)).toBeHidden();
    await card(1).locator(".dispatch-check").check();
    await card(2).locator(".dispatch-check").check();
    await expect(tab.locator(".dispatch-selectedCount")).toHaveText("2 selected");
    await expect(tab.locator(".dispatch-bulkTarget")).toHaveValue(String(loaded));
    await tab.locator(".dispatch-bulkMove").click();
    await expect.poll(() => [statusOf(assets[1]), statusOf(assets[2])]).toEqual([loaded, loaded]);
    await expect.poll(counts).toEqual(["0", "3", "0"]);
    await expect(tab.locator(".dispatch-none")).toBeVisible();
    await expect(tab.locator(".dispatch-barSelected")).toBeHidden();

    // The next part of the journey, narrowed to one status and by a search
    await phases.nth(1).click();
    await expect(card(0)).toBeVisible();
    await card(0).locator(".assetDispatchAssetList-statusNextButton").click();
    await expect.poll(() => statusOf(assets[0])).toBe(onSite);
    await tab.locator(`.dispatch-chip[data-statusid="${onSite}"]`).click();
    await expect(card(0)).toBeVisible();
    await expect(card(1)).toBeHidden();
    await tab.locator('.dispatch-chip[data-statusid=""]').click();
    await expect(card(1)).toBeVisible();
    await tab.locator(".dispatch-search").fill(tags[2]);
    await expect(card(2)).toBeVisible();
    await expect(card(1)).toBeHidden();
    await tab.locator(".dispatch-search").fill("");

    // A phone always gets the list, under each status's heading, and scans from the bar at the foot of the screen
    await page.setViewportSize({ width: 390, height: 800 });
    await expect(tab).toHaveAttribute("data-view", "list");
    await expect(stage(loaded).locator(".dispatch-stageHead")).toBeVisible();
    await expect(tab.locator(".dispatch-scan")).toBeHidden();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), "no sideways scroll").toBe(true);
    await tab.locator(".dispatch-bar .dispatch-camera").click();
    const dialog = page.locator("#dispatchScanModal");
    await expect(dialog).toBeVisible();
    await dialog.locator("#dispatchScanTarget").selectOption(String(returned));
    await expect(dialog.locator("#dispatchScanProgress")).toHaveText("0 of 3 at Dispatch test returned");
    await dialog.locator("#barcodeScanTextInputDispatch").fill(tags[1]);
    await dialog.locator("#barcodeScanTextInputDispatch").press("Enter");
    await expect.poll(() => statusOf(assets[1])).toBe(returned);
    await expect(dialog.locator("#dispatchScanLog")).toContainText("is now Dispatch test returned");
    await expect(dialog.locator("#dispatchScanProgress")).toHaveText("1 of 3 at Dispatch test returned");
    // A scan of the wrong thing can be undone, and one the project doesn't have says so
    await dialog.locator("#dispatchScanLog .dispatch-undo").click();
    await expect.poll(() => statusOf(assets[1])).toBe(loaded);
    await dialog.locator("#barcodeScanTextInputDispatch").fill("no-such-tag-anywhere");
    await dialog.locator("#barcodeScanTextInputDispatch").press("Enter");
    await expect(dialog.locator("#dispatchScanLog .alert-danger")).toContainText("no-such-tag-anywhere");
  } finally {
    dbQuery(`UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id IN (${[prep, loaded, onSite, returned].join(",")})`);
  }
});
