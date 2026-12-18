import { assign, newProject } from "../projects";
import { dbQuery, expect, formData, type Session, test, type Tenant } from "../tenants";

/**
 * Two things an unserialized asset (one row holding a quantity of interchangeable units) can now record:
 *
 * - Purchase batches: units bought on a date at a cost per unit. The reports work out book value batch by batch;
 *   an asset with no batches keeps its single purchase cost and date.
 * - Units out of order: a maintenance job can take some of the asset's units out of service instead of all of
 *   them. While the job's block switch is on, only those units are unavailable (asset-availability.spec.ts checks
 *   the booking side of this; this spec covers sending out, reducing the quantity held and the pages).
 *
 * Every test makes its own assets, jobs and projects.
 */

let n = 0;
/** One day in 2036 per test, so bookings made by different tests never overlap */
const dates = () => { n += 1; const d = String(n).padStart(2, "0"); return { start: `2036-02-${d} 09:00:00`, end: `2036-02-${d} 18:00:00` }; };

async function newUnserializedAsset(session: Session, t: Tenant, quantity: number) {
  const created = await session.api("/api/assets/newAssetFromType.php", {
    instances_id: t.instanceId, formData: formData({ assetTypes_id: t.assetTypeId, assets_unserialized: 1, assets_quantity: quantity }),
  });
  expect(created.json, "creating the asset").toMatchObject({ result: true });
  return created.json.response.assets_id as number;
}

function saveBatch(session: Session, t: Tenant, fields: Record<string, string | number>) {
  return session.api("/api/assets/purchaseBatches/save.php", { instances_id: t.instanceId, ...fields });
}

async function addBatch(session: Session, t: Tenant, assetId: number, quantity: number, date: string, unitCost: string, note = "") {
  const saved = await saveBatch(session, t, {
    assets_id: assetId, assetsPurchaseBatches_quantity: quantity, assetsPurchaseBatches_date: date, assetsPurchaseBatches_unitCost: unitCost, assetsPurchaseBatches_note: note,
  });
  expect(saved.json, "adding the batch").toMatchObject({ result: true });
  return saved.json.response.assetsPurchaseBatches_id as number;
}

const batchesOf = (assetId: number) => dbQuery<{ quantity: number; date: string; unitCost: number; note: string | null; deleted: number }>(
  `SELECT assetsPurchaseBatches_quantity quantity, DATE_FORMAT(assetsPurchaseBatches_date, '%Y-%m-%d') date, assetsPurchaseBatches_unitCost unitCost,
     assetsPurchaseBatches_note note, assetsPurchaseBatches_deleted deleted FROM assetsPurchaseBatches WHERE assets_id = ? ORDER BY assetsPurchaseBatches_id`, [assetId]);

const tagOf = (assetId: number) => dbQuery<{ tag: string; type: number }>("SELECT assets_tag tag, assetTypes_id type FROM assets WHERE assets_id = ?", [assetId])[0];

async function newJob(session: Session, t: Tenant, assetId: number, block = true, dispatch?: { mode: string; overridable: number }) {
  const created = await session.api("/api/maintenance/newJob.php", {
    instances_id: t.instanceId, formData: formData({ maintenanceJobs_assets: String(assetId), maintenanceJobs_title: "Some lamps blown", maintenanceJobs_priority: 5 }),
  });
  expect(created.json, "creating the job").toMatchObject({ result: true });
  const job: number = created.json.response.maintenanceJobs_id;
  if (block) await expect(session.api("/api/maintenance/job/changeBlock.php", { instances_id: t.instanceId, maintenanceJobs_id: job, maintenanceJobs_blockAssets: 1 })).resolves.toMatchObject({ json: { result: true } });
  if (dispatch) {
    await expect(session.api("/api/maintenance/job/changeDispatchHold.php", {
      instances_id: t.instanceId, maintenanceJobs_id: job, maintenanceJobs_dispatchMode: dispatch.mode, maintenanceJobs_dispatchOverridable: dispatch.overridable,
    })).resolves.toMatchObject({ json: { result: true } });
  }
  return job;
}

