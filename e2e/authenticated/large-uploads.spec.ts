import { execFileSync, spawnSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { cacheCdn } from "../cdn";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/**
 * Files too large for one request, which go through the server in parts (PartUpload, api/s3files/partUpload*.php and
 * static-assets/js/partUpload.js). 26MB is over the 25MB a browser sends whole.
 */

const MB = 1048576;
const BUCKET = "e2e-large";
const LARGE = 26 * MB;
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE", "FILES_UPLOAD_MAX_MB", "FILES_UPLOAD_PART_MB", "FILES_STORAGE_LARGE_MB", "FILES_STORAGE_LARGE_DRIVER",
  "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];
const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
/** Not the same all through, so parts put together in the wrong order show */
const contents = (size: number) => {
  const buffer = Buffer.alloc(size, "part of a large file ");
  for (let at = 0; at + 4 < size; at += 65536) buffer.writeUInt32BE(at, at);
  return buffer;
};
const large = contents(LARGE);

let folder: string;
test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-large-"));
});
test.beforeEach(() => {
  setConfig({
    FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, FILES_TRANSFER_MODE: "Server", FILES_UPLOAD_PART_MB: "10",
    AWS_S3_BUCKET: BUCKET, AWS_S3_KEY: "e2e", AWS_S3_SECRET: "e2e", AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_BROWSER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled", AWS_S3_REGION: "us-east-1",
  });
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_original_name LIKE 'e2e-large%'");
  dbQuery("UPDATE instances SET instances_storageLimit = 0");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  cli("clean-uploads", "--hours=0");
  seedTenants();
});

const repoRoot = path.resolve(__dirname, "../..");
function cli(...args: string[]) {
  const result = spawnSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: repoRoot, env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  return { status: result.status, output: result.stdout + result.stderr };
}
const about = (locationId: number, size: number, extra: Params = {}): Params => ({ name: "e2e-large.zip", size, modified: 1, typeid: 11, subtype: locationId, typename: "E2E-LARGE", public: 0, ...extra });
async function call(session: Session, endpoint: "Start" | "Finish", params: Params) {
  return (await session.api(`/api/s3files/partUpload${endpoint}.php`, params)).json;
}
async function sendPart(session: Session, upload: string, offset: number, part: Buffer, name = "blob") {
  return (await session.upload("/api/s3files/partUpload.php", { upload, offset: String(offset), part: { name, mimeType: "application/octet-stream", buffer: part } })).json;
}
/** Uploads a whole file in parts, as partUpload.js does. Returns the last answer */
async function uploadInParts(session: Session, file: Buffer, params: Params) {
  const started = await call(session, "Start", params);
  expect(started, JSON.stringify(started)).toMatchObject({ result: true, response: { direct: false } });
  const { upload, part } = started.response;
  for (let at = started.response.received; at < file.length; at += part) {
    expect(await sendPart(session, upload, at, file.subarray(at, at + part))).toEqual({ result: true, response: { received: Math.min(at + part, file.length) } });
  }
  return call(session, "Finish", { upload });
}
type Row = { s3files_id: number; storageLocations_id: number; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_meta_size: number; instances_id: number; s3files_original_name: string; users_userid: number };
const fileRow = (id: number) => dbQuery<Row>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
const keyOf = (file: Row) => `${file.s3files_path}/${file.s3files_filename}.${file.s3files_extension}`;
/** The uploads the server has the files of, in its temporary folder */
const waiting = () => fs.readdirSync(os.tmpdir()).filter((name) => name.startsWith("adamrms-uploads-")).flatMap((name) => fs.readdirSync(path.join(os.tmpdir(), name)).map((file) => path.join(os.tmpdir(), name, file)));

test("a file over 25MB is uploaded in parts to a folder, and to the bucket the large-file rule gives by its real size", async ({ asA, tenants: { a } }) => {
  const local = await uploadInParts(asA, large, about(a.locationId, LARGE));
  expect(succeeded({ json: local } as any), JSON.stringify(local)).toBe(true);
  const file = fileRow(local.response.id);
  expect(file).toMatchObject({ storageLocations_id: 2, s3files_path: "uploads/E2E-LARGE", s3files_extension: "zip", s3files_meta_size: LARGE, instances_id: a.instanceId, users_userid: a.users.full.id });
  expect(fs.readFileSync(path.join(folder, keyOf(file))).equals(large)).toBe(true);

  setConfig({ FILES_STORAGE_LARGE_MB: "26", FILES_STORAGE_LARGE_DRIVER: "S3" });
  const bucket = fileRow((await uploadInParts(asA, large, about(a.locationId, LARGE))).response.id);
  expect(bucket).toMatchObject({ storageLocations_id: 1, s3files_meta_size: LARGE });
  const stored = await fetch(`${FAKE_S3_URL}/${BUCKET}/${keyOf(bucket)}`);
  expect(Buffer.from(await stored.arrayBuffer()).equals(large)).toBe(true);
  // A byte less than the rule's size stays in the folder
  setConfig({ FILES_STORAGE_LARGE_MB: "0.01", FILES_UPLOAD_PART_MB: "0.005" });
  const under = contents(10485);
  expect(fileRow((await uploadInParts(asA, under, about(a.locationId, under.length))).response.id)).toMatchObject({ storageLocations_id: 2, s3files_meta_size: 10485 });
  expect(waiting().filter((name) => name.endsWith(".part") && fs.statSync(name).size > 0), "what was stored isn't kept in the temporary folder too").toEqual([]);

  // Where browsers upload straight to the bucket, that is still how it goes
  setConfig({ FILES_TRANSFER_MODE: "Direct", FILES_STORAGE_DRIVER: "S3" });
  expect(await call(asA, "Start", about(a.locationId, LARGE))).toEqual({ result: true, response: { direct: true } });
});

