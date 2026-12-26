import { spawnSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/** The backup copy of every file (FileBackup), kept in a location chosen on the File storage page. */

const BUCKET = "e2e-backup-main";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE",
  "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];
const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
/** Leaves out what other tests and the seeding stored, which would be counted and copied too */
const only = () => dbQuery("UPDATE s3files SET s3files_meta_physicallyStored = 0 WHERE s3files_meta_physicallyStored = 1");
let admin: Session;
let folder: string;
let copies: string;
test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-backup-"));
  copies = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-backup-copies-"));
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
});
test.beforeEach(() => {
  setConfig({
    FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, FILES_TRANSFER_MODE: "Server",
    AWS_S3_BUCKET: BUCKET, AWS_S3_KEY: "e2e", AWS_S3_SECRET: "e2e", AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_BROWSER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled", AWS_S3_REGION: "us-east-1",
  });
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-BACKUP%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
  dbQuery("UPDATE storageLocations SET storageLocations_backup = 0");
  dbQuery("UPDATE instances SET instances_storageLocation = NULL");
});
test.afterAll(() => {
  for (const made of [folder, copies]) fs.rmSync(made, { recursive: true, force: true });
  seedTenants();
});

type Row = { s3files_id: number; storageLocations_id: number; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_backupLocation: number | null; s3files_backupTime: string | null; s3files_backupError: string | null; s3files_missingSince: string | null };
const fileRow = (id: number) => dbQuery<Row>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
const keyOf = (file: Row) => `${file.s3files_path}/${file.s3files_filename}.${file.s3files_extension}`;
async function upload(session: Session, subtype: number, contents: string) {
  const response = await session.upload("/api/s3files/appUploader.php", { typeid: "3", subtype: String(subtype), filename: "Rider.txt", typename: "E2E-BACKUP", file: { name: "Rider.txt", mimeType: "text/plain", buffer: Buffer.from(contents) } });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return fileRow(response.json.response.id);
}
async function saveLocation(params: Params) {
  const response = await admin.api("/api/server/storageLocationSave.php", params);
  return { id: response.json?.response?.storageLocations_id as number, refused: response.json?.error?.message as string | undefined };
}
const choose = async (id: number | string) => (await admin.api("/api/server/storageLocationBackup.php", { storageLocations_id: id })).json;
const run = async (task: string) => (await admin.api("/api/server/fileStorageTask.php", { task })).json.response;
function cli(...args: string[]) {
  const result = spawnSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  return { status: result.status, output: result.stdout + result.stderr };
}
const bucketFolder = { type: "S3", preset: "other", key: "e2e", secret: "e2e", serverEndpoint: FAKE_S3_URL, delivery: "server", upload: "server" };