function setUnits(session: Session, t: Tenant, job: number, assetId: number, units: number | "") {
  return session.api("/api/maintenance/job/setAssetUnits.php", { instances_id: t.instanceId, maintenanceJobs_id: job, assets_id: assetId, maintenanceJobsAssets_quantity: units });
}

async function assignUnits(session: Session, t: Tenant, projectId: number, assetId: number, quantity: number) {
  return session.api("/api/projects/assets/assign.php", { instances_id: t.instanceId, projects_id: projectId, assets_id: assetId, assetsAssignments_quantity: quantity });
}

test.describe("purchase batches", () => {
  test("can be added, changed and removed, and are listed on the asset's Purchase tab", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 20);
    const first = await addBatch(asA, a, asset, 8, "2024-03-01", "12.50", "First order");
    await addBatch(asA, a, asset, 4, "2025-01-15", "£14.00");
    expect(batchesOf(asset)).toEqual([
      { quantity: 8, date: "2024-03-01", unitCost: 1250, note: "First order", deleted: 0 },
      { quantity: 4, date: "2025-01-15", unitCost: 1400, note: null, deleted: 0 },
    ]);

    const { tag, type } = tagOf(asset);
    let page = (await asA.page(`/asset.php?id=${type}&asset=${asset}`)).body;
    expect(page).toContain('id="assetPurchaseBatches"');
    expect(page).toContain("First order");
    expect(page).toContain("£12.50");
    expect(page).toContain("£100.00"); // 8 x £12.50
    // 12 of the 20 units held have a recorded purchase - the rest is older stock
    expect(page).toContain("12 of the 20 units held");
    expect(tag).toBeTruthy();

    expect((await saveBatch(asA, a, { assetsPurchaseBatches_id: first, assetsPurchaseBatches_quantity: 10, assetsPurchaseBatches_unitCost: "11.00" })).json).toMatchObject({ result: true });
    expect(batchesOf(asset)[0]).toEqual({ quantity: 10, date: "2024-03-01", unitCost: 1100, note: "First order", deleted: 0 });

    expect((await asA.api("/api/assets/purchaseBatches/delete.php", { instances_id: a.instanceId, assetsPurchaseBatches_id: first })).json).toMatchObject({ result: true });
    expect(batchesOf(asset).map((b) => b.deleted)).toEqual([1, 0]); // Kept, marked deleted
    page = (await asA.page(`/asset.php?id=${type}&asset=${asset}`)).body;
    expect(page).not.toContain("First order");
    expect(page).toContain("4 of the 20 units held");
  });

  test("are checked before they're saved, and only an unserialized asset has them", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 5);
    const refused = async (fields: Record<string, string | number>) => expect((await saveBatch(asA, a, { assets_id: asset, assetsPurchaseBatches_quantity: 1, assetsPurchaseBatches_date: "2024-01-01", assetsPurchaseBatches_unitCost: "1.00", ...fields })).json).toMatchObject({ result: false });
    await refused({ assetsPurchaseBatches_quantity: 0 });
    await refused({ assetsPurchaseBatches_quantity: "two" });
    await refused({ assetsPurchaseBatches_date: "2024-02-30" });
    await refused({ assetsPurchaseBatches_date: "" });
    await refused({ assetsPurchaseBatches_unitCost: "a lot" });
    await refused({ assetsPurchaseBatches_unitCost: "" });
    expect(batchesOf(asset)).toEqual([]);

    const serialized = (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: a.assetTypeId }) })).json.response.assets_id as number;
    expect((await saveBatch(asA, a, { assets_id: serialized, assetsPurchaseBatches_quantity: 1, assetsPurchaseBatches_date: "2024-01-01", assetsPurchaseBatches_unitCost: "1.00" })).json).toMatchObject({ result: false });
    expect(batchesOf(serialized)).toEqual([]);
    // A serialized asset's Purchase tab is as it was: one cost and date, no list of purchases
    const { type } = tagOf(serialized);
    const page = (await asA.page(`/asset.php?id=${type}&asset=${serialized}`)).body;
    expect(page).toContain('id="editAssetPurchaseCost"');
    expect(page).not.toContain('id="assetPurchaseBatches"');
  });
});

