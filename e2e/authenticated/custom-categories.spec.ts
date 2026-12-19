import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { dbQuery, expect, test } from "../tenants";

/**
 * Category groups and categories come from different tables, so a business's group and category can have the
 * same ID. Each one's edit button must still open its own modal and save its own record.
 */
test("a category group and a category with the same ID each open and save their own edit modal", async ({ browser, tenants: { a, password } }) => {
  const [{ next }] = dbQuery<{ next: number }>(
    "SELECT GREATEST((SELECT MAX(assetCategoriesGroups_id) FROM assetCategoriesGroups), (SELECT MAX(assetCategories_id) FROM assetCategories)) + 1 AS next",
  );
  const groupName = `${a.marker} clash group ${next}`;
  const categoryName = `${a.marker} clash category ${next}`;
  dbQuery(
    "INSERT INTO assetCategoriesGroups (assetCategoriesGroups_id, assetCategoriesGroups_name, assetCategoriesGroups_fontAwesome, assetCategoriesGroups_order, instances_id, assetCategoriesGroups_deleted) VALUES (?, ?, 'fas fa-box', 98, ?, 0)",
    [next, groupName, a.instanceId],
  );
  dbQuery(
    "INSERT INTO assetCategories (assetCategories_id, assetCategories_name, assetCategories_fontAwesome, assetCategories_rank, assetCategoriesGroups_id, instances_id, assetCategories_deleted) VALUES (?, ?, 'fas fa-box', 98, ?, ?, 0)",
    [next, categoryName, next, a.instanceId],
  );

  const state = await loggedInState(browser, a.users.full.email, password);
  const context = await browser.newContext();
  await cacheCdn(context);
  await context.addCookies(state.cookies);
  const page = await context.newPage();
  try {
    const editRecord = async (rowName: string, newName: string) => {
      await page.goto("/instances/customCategories.php");
      await page.locator("tr", { hasText: rowName }).locator('button[data-toggle="modal"]').click();
      const modal = page.locator(".modal.show");
      await expect(modal.locator(".modal-title")).toHaveText(`Edit ${rowName}`);
      await modal.locator('input[type="text"]').fill(newName);
      await Promise.all([page.waitForEvent("load"), modal.getByRole("button", { name: "Save changes" }).click()]);
    };

    await editRecord(groupName, `${groupName} renamed`);
    expect(dbQuery("SELECT assetCategoriesGroups_name AS name FROM assetCategoriesGroups WHERE assetCategoriesGroups_id = ?", [next])).toEqual([{ name: `${groupName} renamed` }]);
    expect(dbQuery("SELECT assetCategories_name AS name FROM assetCategories WHERE assetCategories_id = ?", [next])).toEqual([{ name: categoryName }]);

    await editRecord(categoryName, `${categoryName} renamed`);
    expect(dbQuery("SELECT assetCategories_name AS name FROM assetCategories WHERE assetCategories_id = ?", [next])).toEqual([{ name: `${categoryName} renamed` }]);
    expect(dbQuery("SELECT assetCategoriesGroups_name AS name FROM assetCategoriesGroups WHERE assetCategoriesGroups_id = ?", [next])).toEqual([{ name: `${groupName} renamed` }]);
  } finally {
    await context.close();
    dbQuery("UPDATE assetCategories SET assetCategories_deleted = 1 WHERE assetCategories_id = ?", [next]);
    dbQuery("UPDATE assetCategoriesGroups SET assetCategoriesGroups_deleted = 1 WHERE assetCategoriesGroups_id = ?", [next]);
  }
});
