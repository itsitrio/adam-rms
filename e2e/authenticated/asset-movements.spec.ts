import { execFileSync } from "child_process";
import path from "path";
import { APP_ENV, BASE_URL, PHP_BINARY } from "../env";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * Where gear is. Each asset has a log of movements (assetsMovements): to a project, a location, the warehouse with no
 * particular spot, inside another asset, or somewhere typed in by hand. A status's effect moves the gear when an
 * assignment is given it - out on the project, back to its home location, or to a set location - and a barcode scan
 * that says where it was scanned moves it there.
 */

let n = 0;
const dates = () => { n += 1; const d = String(n).padStart(2, "0"); return { start: `2037-09-${d} 09:00:00`, end: `2037-09-${d} 18:00:00` }; };

type Movement = { to: string; project: number | null; location: number | null; inside: number | null; custom: string | null; source: string; status: number | null };
const movements = (asset: number) => dbQuery<Movement>(
  `SELECT assetsMovements_to \`to\`, projects_id project, locations_id location, location_assets_id inside, assetsMovements_customLocation custom,
          assetsMovements_source source, assetsAssignmentsStatus_id status
   FROM assetsMovements WHERE assets_id = ? ORDER BY assetsMovements_id`, [asset]);
/** Just where each movement went, for comparing */
const places = (asset: number) => movements(asset).map((m) => m.to === "PROJECT" ? `PROJECT ${m.project}` : m.to === "LOCATION" ? `LOCATION ${m.location}` : m.to === "ASSET" ? `ASSET ${m.inside}` : m.to === "CUSTOM" ? `CUSTOM ${m.custom}` : m.to);

function statusFor(t: Tenant, name: string, order: number, effect: string | null = null, location: number | null = null) {
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_order, assetsAssignmentsStatus_deleted, assetsAssignmentsStatus_effect, assetsAssignmentsStatus_locations_id) VALUES (?, ?, ?, 0, ?, ?)", [t.instanceId, name, order, effect, location]);
  return dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [t.instanceId])[0].id;
}
function locationFor(t: Tenant, name: string) {
  dbQuery("INSERT INTO locations (locations_name, instances_id, locations_deleted, locations_archived) VALUES (?, ?, 0, 0)", [name, t.instanceId]);
  return dbQuery<{ id: number }>("SELECT MAX(locations_id) id FROM locations WHERE instances_id = ?", [t.instanceId])[0].id;
}
function barcodeFor(asset: number) {
  const value = `E2EMOVE${asset}`;
  dbQuery("INSERT INTO assetsBarcodes (assets_id, assetsBarcodes_value, assetsBarcodes_type, assetsBarcodes_added, assetsBarcodes_deleted) VALUES (?, ?, 'CODE_128', NOW(), 0)", [asset, value]);
  return value;
}
const assignmentOf = (project: number, asset: number) =>
  dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, asset])[0].id;