test("only a private, writable, unused place of its own can hold the backup copies, and then nothing else", async ({ asA, tenants: { a } }) => {
  only();
  expect(succeeded(await asA.api("/api/server/storageLocationBackup.php", { storageLocations_id: 1 })), "server admins only").toBe(false);
  for (const id of ["x", "999999", ["1"]]) expect((await admin.api("/api/server/storageLocationBackup.php", { storageLocations_id: id as any })).json?.result, String(id)).toBe(false);
  expect((await admin.request.get("/api/server/storageLocationBackup.php?storageLocations_id=1").then((response) => response.json())).result).toBe(false);
  expect((await admin.api("/api/server/fileStorageTask.php", { task: "backup" })).json.error.message).toBe("No location has been chosen for backup copies");
  expect(cli("backup")).toMatchObject({ status: 1, output: expect.stringContaining("No location has been chosen") });

  const open = await saveLocation({ ...bucketFolder, name: "E2E open", bucket: "e2e-backup-open", delivery: "public", publicUrl: `${FAKE_S3_URL}/e2e-backup-open` });
  const archive = await saveLocation({ type: "Local", name: "E2E archive", path: copies, readOnly: 1 });
  const twin = await saveLocation({ ...bucketFolder, name: "E2E twin", bucket: BUCKET });
  await upload(asA, a.assetTypeId, "in the folder");
  for (const [id, why] of [[open.id, "public links"], [archive.id, "is read-only"], [twin.id, "same place as S3 bucket"], [2, "holds 1 file of its own"]] as const) {
    expect((await choose(id)).error.message).toContain(why);
  }
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id IN (?, ?)", [archive.id, twin.id]);
  dbQuery("UPDATE instances SET instances_storageLocation = 1 WHERE instances_id = ?", [a.instanceId]);
  expect((await choose(1)).error.message).toContain("is used for one business's files");
  dbQuery("UPDATE instances SET instances_storageLocation = NULL WHERE instances_id = ?", [a.instanceId]);

  const { id } = await saveLocation({ type: "Local", name: "E2E copies", path: copies });
  expect(await choose(id)).toMatchObject({ result: true });
  // It can't be public, read-only, deleted, shared, or sent anything else
  expect((await saveLocation({ storageLocations_id: id, name: "E2E copies", path: copies, readOnly: 1 })).refused).toContain("It holds the backup copies");
  expect((await saveLocation({ type: "Local", name: "E2E same", path: copies })).refused).toContain("Backup copies need a place of their own");
  expect((await admin.api("/api/server/storageLocationDelete.php", { storageLocations_id: id })).json.error.message).toContain("It holds the backup copies");
  expect((await admin.api("/api/server/fileStorageMove.php", { to: id })).json.error.message).toContain("holds the backup copies");
  expect(cli("migrate", `--to=${id}`).status).toBe(2);
  const rules = await admin.request.post("/server/fileStorage.php", { form: { savingStorageRules: "true", FILES_STORAGE_LARGE_MB: "0", FILES_STORAGE_LARGE_DRIVER: "Local", "kind[3]": String(id) }, maxRedirects: 0 });
  expect((await rules.text()).match(/id="rulesError">([^<]*)</)?.[1]).toContain("E2E copies holds the backup copies");
  // Set some other way, it is passed over
  setConfig({ FILES_STORAGE_DRIVER: String(id) });
  expect((await upload(asA, a.assetTypeId, "passed over")).storageLocations_id).toBe(1);

  // A bucket with copies of private files can't be made public once it is no longer the backup
  const bucket = await saveLocation({ ...bucketFolder, name: "E2E bucket copies", bucket: "e2e-backup-copies" });
  await choose(bucket.id);
  await run("backup");
  await choose("");
  expect((await saveLocation({ ...bucketFolder, storageLocations_id: bucket.id, name: "E2E bucket copies", bucket: "e2e-backup-copies", delivery: "public", publicUrl: `${FAKE_S3_URL}/e2e-backup-copies` })).refused).toContain("backup copies of files that need a login");
});

test("files are copied as they are uploaded, those the copy failed for are tried again, and copies go when the file does", async ({ asA, tenants: { a } }) => {
  only();
  const before = await upload(asA, a.assetTypeId, "stored earlier");
  const { id } = await saveLocation({ type: "Local", name: "E2E copies", path: copies });
  await choose(id);
  const file = await upload(asA, a.assetTypeId, "copied at once");
  expect(file).toMatchObject({ storageLocations_id: 2, s3files_backupLocation: id, s3files_backupTime: expect.any(String), s3files_backupError: null });
  expect(fs.readFileSync(path.join(copies, keyOf(file)), "utf8")).toBe("copied at once");

  // The upload works when the copy doesn't
  const uploads = path.join(copies, "uploads");
  fs.renameSync(uploads, path.join(copies, "aside"));
  fs.writeFileSync(uploads, "");
  const failed = await upload(asA, a.assetTypeId, "copied later");
  expect(failed).toMatchObject({ s3files_backupTime: null, s3files_backupError: "Couldn't be stored in E2E copies" });
  expect(await run("backup")).toMatchObject({ done: 0, remaining: 0, failed: [{ id: before.s3files_id }, { id: failed.s3files_id, reason: "Couldn't be stored in E2E copies" }] });
  expect((await admin.page("/server/fileStorage.php")).body.replace(/\s+/g, " ")).toContain("1 file has a copy in the E2E copies");
  fs.rmSync(uploads);
  fs.renameSync(path.join(copies, "aside"), uploads);
  expect(cli("backup", "--limit=1")).toMatchObject({ status: 0, output: "1 files copied to E2E copies, 0 failed\n" });
  expect(await run("backup")).toMatchObject({ done: 1, failed: [], remaining: 0 });
  for (const copied of [before, failed]) expect(fileRow(copied.s3files_id)).toMatchObject({ s3files_backupLocation: id, s3files_backupError: null });

  // Another place is chosen: every file needs a copy there, and the old ones are still known until it's made
  const bucket = await saveLocation({ ...bucketFolder, name: "E2E bucket copies", bucket: "e2e-backup-copies" });
  await choose(bucket.id);
  expect(fileRow(file.s3files_id).s3files_backupLocation).toBe(id);
  expect(await run("backup")).toMatchObject({ done: 3, failed: [], remaining: 0 });
  const copy = `${FAKE_S3_URL}/e2e-backup-copies/${keyOf(file)}`;
  expect(await (await fetch(copy)).text()).toBe("copied at once");

  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = NOW() - INTERVAL 10 DAY WHERE s3files_id = ?", [file.s3files_id]);
  cli("purge");
  expect((await fetch(copy)).status, "kept as long as the file is").toBe(200);
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = NOW() - INTERVAL 40 DAY WHERE s3files_id = ?", [file.s3files_id]);
  expect(cli("purge")).toMatchObject({ status: 0, output: expect.stringContaining("1 backup copies removed, 0 failed") });
  expect((await fetch(copy)).status).toBe(404);
  expect(fileRow(file.s3files_id).s3files_backupLocation).toBeNull();
});

