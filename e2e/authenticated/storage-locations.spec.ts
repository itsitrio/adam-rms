import { execFileSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/**
 * Storage locations a server admin adds on the File storage page (server/fileStorage.php, api/server/storageLocation*.php),
 * each with its own way of sending files to browsers and taking them from them, and the rules a location with public
 * links is held to. The buckets are e2e/setup/fakeS3.php, which answers unsigned requests too, as a public one would.
 */

const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==", "base64");
const SECRET = "e2eNeverShown+/SecretValue";
const BUCKET = "e2e-locations-main";
const PUBLIC_BUCKET = "e2e-locations-public";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE", "FILES_STORAGE_KINDS", "FILES_STORAGE_LARGE_MB", "FILES_STORAGE_LARGE_DRIVER", "CSP_ENABLED", "CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN",
  "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];

let admin: Session;
let folder: string;
/** Every body the admin has been sent, none of which may hold a secret */
const seen: string[] = [];

const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};

test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-locations-"));
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
});
test.beforeEach(() => {
  setConfig({
    FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, AWS_S3_BUCKET: BUCKET, AWS_S3_KEY: "e2e", AWS_S3_SECRET: SECRET,
    AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_BROWSER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled", AWS_S3_REGION: "us-east-1",
  });
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-LOCATIONS%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
  dbQuery("UPDATE storageLocations SET storageLocations_delivery = NULL, storageLocations_upload = NULL, storageLocations_publicUrl = NULL");
  dbQuery("UPDATE instances SET instances_storageDriver = NULL, instances_storageLocation = NULL");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  seedTenants();
});

async function call(action: "Save" | "Delete" | "Test", params: Params) {
  const response = await admin.api(`/api/server/storageLocation${action}.php`, params);
  seen.push(response.body);
  return response;
}
const bucketFields = (bucket: string) => ({ type: "S3", preset: "other", bucket, key: "e2e-key-id", secret: SECRET, serverEndpoint: FAKE_S3_URL });
const PUBLIC = { ...bucketFields(PUBLIC_BUCKET), name: "E2E public", delivery: "public", upload: "server", publicUrl: `${FAKE_S3_URL}/${PUBLIC_BUCKET}/` };
async function add(params: Params) {
  const response = await call("Save", params);
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.storageLocations_id as number;
}
/** Expects a call to be refused, and returns why */
async function refusal(action: "Save" | "Delete" | "Test", params: Params) {
  const response = await call(action, params);
  expect(response.json?.result, `${JSON.stringify(params)}\n${response.body.slice(0, 500)}`).toBe(false);
  return response.json.error.message as string;
}
type LocationRow = { name: string; settings: string | null; delivery: string | null; upload: string | null; publicUrl: string | null; deleted: number };
const locationRow = (id: number) => dbQuery<LocationRow>("SELECT storageLocations_name name, storageLocations_settings settings, storageLocations_delivery delivery, storageLocations_upload upload, storageLocations_publicUrl publicUrl, storageLocations_deleted deleted FROM storageLocations WHERE storageLocations_id = ?", [id])[0];