test("a large file is sent on to a bucket in parts", () => {
  // The parts S3 takes are at least 5MB
  const output = execFileSync(PHP_BINARY, ["-r", `require "vendor/autoload.php"; require "src/common/libs/Config/Config.php"; require "src/common/libs/FileStorage/FileStorage.php";
    $DBLIB = new MysqliDb(["host" => getenv("DB_HOSTNAME"), "username" => getenv("DB_USERNAME"), "password" => getenv("DB_PASSWORD"), "db" => getenv("DB_DATABASE"), "port" => getenv("DB_PORT") ?: 3306]); $CONFIGCLASS = new Config;
    S3FileStorage::$partBytes = 5242880; $file = tempnam(sys_get_temp_dir(), "e2e"); file_put_contents($file, str_repeat("0123456789abcdef", 720896));
    $bucket = FileStorage::byId(1); $key = "uploads/E2E-LARGE/in-parts.pdf";
    echo json_encode([$bucket->put($key, $file, "application/pdf"), $bucket->failure(), $bucket->size($key), md5($bucket->get($key)) === md5_file($file)]); unlink($file);`],
    { cwd: repoRoot, env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  expect(JSON.parse(output)).toEqual([true, null, 11534336, true]);
});

test("an upload in parts carries on after an interruption, is held to its size, and only its own session can add to it", async ({ asA, asLimitedA, playwright, tenants: { a, b, password } }) => {
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  setConfig({ FILES_UPLOAD_PART_MB: "0.01", FILES_UPLOAD_MAX_MB: "25" });
  const file = contents(25000);
  const params = about(a.locationId, file.length, { name: "../../e2e-large <b>.p/../h\\p.PDF" });
  const { response: started } = await call(asA, "Start", params);
  expect(started).toMatchObject({ received: 0, part: 10486, upload: expect.stringMatching(/^[0-9a-f]{32}$/) });
  const { upload } = started;
  expect(await sendPart(asA, upload, 0, file.subarray(0, 10000), "../../../evil.php")).toMatchObject({ response: { received: 10000 } });
  // Sent again, or out of turn, it isn't added
  expect(await sendPart(asA, upload, 0, file.subarray(0, 10000))).toMatchObject({ response: { received: 10000 } });
  expect(await sendPart(asA, upload, 20000, file.subarray(20000))).toMatchObject({ response: { received: 10000 } });
  expect(await call(asA, "Finish", { upload }), "not all there yet").toEqual({ result: true, response: { received: 10000 } });
  expect(await sendPart(asA, upload, 10000, file.subarray(10000, 21000)), "over the size of a part").toMatchObject({ result: false });
  // Another session, of another business or of the same one, can neither add to it nor finish it
  for (const other of [asB, asLimitedA]) {
    expect(await sendPart(other, upload, 10000, file.subarray(10000, 12000))).toMatchObject({ result: false, error: { code: "UPLOAD-GONE" } });
    expect(await call(other, "Finish", { upload })).toMatchObject({ result: false, error: { code: "UPLOAD-GONE" } });
  }
  // The same file is carried on with, and another isn't
  expect((await call(asA, "Start", params)).response).toMatchObject({ upload, received: 10000 });
  expect((await call(asA, "Start", { ...params, modified: 2 })).response.upload).not.toBe(upload);
  expect(await sendPart(asA, upload, 10000, file.subarray(10000, 20000))).toMatchObject({ response: { received: 20000 } });
  expect(await sendPart(asA, upload, 20000, contents(5001)), "more than it was said to be").toMatchObject({ result: false });
  expect(await sendPart(asA, upload, 20000, file.subarray(20000))).toMatchObject({ response: { received: 25000 } });
  // The business can have run out of space since it started
  dbQuery("UPDATE instances SET instances_storageLimit = 1 WHERE instances_id = ?", [a.instanceId]);
  expect(await call(asA, "Finish", { upload })).toMatchObject({ error: { message: "Storage limit reached" } });
  dbQuery("UPDATE instances SET instances_storageLimit = 0 WHERE instances_id = ?", [a.instanceId]);
  const finished = await call(asA, "Finish", { upload });
  expect(finished.result, JSON.stringify(finished)).toBe(true);
  expect(await call(asA, "Finish", { upload }), "asked again, it isn't stored twice").toEqual(finished);
  const row = fileRow(finished.response.id);
  expect(keyOf(row)).toMatch(/^uploads\/E2E-LARGE\/\d+-\d+\.pdf$/);
  expect(fs.readFileSync(path.join(folder, keyOf(row))).equals(file)).toBe(true);
  dbQuery("DELETE FROM s3files WHERE s3files_id = ?", [row.s3files_id]);

  // Names that aren't an upload's id, and what can't be started
  for (const id of ["", "../" + upload, upload + ".json", "/etc/passwd", "a".repeat(32)]) {
    expect(await sendPart(asA, id, 0, file.subarray(0, 100)), id).toMatchObject({ result: false, error: { code: "UPLOAD-GONE" } });
    expect(await call(asA, "Finish", { upload: id }), id).toMatchObject({ result: false, error: { code: "UPLOAD-GONE" } });
  }
  expect(await call(asA, "Start", about(a.locationId, 25 * MB + 1))).toMatchObject({ error: { message: "Files can't be larger than 25MB" } });
  expect(await call(asA, "Start", about(b.locationId, 100))).toMatchObject({ error: { message: "Record not found" } });
  for (const wrong of [{ size: 0 }, { size: "1e3" }, { name: "" }, { name: ["x"] }, { typeid: 23 }, { typeid: 9, subtype: b.users.full.id }]) {
    expect(await call(asA, "Start", { ...about(a.locationId, 100), ...wrong }), JSON.stringify(wrong)).toMatchObject({ result: false });
  }
  dbQuery("UPDATE instances SET instances_storageLimit = 1 WHERE instances_id = ?", [a.instanceId]);
  expect(await call(asA, "Start", about(a.locationId, 100))).toMatchObject({ error: { message: "Storage limit reached" } });
  setConfig({ FILES_ENABLED: "Disabled" });
  for (const result of [await call(asA, "Start", about(a.locationId, 100)), await sendPart(asA, upload, 0, file), await call(asA, "Finish", { upload })]) expect(result).toMatchObject({ error: { message: "File uploads are disabled" } });
});

test("uploads that were given up are cleaned away", async ({ asA, tenants: { a } }) => {
  const start = async (name: string) => (await call(asA, "Start", about(a.locationId, 100, { name }))).response.upload as string;
  const old = await start("e2e-large-old.zip");
  const recent = await start("e2e-large-recent.zip");
  const files = (id: string) => waiting().filter((name) => name.includes(id));
  expect(files(old)).toHaveLength(2);
  expect(fs.statSync(path.dirname(files(old)[0])).mode & 0o777, "nobody else on the server can look into the folder").toBe(0o700);
  const age = () => files(old).forEach((name) => fs.utimesSync(name, new Date(0), new Date(0)));
  age();
  expect(cli("clean-uploads")).toMatchObject({ status: 0, output: expect.stringMatching(/^\d+ unfinished uploads removed\n$/) });
  expect([files(old).length, files(recent).length]).toEqual([0, 2]);
  const second = await start("e2e-large-old.zip");
  files(second).forEach((name) => fs.utimesSync(name, new Date(0), new Date(0)));
  await start("e2e-large-another.zip");
  expect([files(second).length, files(recent).length], "starting another does it too").toEqual([0, 2]);
  expect(cli("clean-uploads", "--hours=x").status).toBe(2);
});

test("the browser uploader sends a large file in parts, and a part that didn't arrive again", async ({ page, tenants }) => {
  const { a } = tenants;
  const source = path.join(folder, "e2e-large-video.mp4");
  fs.writeFileSync(source, large);
  await cacheCdn(page.context());
  await login(page, a.users.full.email, tenants.password);
  await page.goto(`/location/index.php?files&id=${a.locationId}`, { waitUntil: "domcontentloaded" });
  let parts = 0;
  await page.route("**/api/s3files/partUpload.php", (route) => (++parts === 2 ? route.abort() : route.continue()));
  await page.locator(".uppy-Dashboard-input").first().setInputFiles(source);
  const finished = page.waitForResponse((response) => response.url().includes("/api/s3files/partUploadFinish.php"));
  await page.locator(".uppy-StatusBar-actionBtn--upload").click();
  const { response } = await (await finished).json();
  expect(parts, "three parts, one of them twice").toBe(4);
  const file = fileRow(response.id);
  expect(file).toMatchObject({ s3files_original_name: "e2e-large-video.mp4", s3files_extension: "mp4", s3files_meta_size: LARGE });
  expect(fs.readFileSync(path.join(folder, keyOf(file))).equals(large)).toBe(true);
});