test("a missing file is reported, and put back from its copy", async ({ asA, tenants: { a } }) => {
  only();
  await choose((await saveLocation({ type: "Local", name: "E2E copies", path: copies })).id);
  const lost = await upload(asA, a.assetTypeId, "lost and found");
  await choose("");
  const gone = await upload(asA, a.assetTypeId, "lost for good");
  expect(await run("check")).toMatchObject({ done: 2, failed: [] });
  for (const file of [lost, gone]) fs.rmSync(path.join(folder, keyOf(file)));
  expect(await run("check")).toMatchObject({ done: 0, failed: [{ id: lost.s3files_id, reason: "Isn't in Local, but has a backup copy" }, { id: gone.s3files_id, reason: "Isn't in Local, and has no backup copy" }] });
  const page = (await admin.page("/server/fileStorage.php")).body.replace(/\s+/g, " ");
  expect(page).toContain("2 files were missing when last looked for. 1 of them has a backup copy");

  expect(cli("restore", "--dry-run")).toMatchObject({ status: 0, output: expect.stringContaining("1 files would be restored") });
  expect(fs.existsSync(path.join(folder, keyOf(lost)))).toBe(false);
  expect(cli("restore")).toMatchObject({ status: 0, output: expect.stringContaining("1 files restored, 0 failed") });
  expect(fs.readFileSync(path.join(folder, keyOf(lost)), "utf8")).toBe("lost and found");
  expect([fileRow(lost.s3files_id).s3files_missingSince, fileRow(gone.s3files_id).s3files_missingSince]).toEqual([null, expect.any(String)]);

  // A location that can't be reached isn't one without its files: they are only put somewhere else if that is asked for
  setConfig({ AWS_S3_SERVER_ENDPOINT: "http://127.0.0.1:9" });
  dbQuery("UPDATE s3files SET storageLocations_id = 1, s3files_storage = 'S3' WHERE s3files_id = ?", [lost.s3files_id]);
  fs.rmSync(path.join(folder, keyOf(lost)));
  expect(await run("check")).toMatchObject({ failed: [{ id: lost.s3files_id, reason: "S3 couldn't be reached" }, { id: gone.s3files_id }] });
  expect(fileRow(lost.s3files_id).s3files_missingSince).toBeNull();
  expect(cli("restore")).toMatchObject({ status: 1, output: expect.stringContaining("0 files restored") });
  expect(cli("restore", "--to=Local")).toMatchObject({ status: 0, output: expect.stringContaining("1 files restored") });
  expect(fileRow(lost.s3files_id)).toMatchObject({ storageLocations_id: 2, s3files_storage: "Local" });
  expect(fs.readFileSync(path.join(folder, keyOf(lost)), "utf8")).toBe("lost and found");
});