/** The CSV of a report, as rows of cells (no quoted commas in what these tests read) */
async function csvRows(session: Session, query: string) {
  const response = await session.page(`/reports/report.php?${query}&format=csv`);
  expect(response.status, query).toBe(200);
  return response.body.replace(/^\uFEFF/, "").split(/\r?\n/).map((line) => line.split(",").map((cell) => cell.replace(/^"|"$/g, "")));
}

/** One asset's row of the asset register's "Every asset" table, by column heading */
async function registerRow(session: Session, assetId: number, asAt: string) {
  const rows = await csvRows(session, `report=asset-register&asAt=${asAt}&detail=1`);
  const header = rows.find((r) => r.includes("Paid for with") && r.includes("Book value"));
  expect(header, "the Every asset table").toBeTruthy();
  const { tag } = tagOf(assetId);
  const row = rows.find((r) => r[0].startsWith(`${tag} `));
  expect(row, `a row for ${tag}`).toBeTruthy();
  return Object.fromEntries(header!.map((heading, i) => [heading, row![i]]));
}

test.describe("the reports", () => {
  /*
   * Two batches, depreciated over the asset's own 24 months, as at 31 Dec 2013:
   *   4 units at £100.00 = £400.00, bought 1 Jan 2013. Life 1 Jan 2013 - 31 Dec 2014 = 730 days; 365 gone.
   *     Depreciation £400.00 x 365/730 = £200.00; book value £200.00
   *   6 units at £50.00 = £300.00, bought 1 Jul 2013. Life 1 Jul 2013 - 30 Jun 2015 = 730 days; 184 gone (Jul-Dec).
   *     Depreciation £300.00 x 184/730 = £75.616... = £75.62; book value £224.38
   *   Purchase cost £700.00, book value £200.00 + £224.38 = £424.38, bought (first batch) 1 Jan 2013
   */
  test("work out book value batch by batch, each from its own date and cost", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 12);
    await expect(asA.api("/api/assets/editAsset.php", { instances_id: a.instanceId, formData: formData({ assets_id: asset, assets_depreciationMonths: "24" }) }))
      .resolves.toMatchObject({ json: { result: true } });
    await addBatch(asA, a, asset, 4, "2013-01-01", "100.00");
    await addBatch(asA, a, asset, 6, "2013-07-01", "50.00");

    const row = await registerRow(asA, asset, "2013-12-31");
    expect(row["Bought"]).toBe("2013-01-01");
    expect(row["Purchase cost"]).toBe("700.00");
    expect(row["Book value"]).toBe("424.38");
    // Before the second batch was bought only the first counts: £400.00 x 181/730 gone = £99.18, so £300.82 left
    expect((await registerRow(asA, asset, "2013-06-30"))["Book value"]).toBe("300.82");
  });

  test("keep using the single purchase cost of an unserialized asset with no batches, until it has some", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 12);
    await expect(asA.api("/api/assets/editAsset.php", {
      instances_id: a.instanceId, formData: formData({ assets_id: asset, assets_purchaseCost: "300.00", assets_purchaseDate: "2013-01-01", assets_depreciationMonths: "24" }),
    })).resolves.toMatchObject({ json: { result: true } });
    // As it always was: £300.00 x 365/730 gone
    let row = await registerRow(asA, asset, "2013-12-31");
    expect([row["Purchase cost"], row["Book value"]]).toEqual(["300.00", "150.00"]);

    await addBatch(asA, a, asset, 4, "2013-01-01", "100.00");
    row = await registerRow(asA, asset, "2013-12-31");
    expect([row["Purchase cost"], row["Book value"]]).toEqual(["400.00", "200.00"]);
  });
});

