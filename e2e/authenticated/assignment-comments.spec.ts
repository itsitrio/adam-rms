import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, test } from "../tenants";

/**
 * Comments on a project's asset lines, set from the asset list's Set comment button. A blank comment removes it,
 * and a bare number - more likely meant for the Set discount button beside it - is only saved once confirmed.
 */

function commentOf(line: number) {
  return dbQuery<{ c: string | null }>("SELECT assetsAssignments_comment c FROM assetsAssignments WHERE assetsAssignments_id = ?", [line])[0].c;
}

test("setting, clearing and confirming a numeric comment from the project's asset list", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-11-02 09:00:00", end: "2036-11-02 18:00:00" });
  const asset = await newAsset(asA, a);
  expect((await assign(asA, a, project, asset)).json).toMatchObject({ result: true });
  const [{ id: line }] = dbQuery<{ id: number }>(
    "SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, asset],
  );

  const openPrompt = async () => {
    await page.getByRole("link", { name: "Assets List" }).click();
    await page.locator("#asset-list-tab-thisinstance").click();
    await page.locator("#expandAll").click();
    await page.locator(`.assetAssignmentCheckbox[data-assetassignmentid="${line}"]`).check();
    await page.locator("#setAssetAssignmentComment").click();
  };
  await page.goto(`/project/?id=${project}`, { waitUntil: "domcontentloaded" });

  // Text is saved straight away
  await openPrompt();
  await page.locator(".bootbox-input-text").fill("Needs new batteries");
  await Promise.all([page.waitForEvent("load"), page.getByRole("button", { name: "OK" }).click()]);
  expect(commentOf(line)).toBe("Needs new batteries");

  // A bare number asks first, and cancelling leaves the comment as it was
  await openPrompt();
  await page.locator(".bootbox-input-text").fill("100");
  await page.getByRole("button", { name: "OK" }).click();
  await expect(page.locator(".modal-title", { hasText: "Save as a comment?" })).toBeVisible();
  await page.getByRole("button", { name: "Cancel" }).click();
  expect(commentOf(line)).toBe("Needs new batteries");

  // Blank removes it
  await page.goto(`/project/?id=${project}`, { waitUntil: "domcontentloaded" });
  await openPrompt();
  await page.locator(".bootbox-input-text").fill("");
  await Promise.all([page.waitForEvent("load"), page.getByRole("button", { name: "OK" }).click()]);
  expect(commentOf(line)).toBeNull();

  // And a number is saved once confirmed
  await openPrompt();
  await page.locator(".bootbox-input-text").fill("100");
  await page.getByRole("button", { name: "OK" }).click();
  await Promise.all([page.waitForEvent("load"), page.getByRole("button", { name: "Save comment" }).click()]);
  expect(commentOf(line)).toBe("100");
});