type FileRow = { s3files_id: number; storageLocations_id: number; s3files_path: string; s3files_filename: string; s3files_extension: string };
const fileRow = (id: number) => dbQuery<FileRow>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
const keyOf = (file: FileRow) => `${file.s3files_path}/${file.s3files_filename}.${file.s3files_extension}`;
/** Uploads through the app's uploader, which stores each file where the rules say */
async function upload(session: Session, typeid: number, subtype: number, name = "Rider.png") {
  const response = await session.upload("/api/s3files/appUploader.php", { typeid: String(typeid), subtype: String(subtype), filename: name, typename: "E2E-LOCATIONS", file: { name, mimeType: "image/png", buffer: PNG } });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return fileRow(response.json.response.id);
}
async function linkFor(session: Session, id: number, extra: Params = {}) {
  const response = await session.api("/api/file/index.php", { f: id, ...extra });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.url as string;
}
/** Saves rules as the page's form does */
async function saveRules(form: Record<string, string>) {
  const response = await admin.request.post("/server/fileStorage.php", { form: { savingStorageRules: "true", FILES_STORAGE_LARGE_MB: "0", FILES_STORAGE_LARGE_DRIVER: "Local", ...form }, maxRedirects: 0 });
  const body = await response.text();
  seen.push(body);
  return { status: response.status(), error: body.match(/id="rulesError">([^<]*)</)?.[1] };
}
/** Runs PHP with the app's storage classes loaded, as bin/file-storage.php does */
const php = (code: string, ...args: string[]) =>
  execFileSync(PHP_BINARY, ["-r", `require "vendor/autoload.php"; require "src/common/libs/Config/Config.php"; require "src/common/libs/FileStorage/FileStorage.php"; $DBLIB = new MysqliDb(["host" => getenv("DB_HOSTNAME"), "username" => getenv("DB_USERNAME"), "password" => getenv("DB_PASSWORD"), "db" => getenv("DB_DATABASE"), "port" => getenv("DB_PORT") ?: 3306]); $CONFIGCLASS = new Config; $CONFIG = $CONFIGCLASS->getConfigArray(); ${code}`, ...args],
    { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" });

test("a location is added from the page with a provider's preset, then changed, tested and deleted", async ({ page }) => {
  await cacheCdn(page.context());
  await login(page, TEST_USER.email, TEST_USER.password);
  await page.goto("/server/fileStorage.php", { waitUntil: "domcontentloaded" });
  await page.locator("#addLocation").click();
  await page.locator("#location-name").fill("E2E R2 <b>");
  await page.locator("#location-bucket").fill("e2e-r2");
  await page.locator("#location-key").fill("e2e-key-id");
  await page.locator("#location-secret").fill(SECRET);
  await page.locator("#location-account").pressSequentially("abc123");
  await expect(page.locator("#location-region"), "Cloudflare needs no region, so it is only under Advanced").toBeHidden();
  await expect(page.locator("#location-serverEndpoint")).toHaveAttribute("placeholder", "https://abc123.r2.cloudflarestorage.com");
  await page.locator("#location-delivery").selectOption("public");
  await expect(page.locator("#location-upload"), "best for a public location").toHaveValue("server");
  await page.locator("#location-delivery").selectOption("server");
  await expect(page.locator("#locationPublic")).toBeHidden();
  await page.locator("#location-upload").selectOption("");
  await page.locator("#locationForm [type=submit]").click();
  const card = page.locator(".storageDriver", { hasText: "E2E R2 <b>" });
  await expect(card).toContainText("S3-compatible bucket (Cloudflare R2)");
  const id = Number(await card.getAttribute("data-driver"));
  expect(JSON.parse(locationRow(id).settings!)).toMatchObject({ preset: "r2", account: "abc123", serverEndpoint: "https://abc123.r2.cloudflarestorage.com", region: "auto", pathStyle: "Enabled", secret: SECRET });
  expect(locationRow(id)).toMatchObject({ name: "E2E R2 <b>", delivery: "server", upload: null });

  // Opened again it is as it was left, with the secret blank
  await card.locator(".editLocation").click();
  await expect(page.locator("#location-preset")).toHaveValue("r2");
  await expect(page.locator("#location-account")).toHaveValue("abc123");
  await expect(page.locator("#location-serverEndpoint")).toHaveValue("");
  await expect(page.locator("#location-secret")).toHaveValue("");
  await page.locator("#location-preset").selectOption("aws");
  await expect(page.locator("#location-region"), "AWS needs one").toBeVisible();
  await page.locator("#location-preset").selectOption("other");
  await page.locator("#location-serverEndpoint").fill("nonsense");
  await page.locator("#locationForm [type=submit]").click();
  await expect(page.locator("#locationError")).toHaveText("Endpoints must be http:// or https:// addresses.");
  await page.locator("#location-serverEndpoint").fill(FAKE_S3_URL);
  await page.locator("#location-name").fill("E2E moved");
  await page.locator("#locationForm [type=submit]").click();
  const renamed = page.locator(`.storageDriver[data-driver="${id}"]`);
  await expect(renamed).toContainText("E2E moved");
  expect(JSON.parse(locationRow(id).settings!)).toMatchObject({ preset: "other", serverEndpoint: FAKE_S3_URL, secret: SECRET });
  await renamed.locator(".testLocation").click();
  await expect(renamed.locator(".locationResult")).toHaveText("Working: a test file was stored, read back and deleted.");

  await renamed.locator(".deleteLocation").click();
  await page.locator(".bootbox .btn-danger").click();
  await expect(renamed).toHaveCount(0);
  expect(locationRow(id).deleted).toBe(1);
});

test("what a location is given is checked, and providers' endpoints are worked out", async ({ asA }) => {
  const base = { ...bucketFields("e2e-checked"), name: "E2E checked" };
  for (const [params, message] of [
    [{ ...base, name: "" }, "Enter a name"], [{ ...base, name: "x".repeat(101) }, "Enter a name"], [{ ...base, name: "local FOLDER" }, "Another location has that name"],
    [{ ...base, type: "FTP" }, "Choose a type"], [{ ...base, preset: "nobody" }, "Choose the provider"], [{ ...base, bucket: "../x" }, "bucket's name"],
    [{ ...base, serverEndpoint: "" }, "Enter the endpoint"], [{ ...base, serverEndpoint: "ftp://bucket.example" }, "http:// or https://"], [{ ...base, serverEndpoint: "https://user:pw@bucket.example" }, "http:// or https://"],
    [{ ...base, browserEndpoint: "javascript:alert(1)" }, "http:// or https://"], [{ ...base, pathStyle: "maybe" }, "Path-style"], [{ ...base, key: "" }, "Enter the access key ID"], [{ ...base, secret: "" }, "Enter the secret access key"],
    [{ ...base, preset: "aws", serverEndpoint: "" }, "region"], [{ ...base, preset: "r2", serverEndpoint: "" }, "account ID"],
    [{ ...base, delivery: "carrier pigeon" }, "downloaded"], [{ ...base, upload: "signed" }, "uploaded"],
    [{ ...base, delivery: "public" }, "Enter the public URL"], [{ ...base, delivery: "public", publicUrl: "https://files.example.com/?x=" }, "public URL must be"],
    [{ type: "Local", name: "E2E folder", path: "relative/folder" }, "absolute path"], [{ type: "Local", name: "E2E folder", path: `${folder}/../elsewhere` }, "without . or .."],
    [{ type: "Local", name: "E2E folder", path: path.resolve(__dirname, "../../src/e2e-files") }, "web root"], [{ type: "Local", name: "E2E folder", path: folder, delivery: "public" }, "downloaded"],
    [{ storageLocations_id: 2 }, "configuration page"], [{ storageLocations_id: 999999, ...base }, "not found"],
  ] as [Params, string][]) expect(await refusal("Save", params), JSON.stringify(params)).toContain(message);
  // A link to a folder inside the web root is no way round that
  fs.symlinkSync(path.resolve(__dirname, "../../src"), path.join(folder, "link"));
  expect(await refusal("Save", { type: "Local", name: "E2E folder", path: path.join(folder, "link/e2e-files") })).toContain("web root");
  expect(fs.existsSync(path.resolve(__dirname, "../../src/e2e-files"))).toBe(false);
  expect(dbQuery("SELECT storageLocations_id FROM storageLocations")).toHaveLength(2);

  const { serverEndpoint, ...without } = base;
  for (const [preset, region, endpoint, pathStyle] of [
    ["aws", "eu-west-2", "https://s3.eu-west-2.amazonaws.com", "Disabled"], ["b2", "us-west-004", "https://s3.us-west-004.backblazeb2.com", "Disabled"], ["spaces", "nyc3", "https://nyc3.digitaloceanspaces.com", "Disabled"],
    ["wasabi", "us-east-1", "https://s3.us-east-1.wasabisys.com", "Disabled"], ["gcs", "", "https://storage.googleapis.com", "Enabled"],
  ]) {
    const id = await add({ ...without, name: `E2E ${preset}`, preset, region });
    expect(JSON.parse(locationRow(id).settings!)).toMatchObject({ preset, serverEndpoint: endpoint, pathStyle });
  }
  // One of Cloudflare's jurisdictions has an endpoint of its own, given in place of the usual one
  const european = await add({ ...base, name: "E2E EU", preset: "r2", account: "abc123", serverEndpoint: "https://abc123.eu.r2.cloudflarestorage.com" });
  expect(JSON.parse(locationRow(european).settings!)).toMatchObject({ serverEndpoint: "https://abc123.eu.r2.cloudflarestorage.com", region: "auto" });

  // The built-in bucket's name and connection stay as they are, whatever is sent
  await add({ ...base, storageLocations_id: 1, name: "E2E renamed", delivery: "server" });
  expect(locationRow(1)).toMatchObject({ name: "S3 bucket", settings: null, delivery: "server" });
  expect(await refusal("Delete", { storageLocations_id: 1 })).toContain("built-in");

  // A folder, whose files go through this server
  const local = await add({ type: "Local", name: "E2E folder", path: `${folder}/second/` });
  expect(locationRow(local)).toMatchObject({ settings: JSON.stringify({ path: `${folder}/second` }), delivery: null });
  expect((await call("Test", { storageLocations_id: local })).json.response.working).toBe(true);

  // Links, which are GETs, change nothing, even with everything they need
  for (const action of ["Save", "Delete", "Test"]) {
    const response = await admin.api(`/api/server/storageLocation${action}.php`, { ...base, storageLocations_id: local, name: "By a link" }, "GET");
    expect(succeeded(response), action).toBe(false);
    expect((await asA.api(`/api/server/storageLocation${action}.php`, { storageLocations_id: local })).json?.error?.code, action).toBe("AUTH-ERROR");
  }
  expect(locationRow(local)).toMatchObject({ name: "E2E folder", deleted: 0 });
});

test("a location is tested by storing, reading, publishing and deleting a file, and a saved secret is never sent back", async () => {
  await fetch(`${FAKE_S3_URL}/_log`, { method: "DELETE" });
  const id = await add(PUBLIC);
  // Changed without giving the secret again
  await add({ ...PUBLIC, storageLocations_id: id, secret: "", name: "E2E still public" });
  expect(JSON.parse(locationRow(id).settings!).secret).toBe(SECRET);
  const works = await call("Test", { storageLocations_id: id });
  expect(works.json.response).toMatchObject({ working: true, steps: ["write", "read", "public", "delete"].map((step) => ({ step, ok: true, message: null })) });
  const log: { method: string; path: string }[] = await (await fetch(`${FAKE_S3_URL}/_log`)).json();
  const [written] = log.filter((entry) => entry.method === "PUT");
  expect(written.path).toContain(`/${PUBLIC_BUCKET}/uploads/CONNECTION-TEST/`);
  expect((await fetch(FAKE_S3_URL + written.path)).status, "the test file is gone").toBe(404);

  // Saving isn't refused for a public URL that doesn't work, but the test says so
  await add({ ...PUBLIC, storageLocations_id: id, publicUrl: `${FAKE_S3_URL}/another-bucket` });
  const notPublished = await call("Test", { storageLocations_id: id });
  expect(notPublished.json.response).toMatchObject({ working: false });
  expect(notPublished.json.response.steps[2]).toEqual({ step: "public", ok: false, message: "The public URL answered with status 404" });
  expect(notPublished.json.response.steps[3], "it's still tidied up").toMatchObject({ step: "delete", ok: true });

  // Nothing listens on port 9
  const broken = await add({ ...bucketFields("e2e-broken"), name: "E2E broken", serverEndpoint: "http://127.0.0.1:9" });
  expect((await call("Test", { storageLocations_id: broken })).json.response).toEqual({ working: false, steps: [{ step: "write", ok: false, message: "The bucket couldn't be reached" }] });

  // Not in the pages, what the endpoints answer, or what is logged
  for (const page of ["/server/fileStorage.php", "/server/config.php", "/server/auditLog.php?q=STORAGE-LOCATION"]) seen.push((await admin.page(page)).body);
  expect(seen.some((body) => body.includes("e2e-key-id")), "the page does show the access key ID").toBe(true);
  for (const form of [SECRET, JSON.stringify(SECRET).slice(1, -1), encodeURIComponent(SECRET), "e2eNeverShown"]) expect(seen.filter((body) => body.includes(form)), form).toEqual([]);
  expect(dbQuery("SELECT auditLog_id FROM auditLog WHERE auditLog_actionData LIKE '%e2eNeverShown%'")).toEqual([]);
  expect(dbQuery("SELECT analyticsEvents_id FROM analyticsEvents WHERE analyticsEvents_payload LIKE '%e2eNeverShown%'")).toEqual([]);
});

test("each location sends and takes files its own way, and can't be deleted while it is needed", async ({ asA, tenants: { a } }) => {
  const viaServer = await add({ ...bucketFields("e2e-locations-server"), name: "E2E through server", delivery: "server", upload: "server" });
  const direct = await add({ ...bucketFields("e2e-locations-direct"), name: "E2E direct", delivery: "signed", upload: "direct" });
  expect((await saveRules({ "kind[3]": String(viaServer), "kind[4]": String(direct) })).status).toBe(302);

  const ask = async (typeid: number) => (await asA.request.post("/api/s3files/generateSignatureUppy.php", { data: { filename: "uploads/E2E-LOCATIONS/x.png", contentType: "image/png", typeid, size: PNG.length } })).json();
  const send = (typeid: number, subtype: number) => asA.upload("/api/s3files/upload.php", { typeid: String(typeid), subtype: String(subtype), type: "E2E-LOCATIONS", file: { name: "Rider.png", mimeType: "image/png", buffer: PNG } });
  // Whatever the server's own setting is, as both have made their choice
  for (const FILES_TRANSFER_MODE of ["Direct", "Server"]) {
    setConfig({ FILES_TRANSFER_MODE });
    const sent = await send(3, a.assetTypeId);
    expect(succeeded(sent), sent.body.slice(0, 300)).toBe(true);
    const file = fileRow(sent.json.response.id);
    expect(file.storageLocations_id).toBe(viaServer);
    expect((await ask(3)).result, "not told where the bucket is").toBe(false);
    const stream = await linkFor(asA, file.s3files_id);
    expect(stream).toContain(`${BASE_URL}/api/file/stream.php?`);
    expect((await (await asA.request.get(stream)).body()).equals(PNG)).toBe(true);

    expect(succeeded(await send(4, a.assetId)), "not taken by this server").toBe(false);
    const signature = await ask(4);
    expect(signature.url).toContain(`${FAKE_S3_URL}/e2e-locations-direct/${signature.key}?`);
    expect((await asA.request.put(signature.url, { data: PNG, headers: signature.headers })).status()).toBe(200);
    const recorded = await asA.api("/api/s3files/uploadSuccess.php", { name: signature.key, typeid: 4, subtype: a.assetId, public: 0, originalName: "Rider.png" });
    expect(succeeded(recorded), recorded.body.slice(0, 300)).toBe(true);
    const signed = await linkFor(asA, recorded.json.response.id);
    expect(signed).toMatch(new RegExp(`^${FAKE_S3_URL}/e2e-locations-direct/${signature.key}\\?.*X-Amz-Signature=`));
  }

  expect(await refusal("Delete", { storageLocations_id: direct })).toBe("E2E direct holds 2 files. Move them somewhere else first, under Move files");
  dbQuery("DELETE FROM s3files WHERE storageLocations_id = ?", [direct]);
  expect(await refusal("Delete", { storageLocations_id: direct })).toBe("E2E direct is used for Asset files. Send those somewhere else first, under Where new files go");
  // The default can be chosen on the page too, and while it is one it can't be deleted either
  expect((await saveRules({ FILES_STORAGE_DRIVER: String(direct) })).status).toBe(302);
  expect((await upload(asA, 7, a.projectId)).storageLocations_id).toBe(direct);
  dbQuery("DELETE FROM s3files WHERE storageLocations_id = ?", [direct]);
  expect(await refusal("Delete", { storageLocations_id: direct })).toContain("used for files no rule covers");
  expect((await saveRules({ FILES_STORAGE_DRIVER: "Local" })).status).toBe(302);
  expect(succeeded(await call("Delete", { storageLocations_id: direct }))).toBe(true);
  expect(locationRow(direct).deleted).toBe(1);
  expect((await admin.page("/server/fileStorage.php")).body).not.toContain("E2E direct");
});

test("a public location gives permanent links to the kinds shown without a login", async ({ asA, playwright, tenants: { a } }) => {
  const id = await add(PUBLIC);
  expect((await saveRules({ "kind[2]": String(id) })).status).toBe(302);
  const file = await upload(asA, 2, a.assetTypeId);
  expect(file.storageLocations_id).toBe(id);
  const anonymous = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const visitor = new Session(anonymous);
    const link = await linkFor(visitor, file.s3files_id);
    expect(link).toBe(`${FAKE_S3_URL}/${PUBLIC_BUCKET}/${keyOf(file)}`);
    const opened = await anonymous.get(link);
    expect((await opened.body()).equals(PNG)).toBe(true);
    expect(opened.headers()["content-type"]).toBe("image/png");
    // A plain link can't ask for a download, so that goes through the server
    const download = await linkFor(visitor, file.s3files_id, { d: 1 });
    expect(download).toContain(`${BASE_URL}/api/file/stream.php?`);
    const downloaded = await anonymous.get(download);
    expect(downloaded.headers()["content-disposition"]).toBe('attachment; filename="Rider.png"');
    expect((await downloaded.body()).equals(PNG)).toBe(true);
    // Something that could run as a page at the public address is stored as a download
    const page = await upload(asA, 2, a.assetTypeId, "page.html");
    expect((await anonymous.get(await linkFor(visitor, page.s3files_id))).headers()["content-type"]).toBe("application/octet-stream");
    // Each part of the key is encoded, and an older file's can hold anything
    dbQuery("UPDATE s3files SET s3files_filename = 'a b#c?d' WHERE s3files_id = ?", [page.s3files_id]);
    expect(await linkFor(visitor, page.s3files_id)).toBe(`${FAKE_S3_URL}/${PUBLIC_BUCKET}/uploads/E2E-LOCATIONS/a%20b%23c%3Fd.html`);

    // The browser is allowed to load from the public address, and isn't told of the bucket's own, which it never reaches
    await add({ ...PUBLIC, storageLocations_id: id, serverEndpoint: "https://api.bucket.example", publicUrl: "https://files.example.com/media" });
    setConfig({ CSP_ENABLED: "Enabled", CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN: "https://images.example.com" });
    const policy = async () => (await anonymous.get("/login/")).headers()["content-security-policy"];
    expect(await policy()).toMatch(/img-src [^;]*https:\/\/files\.example\.com( |;)/);
    expect(await policy()).not.toContain("api.bucket.example");
    await add({ ...PUBLIC, storageLocations_id: id, serverEndpoint: "https://api.bucket.example", publicUrl: "https://files.example.com/media", upload: "direct" });
    expect(await policy(), "uploads go straight there").toContain("https://api.bucket.example");
    // Cloudflare's image transformation takes the public link as it takes any other
    expect(await linkFor(visitor, file.s3files_id, { s: "small" })).toBe(`https://images.example.com/cdn-cgi/image/onerror=redirect,width=100,fit=scale-down/https://files.example.com/media/${keyOf(file)}`);
    expect(await linkFor(visitor, file.s3files_id, { d: 1 }), "a download isn't an image to resize").toContain(`${BASE_URL}/api/file/stream.php?`);

    // The checks on who may see a file come first, as anywhere: a deleted one has no link
    dbQuery("UPDATE s3files SET s3files_meta_deleteOn = '2020-01-01' WHERE s3files_id = ?", [file.s3files_id]);
    expect(succeeded(await visitor.api("/api/file/index.php", { f: file.s3files_id }))).toBe(false);
  } finally {
    await anonymous.dispose();
  }
});

test("files that need a login never go to a public location, whatever sends them there", async ({ asA, playwright, tenants: { a } }) => {
  const id = await add(PUBLIC);
  const inFolder = await upload(asA, 3, a.assetTypeId);
  expect(inFolder.storageLocations_id).toBe(2);

  // Rules saved from the page
  expect((await saveRules({ "kind[3]": String(id) })).error).toContain("can&#039;t be used for files that need a login: Asset type files");
  for (const rule of [{ FILES_STORAGE_DRIVER: String(id) }, { [`business[${a.instanceId}]`]: String(id) }, { FILES_STORAGE_LARGE_MB: "1", FILES_STORAGE_LARGE_DRIVER: String(id) }]) {
    expect((await saveRules(rule as Record<string, string>)).error, JSON.stringify(rule)).toContain("only a rule for a kind of file shown without a login");
  }
  // And the default, from the configuration page
  const config = php(`echo json_encode((new Config)->formArrayProcess(["FILES_STORAGE_DRIVER" => $argv[1]], "File Storage"));`, String(id));
  expect(JSON.parse(config).FILES_STORAGE_DRIVER).toContain("public storage location");
  expect(dbQuery("SELECT config_value v FROM config WHERE config_key = 'FILES_STORAGE_DRIVER'")).toEqual([{ v: "Local" }]);

  // Rules that name it all the same, as ones from environment variables could, are passed over
  const everything = () => {
    setConfig({ FILES_STORAGE_KINDS: `{"3":"${id}","2":"${id}"}`, FILES_STORAGE_LARGE_MB: "0.00001", FILES_STORAGE_LARGE_DRIVER: String(id), FILES_STORAGE_DRIVER: String(id) });
    dbQuery("UPDATE instances SET instances_storageLocation = ? WHERE instances_id = ?", [id, a.instanceId]);
  };
  everything();
  expect((await upload(asA, 3, a.assetTypeId)).storageLocations_id, "the default is the built-in bucket when the one chosen can't be").toBe(1);
  expect((await upload(asA, 2, a.assetTypeId)).storageLocations_id, "its kind's rule is the only one that counts").toBe(id);
  // Nor does a kind that isn't quite one of them count as one: the database would round 2.9 to 3
  expect(JSON.parse(php(`echo json_encode(array_map(fn($kind) => FileStorage::forUpload($kind, null)->id(), [2, "2", "2.9", "2abc", null, 9, 3]));`))).toEqual([id, id, 1, 1, 1, 1, 1]);
  // With the built-in bucket public as well, there is still the folder
  dbQuery("UPDATE storageLocations SET storageLocations_delivery = 'public', storageLocations_publicUrl = 'https://main.example.com' WHERE storageLocations_id = 1");
  expect((await upload(asA, 3, a.assetTypeId)).storageLocations_id).toBe(2);
  dbQuery("UPDATE storageLocations SET storageLocations_delivery = NULL, storageLocations_publicUrl = NULL WHERE storageLocations_id = 1");

  // Moving to match the rules follows the same ones, so nothing that needs a login goes there
  const moveAll = async (params: Params) => {
    for (let after = 0, remaining = 1; remaining > 0; ) {
      const response = await admin.api("/api/server/fileStorageMove.php", { ...params, after });
      expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
      ({ after, remaining } = response.json.response);
    }
  };
  const privateFiles = () => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE storageLocations_id = ? AND s3files_meta_type NOT IN (2, 5, 10, 15, 16, 17)", [id])[0].n;
  await moveAll({ to: "rules" });
  expect(privateFiles()).toBe(0);
  dbQuery("UPDATE instances SET instances_storageLocation = NULL");
  setConfig({ FILES_STORAGE_KINDS: "", FILES_STORAGE_LARGE_MB: "0", FILES_STORAGE_DRIVER: "Local" });
  const picture = await upload(asA, 2, a.assetTypeId);
  expect(picture.storageLocations_id).toBe(2);
  // From the page's other button, only the kinds that may go do, and asking for another kind is refused
  await moveAll({ to: id, business: a.instanceId });
  expect(fileRow(picture.s3files_id).storageLocations_id).toBe(id);
  expect(privateFiles()).toBe(0);
  const refused = await admin.api("/api/server/fileStorageMove.php", { to: id, kind: 3 });
  expect(refused.json?.error).toMatchObject({ code: "STATUS-ERROR", message: expect.stringContaining("needs a login") });
  // From the command line, and by the engine itself, even when it isn't told the kind
  const cli = execFileSync(PHP_BINARY, ["bin/file-storage.php", "migrate", `--to=${id}`, "--dry-run"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  expect(cli).toContain("files of kinds that need a login were left where they are");
  expect(cli).not.toContain(`file ${inFolder.s3files_id}:`);
  const engine = php(`$DBLIB->where("s3files_id", (int) $argv[1]); $file = $DBLIB->getOne("s3files"); $to = FileStorage::byId((int) $argv[2]); $kindless = $file; unset($kindless["s3files_meta_type"]); echo json_encode([FileStorage::move($file, $to), FileStorage::move($kindless, $to)]);`, String(inFolder.s3files_id), String(id));
  expect(JSON.parse(engine)).toEqual([{ error: "kind", moved: false, sourceDeleted: false }, { error: "kind", moved: false, sourceDeleted: false }]);

  // An upload straight to it is only recorded as the kind it was for
  await add({ ...PUBLIC, storageLocations_id: id, upload: "direct" });
  setConfig({ FILES_STORAGE_KINDS: `{"2":"${id}"}` });
  const signature = await (await asA.request.post("/api/s3files/generateSignatureUppy.php", { data: { filename: "uploads/E2E-LOCATIONS/x.html", contentType: "text/html", typeid: 2, size: 5 } })).json();
  expect(signature.url).toContain(`/${PUBLIC_BUCKET}/`);
  expect(signature.headers["content-type"], "not what the browser said").toBe("application/octet-stream");
  await asA.request.put(signature.url, { data: "small", headers: signature.headers });
  expect(succeeded(await asA.api("/api/s3files/uploadSuccess.php", { name: signature.key, typeid: 3, subtype: a.assetTypeId, public: 0, originalName: "x.html" }))).toBe(false);
  expect((await fetch(`${FAKE_S3_URL}/${PUBLIC_BUCKET}/${signature.key}`)).status, "and it was removed").toBe(404);

  // Should one be there all the same, it isn't given a public link, and those who can't see it get no link at all
  dbQuery("UPDATE s3files SET s3files_meta_type = 3 WHERE s3files_id = ?", [picture.s3files_id]);
  expect(await linkFor(asA, picture.s3files_id)).toContain("/api/file/stream.php?");
  const anonymous = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    expect(succeeded(await new Session(anonymous).api("/api/file/index.php", { f: picture.s3files_id }))).toBe(false);
  } finally {
    await anonymous.dispose();
  }
});

test("a location can't become public while it holds, or is sent, files that need a login", async ({ asA, tenants: { a } }) => {
  const settings = { ...bucketFields("e2e-locations-later"), name: "E2E later" };
  const id = await add({ ...settings, delivery: "server", upload: "server" });
  const goPublic = { ...settings, storageLocations_id: id, delivery: "public", upload: "server", publicUrl: "https://files.example.com" };
  const rules: [Record<string, string>, string][] = [
    [{ "kind[3]": String(id) }, "used for Asset type files"], [{ [`business[${a.instanceId}]`]: String(id) }, "one business's files"],
    [{ FILES_STORAGE_LARGE_MB: "1", FILES_STORAGE_LARGE_DRIVER: String(id) }, "large files"], [{ FILES_STORAGE_DRIVER: String(id) }, "files no rule covers"],
  ];
  for (const [rule, reason] of rules) {
    expect((await saveRules({ "kind[3]": "", FILES_STORAGE_DRIVER: "Local", [`business[${a.instanceId}]`]: "", ...rule })).status).toBe(302);
    expect(await refusal("Save", goPublic)).toContain(reason);
  }
  expect((await saveRules({ FILES_STORAGE_DRIVER: "Local", "kind[2]": String(id), "kind[3]": String(id) })).status).toBe(302);
  const picture = await upload(asA, 2, a.assetTypeId);
  const document = await upload(asA, 3, a.assetTypeId);
  // A deleted file is still in the bucket, so it counts
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = '2020-01-01' WHERE s3files_id = ?", [document.s3files_id]);
  expect((await saveRules({ "kind[2]": String(id) })).status).toBe(302);
  expect(await refusal("Save", goPublic)).toContain("It holds 1 file of kinds that need a login");
  expect(locationRow(id).delivery).toBe("server");

  // A second location for the same bucket would have the first one's files opened by the public address
  expect(await refusal("Save", { ...goPublic, storageLocations_id: "", name: "E2E same bucket" })).toContain("the same bucket as E2E later");
  dbQuery("DELETE FROM s3files WHERE s3files_id = ?", [document.s3files_id]);
  await add(goPublic);
  expect(await linkFor(asA, picture.s3files_id)).toBe(`https://files.example.com/${keyOf(picture)}`);
  expect(await refusal("Save", { ...settings, name: "E2E same bucket" })).toContain("the same bucket as E2E later");
  // The configuration page can still point the built-in bucket there, so the File storage page says what's wrong and won't send files to it
  setConfig({ AWS_S3_BUCKET: "e2e-locations-later" });
  expect((await admin.page("/server/fileStorage.php")).body).toContain("It is the same bucket as E2E later");
  expect((await saveRules({ "kind[3]": "S3" })).error).toContain("It is the same bucket as E2E later");
  setConfig({ AWS_S3_BUCKET: BUCKET });
  // The built-in bucket is held to the same: the seeded files in it need a login
  expect(await refusal("Save", { storageLocations_id: 1, delivery: "public", publicUrl: "https://main.example.com" })).toMatch(/It holds \d+ files? of kinds that need a login/);
});