test.describe("units out of order", () => {
  test("a job's count is checked, and only an unserialized asset on the job can have one", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 10);
    const job = await newJob(asA, a, asset);
    for (const units of [0, 11, -1]) expect((await setUnits(asA, a, job, asset, units)).json).toMatchObject({ result: false });
    const other = await newUnserializedAsset(asA, a, 10);
    expect((await setUnits(asA, a, job, other, 3)).json, "an asset that isn't on the job").toMatchObject({ result: false });
    const serialized = (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: a.assetTypeId }) })).json.response.assets_id as number;
    const serializedJob = await newJob(asA, a, serialized);
    expect((await setUnits(asA, a, serializedJob, serialized, 1)).json).toMatchObject({ result: false });

    expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
    expect(dbQuery("SELECT maintenanceJobsAssets_quantity q FROM maintenanceJobsAssets WHERE maintenanceJobs_id = ? AND assets_id = ?", [job, asset])).toEqual([{ q: 3 }]);
    // Empty means all of them again
    expect((await setUnits(asA, a, job, asset, "")).json).toMatchObject({ result: true });
    expect(dbQuery("SELECT maintenanceJobsAssets_quantity q FROM maintenanceJobsAssets WHERE maintenanceJobs_id = ? AND assets_id = ?", [job, asset])).toEqual([{ q: null }]);
  });

  test("are shown on the job page and the asset page", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 20);
    const job = await newJob(asA, a, asset);
    expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });

    const jobPage = (await asA.page(`/maintenance/job.php?id=${job}`)).body;
    expect(jobPage).toContain("3 of 20 units out of order");
    const { type } = tagOf(asset);
    const assetPage = (await asA.page(`/asset.php?id=${type}&asset=${asset}`)).body;
    expect(assetPage).toContain("3 of 20 out of order - job");
    expect(assetPage).toContain(`/maintenance/job.php?id=${job}">Some lamps blown</a>`);
    expect(assetPage).toContain("3 of 20 units out of order");
  });

  test("taking an asset off a job forgets its count, so adding it back takes the whole asset again", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 10);
    const job = await newJob(asA, a, asset);
    expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
    expect((await asA.api("/api/maintenance/job/removeAsset.php", { instances_id: a.instanceId, maintenanceJobs_id: job, assets_id: asset })).json).toMatchObject({ result: true });
    expect((await asA.api("/api/maintenance/job/addAsset.php", { instances_id: a.instanceId, maintenanceJobs_id: job, maintenanceJobs_assets: [asset] })).json).toMatchObject({ result: true });
    const project = await newProject(asA, a, a.users.full.id, dates());
    expect((await assignUnits(asA, a, project, asset, 1)).json).toMatchObject({ result: false });
  });

  test("count against reducing the quantity held while the job blocks them", async ({ asA, tenants: { a } }) => {
    const asset = await newUnserializedAsset(asA, a, 10);
    expect((await assignUnits(asA, a, await newProject(asA, a, a.users.full.id, dates()), asset, 5)).json).toMatchObject({ result: true });
    const job = await newJob(asA, a, asset);
    expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
    const reduce = (quantity: number) => asA.api("/api/assets/editAsset.php", { instances_id: a.instanceId, formData: formData({ assets_id: asset, assets_quantity: quantity }) });

    // 5 booked and 3 out of order have to stay
    expect((await reduce(7)).json).toMatchObject({ result: false });
    expect((await reduce(8)).json).toMatchObject({ result: true });
    // Without the block the broken units are just stock, so only the booked ones have to stay
    await expect(asA.api("/api/maintenance/job/changeBlock.php", { instances_id: a.instanceId, maintenanceJobs_id: job, maintenanceJobs_blockAssets: 0 })).resolves.toMatchObject({ json: { result: true } });
    expect((await reduce(5)).json).toMatchObject({ result: true });
  });

  test.describe("when sending units out", () => {
    let out: number;
    test.beforeEach(async ({ tenants: { a } }) => {
      dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_order, assetsAssignmentsStatus_deleted, assetsAssignmentsStatus_effect) VALUES (?, 'Units test out', 920, 0, 'LEAVES_WAREHOUSE')", [a.instanceId]);
      out = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id;
    });
    test.afterEach(() => { dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id = ?", [out]); });

    const send = (session: Session, t: Tenant, project: number, asset: number) => {
      const assignment = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, asset])[0].id;
      return session.api("/api/projects/assets/setStatus.php", { instances_id: t.instanceId, assetsAssignments_id: assignment, assetsAssignments_status: out, projects_id: project });
    };

    test("isn't stopped by a job holding back some units, while enough good ones are left", async ({ asA, tenants: { a } }) => {
      const asset = await newUnserializedAsset(asA, a, 10);
      const project = await newProject(asA, a, a.users.full.id, dates());
      expect((await assignUnits(asA, a, project, asset, 7)).json).toMatchObject({ result: true });
      // A job that can't be signed off for sending out, holding back 3 of the 10
      const job = await newJob(asA, a, asset, false, { mode: "BLOCK", overridable: 0 });
      expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
      expect((await send(asA, a, project, asset)).json).toMatchObject({ result: true });
    });

    test("is stopped by it when more units are going than the good ones", async ({ asA, tenants: { a } }) => {
      const asset = await newUnserializedAsset(asA, a, 10);
      const project = await newProject(asA, a, a.users.full.id, dates());
      expect((await assignUnits(asA, a, project, asset, 8)).json).toMatchObject({ result: true });
      const job = await newJob(asA, a, asset, false, { mode: "BLOCK", overridable: 0 });
      expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
      expect((await send(asA, a, project, asset)).json).toMatchObject({ result: false, error: { code: "HOLD-BLOCKED" } });
      // A job on the whole asset stops any of it going, as it always has
      expect((await setUnits(asA, a, job, asset, "")).json).toMatchObject({ result: true });
      expect((await send(asA, a, project, asset)).json).toMatchObject({ result: false, error: { code: "HOLD-BLOCKED" } });
      // With only 1 held back, the 9 good units cover the 8 going
      expect((await setUnits(asA, a, job, asset, 1)).json).toMatchObject({ result: true });
      expect((await send(asA, a, project, asset)).json).toMatchObject({ result: true });
    });
  });
});