test.describe("asset movements", () => {
  // In the business's order: stored, out, on site, back, faulty
  let stored: number, out: number, onSite: number, back: number, faulty: number, home: number, quarantine: number;
  test.beforeEach(async ({ tenants: { a } }) => {
    home = locationFor(a, "Movement test shelf");
    quarantine = locationFor(a, "Movement test quarantine");
    stored = statusFor(a, "Movement test stored", 1905);
    out = statusFor(a, "Movement test out", 1910, "LEAVES_WAREHOUSE");
    onSite = statusFor(a, "Movement test on site", 1915);
    back = statusFor(a, "Movement test back", 1920, "RETURNS_TO_WAREHOUSE");
    faulty = statusFor(a, "Movement test faulty", 1930, "MOVES_TO_LOCATION", quarantine);
  });
  test.afterEach(async () => {
    dbQuery(`UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id IN (${stored}, ${out}, ${onSite}, ${back}, ${faulty})`);
  });

  /** A project with a new asset assigned to it, the asset living on `homeLocation` */
  async function booked(asA: Session, a: Tenant, homeLocation: number | null = null) {
    const asset = await newAsset(asA, a);
    dbQuery("UPDATE assets SET assets_storageLocation = ? WHERE assets_id = ?", [homeLocation, asset]);
    const project = await newProject(asA, a, a.users.full.id, dates());
    expect((await assign(asA, a, project, asset)).json).toMatchObject({ result: true });
    return { asset, project };
  }
  const setStatus = (asA: Session, a: Tenant, project: number, asset: number, status: number, extra: Record<string, string | number> = {}) =>
    asA.api("/api/projects/assets/setStatus.php", { instances_id: a.instanceId, assetsAssignments_id: assignmentOf(project, asset), assetsAssignments_status: status, projects_id: project, ...extra });

  test("a status with no effect doesn't move the gear", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    expect((await setStatus(asA, a, project, asset, stored)).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([]);
  });

  test("leaving the warehouse has it out on the project, and coming back puts it on its home shelf", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    expect((await setStatus(asA, a, project, asset, out)).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([expect.objectContaining({ to: "PROJECT", project, source: "STATUS", status: out })]);
    // Moving on to a status with no effect, or giving it the same status again, doesn't move it
    expect((await setStatus(asA, a, project, asset, onSite)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, project, asset, out)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`]);
    expect((await setStatus(asA, a, project, asset, back)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`, `LOCATION ${home}`]);
    expect(movements(asset)[1]).toMatchObject({ source: "STATUS", status: back });
  });

  test("coming back without a home location puts it in the warehouse", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a);
    expect((await setStatus(asA, a, project, asset, out)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, project, asset, back)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`, "WAREHOUSE"]);
  });

  test("a status that moves gear to a location puts it there", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    expect((await setStatus(asA, a, project, asset, out)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, project, asset, faulty)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`, `LOCATION ${quarantine}`]);
    // Once the location is deleted there's nowhere to move it to, and it stays where it was
    const other = await booked(asA, a, home);
    dbQuery("UPDATE locations SET locations_deleted = 1 WHERE locations_id = ?", [quarantine]);
    expect((await setStatus(asA, a, other.project, other.asset, out)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, other.project, other.asset, faulty)).json).toMatchObject({ result: true });
    expect(places(other.asset)).toEqual([`PROJECT ${other.project}`]);
  });

  test("skipping past sending it out records that it went out only if it did", async ({ asA, tenants: { a } }) => {
    const went = await booked(asA, a, home);
    expect((await setStatus(asA, a, went.project, went.asset, onSite)).json).toMatchObject({ result: false, error: { code: "DISPATCH-SKIPPED" } });
    expect(movements(went.asset)).toEqual([]);
    expect((await setStatus(asA, a, went.project, went.asset, onSite, { wentOut: 1 })).json).toMatchObject({ result: true });
    expect(places(went.asset)).toEqual([`PROJECT ${went.project}`]);

    const stayed = await booked(asA, a, home);
    expect((await setStatus(asA, a, stayed.project, stayed.asset, onSite, { wentOut: 0 })).json).toMatchObject({ result: true });
    expect(movements(stayed.asset)).toEqual([]);

    // Straight to back: it went out and came back again
    const roundTrip = await booked(asA, a, home);
    expect((await setStatus(asA, a, roundTrip.project, roundTrip.asset, back, { wentOut: 1 })).json).toMatchObject({ result: true });
    expect(places(roundTrip.asset)).toEqual([`PROJECT ${roundTrip.project}`, `LOCATION ${home}`]);
  });

  test("tidying up an old project's statuses doesn't move gear that's out on another", async ({ asA, tenants: { a } }) => {
    const { asset, project: first } = await booked(asA, a, home);
    const second = await newProject(asA, a, a.users.full.id, dates());
    expect((await assign(asA, a, second, asset)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, first, asset, out)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, second, asset, out)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, first, asset, back)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, first, asset, faulty)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${first}`, `PROJECT ${second}`]);
  });

  test("a whole project's assets move together", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    const another = await newAsset(asA, a);
    expect((await assign(asA, a, project, another)).json).toMatchObject({ result: true });
    expect((await asA.api("/api/projects/assets/setStatus.php", { instances_id: a.instanceId, projects_id: project, assetsAssignments_status: out })).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`]);
    expect(places(another)).toEqual([`PROJECT ${project}`]);
  });

  test("setting a status by tag moves the gear the same way", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    const [{ tag }] = dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset]);
    const byTag = (status: number) => asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tag, assetsAssignments_status: status });
    expect((await byTag(out)).json).toMatchObject({ result: true });
    expect((await byTag(back)).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`PROJECT ${project}`, `LOCATION ${home}`]);
  });

  test("scanning to set a status records where it was scanned, then where the status takes it", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    const barcode = barcodeFor(asset);
    const scan = (status: number, location: Record<string, string | number>) => asA.api("/api/projects/assets/setStatusBarcode.php", { instances_id: a.instanceId, projects_id: project, text: barcode, type: "CODE_128", assetsAssignments_status: status, ...location });
    expect((await scan(stored, { locationType: "barcode", location: a.locationBarcodeId })).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([expect.objectContaining({ to: "LOCATION", location: a.locationId, source: "SCAN" })]);
    expect((await scan(out, { locationType: "Custom", location: "Loading bay" })).json).toMatchObject({ result: true });
    expect(places(asset)).toEqual([`LOCATION ${a.locationId}`, "CUSTOM Loading bay", `PROJECT ${project}`]);
  });

  test("a scan or a location set by hand moves the asset there, and a scan that doesn't say where leaves it", async ({ asA, tenants: { a } }) => {
    const asset = await newAsset(asA, a);
    const barcode = barcodeFor(asset);
    const search = (fields: Record<string, string | number>) => asA.api("/api/assets/barcodes/search.php", { instances_id: a.instanceId, text: barcode, type: "CODE_128", ...fields });
    expect((await search({ scanned: "true" })).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([]);
    expect((await search({ scanned: "true", locationType: "barcode", location: a.locationBarcodeId })).json).toMatchObject({ result: true });
    expect((await search({ scanned: "false", locationType: "asset", location: a.spareAssetId })).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([
      expect.objectContaining({ to: "LOCATION", location: a.locationId, source: "SCAN" }),
      expect.objectContaining({ to: "ASSET", inside: a.spareAssetId, source: "MANUAL" }),
    ]);
  });

  test("a status's location can be set only with its effect, and only to one of the business's locations", async ({ asA, tenants: { a, b } }) => {
    const row = () => dbQuery<{ e: string | null; l: number | null }>("SELECT assetsAssignmentsStatus_effect e, assetsAssignmentsStatus_locations_id l FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_id = ?", [stored])[0];
    const edit = (fields: Record<string, string | number>) => asA.api("/api/instances/assetAssignmentStatus/edit.php", { instances_id: a.instanceId, statusId: stored, statusName: "Movement test stored", ...fields });
    expect((await edit({ statusEffect: "MOVES_TO_LOCATION" })).json).toMatchObject({ result: false });
    expect((await edit({ statusEffect: "MOVES_TO_LOCATION", statusLocation: b.locationId })).json).toMatchObject({ result: false });
    expect(row()).toEqual({ e: null, l: null });
    expect((await edit({ statusEffect: "MOVES_TO_LOCATION", statusLocation: home })).json).toMatchObject({ result: true });
    expect(row()).toEqual({ e: "MOVES_TO_LOCATION", l: home });
    expect((await edit({ statusEffect: "RETURNS_TO_WAREHOUSE", statusLocation: home })).json).toMatchObject({ result: true });
    expect(row()).toEqual({ e: "RETURNS_TO_WAREHOUSE", l: null });

    const created = (fields: Record<string, string | number>) => asA.api("/api/instances/assetAssignmentStatus/new.php", { instances_id: a.instanceId, statusName: "Movement test new", statusOrder: 1999, ...fields });
    expect((await created({ statusEffect: "MOVES_TO_LOCATION", statusLocation: b.locationId })).json).toMatchObject({ result: false });
    expect((await created({ statusEffect: "MOVES_TO_LOCATION", statusLocation: quarantine })).json).toMatchObject({ result: true });
    const made = dbQuery<{ id: number; l: number }>("SELECT assetsAssignmentsStatus_id id, assetsAssignmentsStatus_locations_id l FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_name = 'Movement test new' AND assetsAssignmentsStatus_deleted = 0", [a.instanceId]);
    expect(made).toEqual([{ id: expect.any(Number), l: quarantine }]);
    dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id = ?", [made[0].id]);

    const page = (await asA.page("/instances/configuration/asset-status.php")).body;
    expect(page).toContain("assetStatusLocation");
    expect(page).toContain("Movement test quarantine");
    expect(page).not.toContain(b.marker);
  });

  test("a scan can't put an asset in another business's location", async ({ asA, tenants: { a, b } }) => {
    const { asset, project } = await booked(asA, a, home);
    const barcode = barcodeFor(asset);
    expect((await asA.api("/api/projects/assets/setStatusBarcode.php", { instances_id: a.instanceId, projects_id: project, text: barcode, type: "CODE_128", assetsAssignments_status: stored, locationType: "barcode", location: b.locationBarcodeId })).json).toMatchObject({ result: true });
    expect(movements(asset)).toEqual([]);
    expect(dbQuery("SELECT COUNT(*) c FROM assetsBarcodesScans s JOIN assetsBarcodes USING (assetsBarcodes_id) WHERE assets_id = ? AND s.locationsBarcodes_id = ?", [asset, b.locationBarcodeId])).toEqual([{ c: 0 }]);
  });

  test("an asset's latest movement is where it is now, and its page shows it and how it got there", async ({ asA, tenants: { a } }) => {
    const { asset, project } = await booked(asA, a, home);
    const pointer = () => dbQuery<{ m: number | null }>("SELECT assetsMovements_id m FROM assets WHERE assets_id = ?", [asset])[0].m;
    const page = async () => (await asA.page(`/asset.php?id=${a.assetTypeId}&asset=${asset}`)).body;
    expect(pointer()).toBeNull();
    expect(await page()).toContain("Not recorded");
    const [{ name }] = dbQuery<{ name: string }>("SELECT projects_name name FROM projects WHERE projects_id = ?", [project]);
    expect((await setStatus(asA, a, project, asset, out)).json).toMatchObject({ result: true });
    expect(pointer()).toBe(dbQuery<{ id: number }>("SELECT MAX(assetsMovements_id) id FROM assetsMovements WHERE assets_id = ?", [asset])[0].id);
    let body = await page();
    expect(body).toMatch(/id="assetCurrentPlace">(?:(?!<\/li>)[\s\S])*Out on <a[^>]*>/);
    expect(body).toContain(name);
    expect(body).toContain("Status set to Movement test out");
    expect((await setStatus(asA, a, project, asset, back)).json).toMatchObject({ result: true });
    body = await page();
    expect(body).toMatch(/id="assetCurrentPlace">(?:(?!<\/li>)[\s\S])*Movement test shelf/);
    expect(body).toContain("Status set to Movement test back");
  });

  test("the asset list can be filtered by where each asset is now", async ({ asA, tenants: { a } }) => {
    const prefix = `Where test ${Date.now()}`;
    /** A new asset of its own type, so the list shows it by name, living on `home` */
    const ofItsOwn = async (label: string) => {
      const type = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({ manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: `${prefix} ${label}` }) });
      const asset = (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: type.json.response.assetTypes_id }) })).json.response.assets_id as number;
      dbQuery("UPDATE assets SET assets_storageLocation = ? WHERE assets_id = ?", [home, asset]);
      return asset;
    };
    const outAsset = await ofItsOwn("out");
    const project = await newProject(asA, a, a.users.full.id, dates());
    expect((await assign(asA, a, project, outAsset)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, project, outAsset, out)).json).toMatchObject({ result: true });
    const atHome = await ofItsOwn("at home");
    expect((await asA.api("/api/assets/barcodes/search.php", { instances_id: a.instanceId, text: barcodeFor(atHome), type: "CODE_128", scanned: "false", locationType: "Custom", location: "Somewhere" })).json).toMatchObject({ result: true });
    // Put it on its home shelf with a status that brings it back
    const homeProject = await newProject(asA, a, a.users.full.id, dates());
    expect((await assign(asA, a, homeProject, atHome)).json).toMatchObject({ result: true });
    expect((await setStatus(asA, a, homeProject, atHome, back, { wentOut: 0 })).json).toMatchObject({ result: true });
    const away = await ofItsOwn("away");
    expect((await asA.api("/api/assets/barcodes/search.php", { instances_id: a.instanceId, text: barcodeFor(away), type: "CODE_128", scanned: "true", locationType: "barcode", location: a.locationBarcodeId })).json).toMatchObject({ result: true });
    await ofItsOwn("unknown");

    const listed = async (where: string) => {
      const body = (await asA.page(`/assets.php?view=table&where=${where}&keyword[]=${encodeURIComponent(prefix)}`)).body;
      return ["out", "at home", "away", "unknown"].filter((label) => body.includes(`${prefix} ${label}<`));
    };
    expect(await listed("")).toEqual(["out", "at home", "away", "unknown"]);
    expect(await listed("in")).toEqual(["at home", "away"]);
    expect(await listed("out")).toEqual(["out"]);
    expect(await listed("away")).toEqual(["away"]);
    expect(await listed("unknown")).toEqual(["unknown"]);
    expect(await listed("nonsense")).toEqual(["out", "at home", "away", "unknown"]); // Not a filter: ignored
    // A single asset's row says where it is
    const body = (await asA.page(`/assets.php?view=table&keyword[]=${encodeURIComponent(`${prefix} away`)}`)).body;
    expect(body).toMatch(/class="small assetNow">(?:(?!<\/div>)[\s\S])*E2E_TENANT_A_SECRET location/);
  });

  test("the backfill works out where gear is from earlier scans and statuses, without repeating what's logged", async ({ asA, tenants: { a, b } }) => {
    const barcodeId = (value: string) => dbQuery<{ id: number }>("SELECT assetsBarcodes_id id FROM assetsBarcodes WHERE assetsBarcodes_value = ?", [value])[0].id;
    const oldScan = (barcode: string, at: string, fields: { location?: number; custom?: string; scanned?: number }) =>
      dbQuery("INSERT INTO assetsBarcodesScans (assetsBarcodes_id, assetsBarcodesScans_timestamp, users_userid, locationsBarcodes_id, assetsBarcodes_customLocation, assetsBarcodesScans_barcodeWasScanned) VALUES (?, ?, ?, ?, ?, ?)",
        [barcodeId(barcode), at, a.users.full.id, fields.location ?? null, fields.custom ?? null, fields.scanned ?? 1]);
    const outWithoutLog = (project: number, asset: number) => {
      dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ? AND assets_id = ?", [out, project, asset]);
    };

    // Scanned twice before the log existed, and once at another business's location, which is ignored
    const scanned = await newAsset(asA, a);
    const scannedBarcode = barcodeFor(scanned);
    oldScan(scannedBarcode, "2025-01-01 10:00:00", { location: a.locationBarcodeId });
    oldScan(scannedBarcode, "2025-02-01 10:00:00", { custom: "Old shelf", scanned: 0 });
    oldScan(scannedBarcode, "2025-03-01 10:00:00", { location: b.locationBarcodeId });
    // Out on a project, by a status set before the log existed
    const sent = await booked(asA, a, home);
    outWithoutLog(sent.project, sent.asset);
    // Out on a project that started in the past, but scanned on a shelf since
    const since = await newAsset(asA, a);
    const pastProject = await newProject(asA, a, a.users.full.id, { start: "2025-06-01 09:00:00", end: "2025-06-02 18:00:00" });
    expect((await assign(asA, a, pastProject, since)).json).toMatchObject({ result: true });
    outWithoutLog(pastProject, since);
    oldScan(barcodeFor(since), "2025-07-01 10:00:00", { location: a.locationBarcodeId });
    // Scanned since the log existed: already in it
    const logged = await newAsset(asA, a);
    expect((await asA.api("/api/assets/barcodes/search.php", { instances_id: a.instanceId, text: barcodeFor(logged), type: "CODE_128", scanned: "true", locationType: "barcode", location: a.locationBarcodeId })).json).toMatchObject({ result: true });

    // Run the backfill again, as if it hadn't run before
    dbQuery("DELETE FROM assetsMovements WHERE assetsMovements_backfilled = 1");
    dbQuery("DELETE FROM phinxlog WHERE version = 20261217110100");
    execFileSync(PHP_BINARY, ["vendor/bin/phinx", "migrate", "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, stdio: ["ignore", "inherit", "inherit"] });

    const backfilled = (asset: number) => dbQuery<{ b: number }>("SELECT assetsMovements_backfilled b FROM assetsMovements WHERE assets_id = ? ORDER BY assetsMovements_timestamp, assetsMovements_id", [asset]).map((row) => row.b);
    const timeline = (asset: number) => dbQuery<{ place: string; source: string }>(
      "SELECT CONCAT(assetsMovements_to, ' ', COALESCE(projects_id, locations_id, location_assets_id, assetsMovements_customLocation, '')) place, assetsMovements_source source FROM assetsMovements WHERE assets_id = ? ORDER BY assetsMovements_timestamp, assetsMovements_id", [asset]);
    const pointsAtLatest = (asset: number) => expect(dbQuery("SELECT assetsMovements_id m FROM assets WHERE assets_id = ?", [asset])[0]).toEqual({
      m: dbQuery<{ id: number }>("SELECT assetsMovements_id id FROM assetsMovements WHERE assets_id = ? ORDER BY assetsMovements_timestamp DESC, assetsMovements_id DESC LIMIT 1", [asset])[0].id,
    });

    expect(timeline(scanned)).toEqual([{ place: `LOCATION ${a.locationId}`, source: "SCAN" }, { place: "CUSTOM Old shelf", source: "MANUAL" }]);
    // The scan at B's location isn't shown as where it was either, in the export or on the asset's page
    expect((await asA.api("/api/assets/export.php", { instances_id: a.instanceId, csv: 1 })).body).not.toContain(b.marker);
    expect((await asA.page(`/asset.php?id=${a.assetTypeId}&asset=${scanned}`)).body).not.toContain(b.marker);
    expect(backfilled(scanned)).toEqual([1, 1]);
    pointsAtLatest(scanned);
    expect(timeline(sent.asset)).toEqual([{ place: `PROJECT ${sent.project}`, source: "STATUS" }]);
    pointsAtLatest(sent.asset);
    expect(timeline(since)).toEqual([{ place: `LOCATION ${a.locationId}`, source: "SCAN" }]);
    expect(timeline(logged)).toEqual([{ place: `LOCATION ${a.locationId}`, source: "SCAN" }]);
    expect(backfilled(logged)).toEqual([0]);
    pointsAtLatest(logged);
  });
});

