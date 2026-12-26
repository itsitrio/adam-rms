import { spawnSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/** What the File storage page says each location holds and whether it works, and `bin/file-storage.php health`. */

const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE", "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT"];
const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
let admin: Session;
let folder: string;
test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-health-"));
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-HEALTH%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
  dbQuery("UPDATE storageLocations SET storageLocations_backup = 0, storageLocations_working = NULL, storageLocations_workedTime = NULL, storageLocations_failedTime = NULL, storageLocations_failure = NULL");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  seedTenants();
});

const health = (id: number) => dbQuery<{ working: number | null; worked: string | null; failed: string | null; failure: string | null }>("SELECT storageLocations_working working, storageLocations_workedTime worked, storageLocations_failedTime failed, storageLocations_failure failure FROM storageLocations WHERE storageLocations_id = ?", [id])[0];
async function save(params: Params) {
  const response = await admin.api("/api/server/storageLocationSave.php", params);
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.storageLocations_id as number;
}
async function card(id: number | string) {
  const body = (await admin.page("/server/fileStorage.php")).body.replace(/\s+/g, " ");
  return body.split('storageDriver" data-driver="').find((part) => part.startsWith(`${id}"`))!.slice(0, 6000).replace(/<[^>]+>/g, " ").replace(/&#0?39;/g, "'").replace(/\s+/g, " ");
}
function cli(...args: string[]) {
  const result = spawnSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  return { status: result.status, output: result.stdout + result.stderr };
}

test("each location says what it holds and how its last test went, and the health command fails if any doesn't work", async ({ asA, tenants: { a, b } }) => {
  dbQuery("UPDATE s3files SET s3files_meta_physicallyStored = 0 WHERE s3files_meta_physicallyStored = 1"); // What other tests left
  setConfig({ FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, FILES_TRANSFER_MODE: "Server" });
  // By kind and by business, the largest first, with the rest folded away
  for (const [kind, business, size] of [[3, a.instanceId, 5000], [3, b.instanceId, 1000], [4, a.instanceId, 300], [20, a.instanceId, 200], [21, a.instanceId, 100]]) {
    dbQuery("INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size, s3files_meta_type, s3files_storage, storageLocations_id) VALUES (?, 'uploads/E2E-HEALTH', 'x', UUID(), 'txt', 'x.txt', ?, ?, 'Local', 2)", [business, size, kind]);
  }
  const local = await card("Local");
  expect(local).toContain(" 5 files, 6");
  expect(local).toMatch(/By kind: Asset type files 2 \(.*?\), Asset files 1 \(.*?\), Invoices 1 \(.*?\) 1 more Quotes: 1 file/);
  expect(local).toMatch(/By business: \S.*? 4 \(.*?\), \S.*? 1 \(/);
  expect(local).toContain("Its connection hasn't been tested");

  // The bucket was never set up, and nothing uses it
  expect(cli("health")).toEqual({ status: 0, output: "Not used:  S3\nWorking:   Local\n" });
  expect(health(2)).toMatchObject({ working: 1, worked: expect.any(String), failed: null });
  expect(await card("Local")).toContain("Working when tested");
  const bucket = { type: "S3", preset: "other", name: "E2E sick", bucket: "e2e-health", key: "e2e", secret: "e2e", serverEndpoint: "http://127.0.0.1:9", delivery: "server", upload: "server" };
  const id = await save(bucket);
  expect(cli("health")).toEqual({ status: 1, output: "Not used:  S3\nWorking:   Local\nFAILED:    E2E sick: Failed at storing a file: The bucket couldn't be reached\n" });
  expect(await card(id)).toMatch(/Not working when tried .*?\. Failed at storing a file: The bucket couldn't be reached\. It has never worked with these settings/);
  // A new name changes nothing, and new settings start afresh
  await save({ ...bucket, storageLocations_id: id, name: "E2E poorly" });
  expect(health(id).working).toBe(0);
  await save({ ...bucket, storageLocations_id: id, serverEndpoint: FAKE_S3_URL });
  expect(health(id)).toEqual({ working: null, worked: null, failed: null, failure: null });
  // The button records it too
  expect((await admin.api("/api/server/storageLocationTest.php", { storageLocations_id: id })).json.response.working).toBe(true);
  expect(health(id)).toMatchObject({ working: 1, failure: null });
  expect(cli("health").status).toBe(0);

  // Uploads don't wait for a backup location that isn't answering, and it works again once a copy is made
  expect(succeeded(await admin.api("/api/server/storageLocationBackup.php", { storageLocations_id: id }))).toBe(true);
  dbQuery("UPDATE storageLocations SET storageLocations_settings = REPLACE(storageLocations_settings, ?, 'http://127.0.0.1:9') WHERE storageLocations_id = ?", [FAKE_S3_URL, id]);
  const upload = async () => {
    const response = await asA.upload("/api/s3files/appUploader.php", { typeid: "3", subtype: String(a.assetTypeId), filename: "Rider.txt", typename: "E2E-HEALTH", file: { name: "Rider.txt", mimeType: "text/plain", buffer: Buffer.from("rider") } });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    return dbQuery<{ error: string | null }>("SELECT s3files_backupError error FROM s3files WHERE s3files_id = ?", [response.json.response.id])[0].error;
  };
  expect(await upload()).toBe("Couldn't be stored in E2E sick: The bucket couldn't be reached");
  expect(health(id)).toMatchObject({ working: 0, failure: "The bucket couldn't be reached" });
  dbQuery("UPDATE storageLocations SET storageLocations_settings = REPLACE(storageLocations_settings, 'http://127.0.0.1:9', ?) WHERE storageLocations_id = ?", [FAKE_S3_URL, id]);
  expect(await upload()).toBe("Waiting for the next backup, as E2E sick wasn't working a few minutes before");
  dbQuery("UPDATE storageLocations SET storageLocations_failedTime = NOW() - INTERVAL 11 MINUTE WHERE storageLocations_id = ?", [id]);
  expect(await upload()).toBeNull();
  expect(health(id).working).toBe(1);
});