test.describe("another business", () => {
  /** An unserialized asset of B's with a batch, on a blocking job of B's that takes 2 of its 10 units */
  function bRecords(b: Tenant) {
    dbQuery(`INSERT INTO assets (assets_tag, assetTypes_id, instances_id, assets_inserted, assets_unserialized, assets_quantity, assets_deleted)
      VALUES (?, ?, ?, NOW(), 1, 10, 0)`, [`E2E-B-UNITS-${Date.now()}`, b.assetTypeId, b.instanceId]);
    const asset = dbQuery<{ id: number }>("SELECT MAX(assets_id) id FROM assets WHERE instances_id = ?", [b.instanceId])[0].id;
    dbQuery(`INSERT INTO assetsPurchaseBatches (assets_id, assetsPurchaseBatches_quantity, assetsPurchaseBatches_date, assetsPurchaseBatches_unitCost, assetsPurchaseBatches_note, assetsPurchaseBatches_added)
      VALUES (?, 4, '2024-01-01', 999, ?, NOW())`, [asset, `${b.marker} batch note`]);
    const batch = dbQuery<{ id: number }>("SELECT MAX(assetsPurchaseBatches_id) id FROM assetsPurchaseBatches WHERE assets_id = ?", [asset])[0].id;
    dbQuery(`INSERT INTO maintenanceJobs (maintenanceJobs_assets, maintenanceJobs_timestamp_added, maintenanceJobs_user_creator, maintenanceJobs_title, maintenanceJobs_priority, instances_id, maintenanceJobs_deleted, maintenanceJobs_flagAssets, maintenanceJobs_blockAssets)
      VALUES (?, NOW(), ?, 'B units job', 5, ?, 0, 0, 1)`, [String(asset), b.users.full.id, b.instanceId]);
    const job = dbQuery<{ id: number }>("SELECT MAX(maintenanceJobs_id) id FROM maintenanceJobs WHERE instances_id = ?", [b.instanceId])[0].id;
    dbQuery("INSERT INTO maintenanceJobsAssets (maintenanceJobs_id, assets_id, maintenanceJobsAssets_quantity) VALUES (?, ?, 2)", [job, asset]);
    return { asset, batch, job };
  }
  const state = (r: { asset: number; batch: number; job: number }) => ({
    batches: batchesOf(r.asset),
    units: dbQuery("SELECT maintenanceJobsAssets_quantity q FROM maintenanceJobsAssets WHERE maintenanceJobs_id = ?", [r.job]),
  });

  test("can't read, add to, change or remove its batches", async ({ asA, tenants: { a, b } }) => {
    const r = bRecords(b);
    const before = state(r);
    const { type } = tagOf(r.asset);
    const page = await asA.page(`/asset.php?id=${type}&asset=${r.asset}`);
    expect(page.body).not.toContain(`${b.marker} batch note`);
    for (const response of [
      await saveBatch(asA, a, { assets_id: r.asset, assetsPurchaseBatches_quantity: 1, assetsPurchaseBatches_date: "2024-01-01", assetsPurchaseBatches_unitCost: "1.00" }),
      await saveBatch(asA, a, { assetsPurchaseBatches_id: r.batch, assetsPurchaseBatches_quantity: 1 }),
      await asA.api("/api/assets/purchaseBatches/delete.php", { instances_id: a.instanceId, assetsPurchaseBatches_id: r.batch }),
    ]) expect(response.json?.result).not.toBe(true);
    expect(state(r)).toEqual(before);
  });

  test("can't change how many units its jobs take, or put its own job's count on B's asset", async ({ asA, tenants: { a, b } }) => {
    const r = bRecords(b);
    const before = state(r);
    expect((await setUnits(asA, a, r.job, r.asset, 5)).json?.result).not.toBe(true);
    expect((await setUnits(asA, a, r.job, r.asset, "")).json?.result).not.toBe(true);
    const own = await newJob(asA, a, await newUnserializedAsset(asA, a, 10));
    expect((await setUnits(asA, a, own, r.asset, 1)).json?.result).not.toBe(true);
    expect(state(r)).toEqual(before);
    expect(dbQuery("SELECT COUNT(*) n FROM maintenanceJobsAssets WHERE maintenanceJobs_id = ?", [own])).toEqual([{ n: 0 }]);
  });
});

test("a user who can't edit assets or maintenance holds can't add batches or set a job's count", async ({ asA, asLimitedA, tenants: { a } }) => {
  const asset = await newUnserializedAsset(asA, a, 10);
  const job = await newJob(asA, a, asset);
  expect((await saveBatch(asLimitedA, a, { assets_id: asset, assetsPurchaseBatches_quantity: 1, assetsPurchaseBatches_date: "2024-01-01", assetsPurchaseBatches_unitCost: "1.00" })).json?.result).not.toBe(true);
  expect((await setUnits(asLimitedA, a, job, asset, 3)).json?.result).not.toBe(true);
  expect(batchesOf(asset)).toEqual([]);
  expect(dbQuery("SELECT COUNT(*) n FROM maintenanceJobsAssets WHERE maintenanceJobs_id = ?", [job])).toEqual([{ n: 0 }]);
  // The control: the full-access user can
  expect((await setUnits(asA, a, job, asset, 3)).json).toMatchObject({ result: true });
});