/**
 * Someone in more than one business can book one business's asset onto another's project. The asset's own business
 * decides its statuses, and its movements are its own business's records, so they're kept with it - and a project
 * belonging to a business the viewer isn't in isn't named to them.
 */
test.describe("asset movements across businesses", () => {
  let asShared: Session;
  let out: number, back: number, shelf: number;
  test.beforeAll(async ({ playwright, seeded }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    asShared = await newSession(request, seeded.sharedUser.email, seeded.password);
  });
  test.afterAll(async () => {
    await asShared.request.dispose();
  });
  test.beforeEach(async ({ tenants: { a } }) => {
    shelf = locationFor(a, "Lent movement test shelf");
    out = statusFor(a, "Lent movement test out", 1950, "LEAVES_WAREHOUSE");
    back = statusFor(a, "Lent movement test back", 1960, "RETURNS_TO_WAREHOUSE");
  });
  test.afterEach(async () => {
    dbQuery(`UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id IN (${out}, ${back})`);
  });

  test("business A's asset on business B's project moves by A's statuses, and A's own users aren't told B's project", async ({ asA, tenants: { a, b, sharedUser } }) => {
    const asset = await newAsset(asShared, a);
    dbQuery("UPDATE assets SET assets_storageLocation = ? WHERE assets_id = ?", [shelf, asset]);
    const lentTo = await newProject(asShared, b, sharedUser.id, { start: "2037-10-01 09:00:00", end: "2037-10-02 18:00:00" });
    dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`${b.marker} lent project`, lentTo]);
    expect((await assign(asShared, b, lentTo, asset)).json).toMatchObject({ result: true });
    const setStatus = (status: number) => asShared.api("/api/projects/assets/setStatus.php", { instances_id: b.instanceId, assetsAssignments_id: assignmentOf(lentTo, asset), assetsAssignments_status: status, projects_id: lentTo });

    expect((await setStatus(out)).json).toMatchObject({ result: true });
    expect(dbQuery("SELECT instances_id i, assetsMovements_to t, projects_id p FROM assetsMovements WHERE assets_id = ?", [asset])).toEqual([{ i: a.instanceId, t: "PROJECT", p: lentTo }]);

    // Someone only in A sees it's out, but not whose project it's on
    const nowAndMovements = (body: string) => (body.match(/id="assetCurrentPlace">[\s\S]*?<\/li>/)?.[0] ?? "") + (body.match(/id="assetMovements">[\s\S]*?<\/table>/)?.[0] ?? "");
    const forA = nowAndMovements((await asA.page(`/asset.php?id=${a.assetTypeId}&asset=${asset}`)).body);
    expect(forA).toContain("Out on another business's project");
    expect(forA).not.toContain(b.marker);
    // Someone in both sees the project
    const forShared = nowAndMovements((await asShared.page(`/asset.php?id=${a.assetTypeId}&asset=${asset}&instance=${a.instanceId}`)).body);
    expect(forShared).toContain(`${b.marker} lent project`);
    // A's asset list counts it as out
    const listed = (await asA.page(`/assets.php?view=table&where=out&tags[]=${encodeURIComponent(dbQuery<{ t: string }>("SELECT assets_tag t FROM assets WHERE assets_id = ?", [asset])[0].t)}`)).body;
    expect(listed).toContain("Out on another business's project");

    // Coming back puts it on its home shelf in A
    expect((await setStatus(back)).json).toMatchObject({ result: true });
    expect(dbQuery("SELECT instances_id i, assetsMovements_to t, locations_id l FROM assetsMovements WHERE assets_id = ? ORDER BY assetsMovements_id DESC LIMIT 1", [asset])).toEqual([{ i: a.instanceId, t: "LOCATION", l: shelf }]);
  });

  test("business B's statuses can't move business A's asset", async ({ tenants: { a, b, sharedUser } }) => {
    const bOut = statusFor(b, "B movement test out", 1950, "LEAVES_WAREHOUSE");
    const asset = await newAsset(asShared, a);
    const lentTo = await newProject(asShared, b, sharedUser.id, { start: "2037-10-05 09:00:00", end: "2037-10-06 18:00:00" });
    expect((await assign(asShared, b, lentTo, asset)).json).toMatchObject({ result: true });
    expect((await asShared.api("/api/projects/assets/setStatus.php", { instances_id: b.instanceId, assetsAssignments_id: assignmentOf(lentTo, asset), assetsAssignments_status: bOut, projects_id: lentTo })).json).toMatchObject({ result: false });
    expect(movements(asset)).toEqual([]);
    dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id = ?", [bOut]);
  });
});
