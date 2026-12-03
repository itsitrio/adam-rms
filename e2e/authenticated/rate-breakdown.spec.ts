import { assign, newProject } from "../projects";
import { dbQuery, expect, formData, type Session, type Tenant, test } from "../tenants";

/**
 * Quotes and invoices can show how each line's price was worked out: the project's duration in weeks and days, at
 * the item's week and day rates - "1 wk × £50.00 + 3 days × £10.00".
 */

async function ok(response: Promise<{ json: any }>, what: string) {
  expect((await response).json, what).toMatchObject({ result: true });
}

/** The PDF is built in the browser from a script, where Twig's JS escaping writes spaces and the like as " " */
function jsEscaped(text: string) {
  return text.replace(/[^A-Za-z0-9,._]/g, (c) => `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`);
}

async function assetOfType(session: Session, t: Tenant, name: string) {
  const type = await session.api("/api/assets/newAssetType.php", { instances_id: t.instanceId, formData: formData({
    manufacturers_id: t.manufacturerId, assetCategories_id: t.categoryId, assetTypes_name: name, assetTypes_dayRate: "10.00", assetTypes_weekRate: "50.00",
  }) });
  expect(type.json, "creating the asset type").toMatchObject({ result: true });
  const asset = await session.api("/api/assets/newAssetFromType.php", { instances_id: t.instanceId, formData: formData({ assetTypes_id: type.json.response.assetTypes_id }) });
  return asset.json.response.assets_id as number;
}

test("quotes can show the rate calculation behind each line's price", async ({ asA, tenants: { a } }) => {
  const stamp = Date.now();
  const rated = await assetOfType(asA, a, `Rated light ${stamp}`);
  const fixed = await assetOfType(asA, a, `Fixed light ${stamp}`);
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-12-01 09:00:00", end: "2036-12-01 18:00:00" });
  for (const asset of [rated, fixed]) await ok(assign(asA, a, project, asset), "assigning");
  const fixedAssignment = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, fixed])[0].id;
  await ok(asA.api("/api/projects/assets/setPrice.php", { instances_id: a.instanceId, assetsAssignments: [fixedAssignment], assetsAssignments_customPrice: "99.00" }), "giving one a custom price");
  await ok(asA.api("/api/projects/changeProjectFinanceDurationMaths.php", { instances_id: a.instanceId, projects_id: project, projects_dates_finances_days: 3, projects_dates_finances_weeks: 1 }), "pricing for a week and three days");

  const open = async (options: string) => {
    const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&finance=1&assets=1&prices=1${options}`);
    expect(page.status).toBe(200);
    return page.body;
  };
  const breakdown = jsEscaped("1 wk × £50.00 + 3 days × £10.00");

  await test.step("it isn't shown unless asked for", async () => {
    const body = await open("");
    expect(body).toContain(`'${jsEscaped("£80.00")}'`);
    expect(body).not.toContain(breakdown);
  });

  await test.step("asked for, each line shows its calculation, and the list says what the project is priced for", async () => {
    const body = await open("&rateBreakdown=on");
    expect(body).toContain(breakdown);
    expect(body).toContain(jsEscaped("Fixed price"));
    expect(body).toContain("Equipment is priced for 1 week and 3 days");
  });

  await test.step("it needs prices to be shown", async () => {
    const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&finance=1&assets=1&rateBreakdown=on`);
    expect(page.body).not.toContain(breakdown);
  });
});
