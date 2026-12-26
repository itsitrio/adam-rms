import { execFileSync } from "child_process";
import { createHash, createHmac } from "crypto";
import fs from "fs";
import os from "os";
import path from "path";
import type { APIRequestContext } from "@playwright/test";
import { test, expect, dbQuery, newSession, seedTenants, succeeded, Session } from "../tenants";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";

/**
 * The Local file storage driver (src/common/libs/FileStorage/FileStorage.php): files are uploaded through the
 * server (api/s3files/appUploader.php), kept in a folder (FILES_LOCAL_PATH), and served by api/file/local.php from
 * signed links that bCMS::s3URL hands out. No S3 is configured in the tests, so this is the only driver whose files
 * can actually be uploaded and read back.
 */

/** A 1x1 PNG */
const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==", "base64");
/** Seeded by e2e/setup/seed.php */
const JWT_KEY = "e2eTestJwtKey000".repeat(4);
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];

let folder: string;

test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-files-"));
  const values = { FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder };
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
});

test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("UPDATE users SET users_thumbnail = NULL WHERE users_thumbnail IN (SELECT s3files_id FROM s3files WHERE s3files_storage = 'Local')");
  dbQuery("UPDATE instances SET instances_logo = NULL WHERE instances_logo IN (SELECT s3files_id FROM s3files WHERE s3files_storage = 'Local')");
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
});

type Upload = { name: string; mimeType: string; buffer: Buffer };
async function upload(session: Session, fields: Record<string, string | number>, file: Upload = { name: "Rider.png", mimeType: "image/png", buffer: PNG }) {
  const multipart: Record<string, string | Upload> = { file };
  for (const [key, value] of Object.entries(fields)) multipart[key] = String(value);
  const response = await session.request.post("/api/s3files/appUploader.php", { multipart });
  const body = await response.text();
  let json: any;
  try {
    json = JSON.parse(body);
  } catch {
    // die("404") and friends return plain text
  }
  return { status: response.status(), body, json };
}

type FileRow = { s3files_id: number; storageLocations_id: number | null; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_storage: string; s3files_meta_size: number; s3files_name: string; s3files_original_name: string; instances_id: number };
function fileRow(id: number) {
  return dbQuery<FileRow>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
}
const onDisk = (file: FileRow) => path.join(folder, file.s3files_path, `${file.s3files_filename}.${file.s3files_extension}`);

/** A link to the file as api/file/local.php would accept it, signed the way LocalFileStorage::signature does */
function signedLink(id: number, expires: number, download = 0) {
  const key = createHash("sha256").update(`AdamRMS local file storage|${JWT_KEY}`).digest("hex");
  const signature = createHmac("sha256", key).update(`${id}|${expires}|${download}`).digest("hex");
  return `/api/file/local.php?f=${id}&expires=${expires}&d=${download}&signature=${signature}`;
}

async function linkFor(session: Session, id: number, extra: Record<string, string | number> = {}) {
  const response = await session.api("/api/file/index.php", { f: id, ...extra });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.url as string;
}

async function anonymously<T>(playwright: { request: { newContext: (options: { baseURL: string }) => Promise<APIRequestContext> } }, run: (request: APIRequestContext) => Promise<T>) {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    return await run(request);
  } finally {
    await request.dispose();
  }
}

test.describe("Local file storage", () => {
  test("an upload is stored in the folder and served from a signed link", async ({ playwright, asA, tenants: { a } }) => {
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE", public: 0 });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    const file = fileRow(uploaded.json.response.id);
    expect(file).toMatchObject({
      s3files_storage: "Local", storageLocations_id: 2, s3files_path: "uploads/ASSET-TYPE-FILE", s3files_extension: "png", s3files_meta_size: PNG.length,
      s3files_name: "Rider", s3files_original_name: "Rider.png", instances_id: a.instanceId,
    });
    expect(fs.readFileSync(onDisk(file)).equals(PNG)).toBe(true);

    const link = await linkFor(asA, file.s3files_id);
    expect(link.startsWith(`${BASE_URL}/api/file/local.php?`)).toBe(true);
    await anonymously(playwright, async (request) => {
      const response = await request.get(link);
      expect(response.status()).toBe(200);
      expect((await response.body()).equals(PNG)).toBe(true);
      expect(response.headers()).toMatchObject({
        "content-type": "image/png",
        "content-disposition": 'inline; filename="Rider.png"',
        "x-content-type-options": "nosniff",
      });

      // d forces a download
      const download = await request.get(await linkFor(asA, file.s3files_id, { d: 1 }));
      expect(download.headers()["content-disposition"]).toBe('attachment; filename="Rider.png"');

      // A byte range, which browsers ask for to play audio and video
      const range = await request.get(link, { headers: { Range: "bytes=0-9" } });
      expect(range.status()).toBe(206);
      expect(range.headers()["content-range"]).toBe(`bytes 0-9/${PNG.length}`);
      expect((await range.body()).equals(PNG.subarray(0, 10))).toBe(true);
      const unsatisfiable = await request.get(link, { headers: { Range: `bytes=${PNG.length}-` } });
      expect(unsatisfiable.status()).toBe(416);
    });

    // r redirects to the link, as the s3URL Twig filter uses for <img> tags
    const redirect = await asA.request.get(`/api/file/index.php?r&f=${file.s3files_id}`, { maxRedirects: 0 });
    expect(redirect.headers()["location"]).toContain("/api/file/local.php?");
  });

  test("links can't be forged, altered or used after they expire or the file is deleted", async ({ playwright, asA, tenants: { a } }) => {
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Secret.png", typename: "ASSET-TYPE-FILE", public: 0 });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    const id = uploaded.json.response.id as number;
    const link = await linkFor(asA, id);
    const params = new URL(link).searchParams;
    const expires = Number(params.get("expires"));
    expect(expires).toBeGreaterThan(Date.now() / 1000);

    await anonymously(playwright, async (request) => {
      expect((await request.get(link)).status()).toBe(200);
      // The link's own expiry and signature, but another file
      expect((await request.get(link.replace(`f=${id}`, `f=${a.fileId}`))).status()).toBe(403);
      // A longer life than it was signed for
      expect((await request.get(link.replace(`expires=${expires}`, `expires=${expires + 3600}`))).status()).toBe(403);
      // A download it wasn't signed for
      expect((await request.get(link.replace("d=0", "d=1"))).status()).toBe(403);
      expect((await request.get(`/api/file/local.php?f=${id}&expires=${expires}&d=0&signature=${"0".repeat(64)}`)).status()).toBe(403);
      expect((await request.get(`/api/file/local.php?f=${id}`)).status()).toBe(404);
      // Correctly signed, but expired
      expect((await request.get(signedLink(id, Math.floor(Date.now() / 1000) - 60))).status()).toBe(403);
      // Correctly signed, but for a file that isn't stored locally (the seeded file is an S3 row)
      expect((await request.get(signedLink(a.fileId, Math.floor(Date.now() / 1000) + 60))).status()).toBe(404);

      const deleted = await asA.api("/api/file/delete.php", { s3files_id: id });
      expect(succeeded(deleted), deleted.body.slice(0, 500)).toBe(true);
      expect((await request.get(link)).status()).toBe(404);
    });
  });

  test("uploads can't go to another business's records or outside the folder", async ({ asA, tenants: { a, b } }) => {
    const before = dbQuery("SELECT s3files_id FROM s3files WHERE s3files_storage = 'Local'").length;
    const other = await upload(asA, { typeid: 3, subtype: b.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE", public: 0 });
    expect(succeeded(other), other.body.slice(0, 500)).toBe(false);
    expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_storage = 'Local'")).toHaveLength(before);

    // The folder and name it's kept under are made by the server, whatever the request says
    const steered = await upload(
      asA,
      { typeid: 3, subtype: a.assetTypeId, filename: "../../evil.php", typename: "../../../outside" },
      { name: "../../evil.php", mimeType: "text/plain", buffer: Buffer.from("<?php echo 'ran';") },
    );
    expect(succeeded(steered), steered.body.slice(0, 500)).toBe(true);
    const file = fileRow(steered.json.response.id);
    expect(file.s3files_path).toBe("uploads/outside");
    expect(file.s3files_filename).toMatch(/^\d+-\d+$/);
    expect(path.resolve(onDisk(file)).startsWith(folder + path.sep)).toBe(true);
    expect(fs.existsSync(onDisk(file))).toBe(true);

    // It's handed back as a download, never run or shown as a page
    const served = await asA.request.get(await linkFor(asA, file.s3files_id));
    expect(served.status()).toBe(200);
    expect(await served.text()).toBe("<?php echo 'ran';");
    expect(served.headers()["content-type"]).toBe("application/octet-stream");
    expect(served.headers()["content-disposition"]).toMatch(/^attachment;/);
  });

  test("HTML and SVG files can't run scripts on AdamRMS's domain", async ({ asA, tenants: { a } }) => {
    for (const [name, mimeType, disposition] of [["page.html", "text/html", "attachment"], ["drawing.svg", "image/svg+xml", "inline"]]) {
      const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: name, typename: "ASSET-TYPE-FILE" }, { name, mimeType, buffer: Buffer.from("<svg xmlns='http://www.w3.org/2000/svg'><script>alert(1)</script></svg>") });
      expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
      const served = await asA.request.get(await linkFor(asA, uploaded.json.response.id));
      expect(served.headers()["content-type"]).toContain(mimeType); // PHP adds a charset to text types
      expect(served.headers()["content-disposition"]).toMatch(new RegExp(`^${disposition};`));
      expect(served.headers()["content-security-policy"]).toContain("sandbox");
      expect(served.headers()["content-security-policy"]).toContain("default-src 'none'");
    }
  });

  test("uploads straight to S3 are refused while the Local driver is in use", async ({ asA, tenants: { a } }) => {
    for (const endpoint of ["/api/s3files/uploadSuccess.php", "/api/s3files/generateSignatureUppy.php"]) {
      const response = await asA.api(endpoint, { name: "uploads/e2e/e2e-local.pdf", filename: "uploads/e2e/e2e-local.pdf", contentType: "application/pdf", size: 1, typeid: 3, subtype: a.assetTypeId, originalName: "e2e.pdf", public: 0 });
      expect(succeeded(response), `${endpoint}\n${response.body.slice(0, 300)}`).toBe(false);
      expect(response.body).not.toContain("amazonaws");
    }
    expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_filename = 'e2e-local'")).toHaveLength(0);
  });

  test("the browser uploader sends files through the server", async ({ page, tenants }) => {
    const { a } = tenants;
    await cacheCdn(page.context());
    await login(page, a.users.full.email, tenants.password);
    try {
      // The profile picture is in the account page's Profile section, which this address opens
      await page.goto("/user.php#profilepicture", { waitUntil: "domcontentloaded" });
      await page.locator("#profilepicture .uppy-Dashboard-input").first().setInputFiles({ name: "Me.png", mimeType: "image/png", buffer: PNG });
      const uploaded = page.waitForResponse((response) => response.url().includes("/api/s3files/appUploader.php"));
      await page.locator("#profilepicture .uppy-StatusBar-actionBtn--upload").click();
      expect(await (await uploaded).json()).toMatchObject({ result: true });
      // The thumbnail is saved and the page reloads, showing it from local storage
      await expect.poll(() => dbQuery<{ users_thumbnail: number | null }>("SELECT users_thumbnail FROM users WHERE users_userid = ?", [a.users.full.id])[0].users_thumbnail).not.toBeNull();
      const [{ users_thumbnail: thumbnail }] = dbQuery<{ users_thumbnail: number }>("SELECT users_thumbnail FROM users WHERE users_userid = ?", [a.users.full.id]);
      expect(fileRow(thumbnail)).toMatchObject({ s3files_storage: "Local", s3files_meta_type: 9, s3files_original_name: "Me.png" });
      // A different address from the first visit, so this loads the page again rather than only moving to the section
      await page.goto(`/user.php?id=${a.users.full.id}#profilepicture`, { waitUntil: "load" });
      const image = page.locator(`img[src*="f=${thumbnail}"]`).first();
      await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.complete && element.naturalWidth)).toBe(1);
    } finally {
      dbQuery("UPDATE users SET users_thumbnail = NULL WHERE users_userid = ?", [a.users.full.id]);
    }
  });

  test("generated PDFs read the business's logo from the folder", async ({ asA, tenants: { a } }) => {
    const uploaded = await upload(asA, { typeid: 5, subtype: a.instanceId, filename: "Logo.png", typename: "INSTANCE-THUMBNAIL", public: 1 });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    dbQuery("UPDATE instances SET instances_logo = ? WHERE instances_id = ?", [uploaded.json.response.id, a.instanceId]);
    try {
      const page = await asA.page(`/project/projectInvoice.php?id=${a.projectId}&instancelogo=1`);
      const image = page.body.match(/image: "([^"]*)"/)?.[1];
      expect(image, page.body.slice(0, 500)).toBeDefined();
      expect(JSON.parse(`"${image}"`)).toBe(`data: image/png;base64,${PNG.toString("base64")}`);
    } finally {
      dbQuery("UPDATE instances SET instances_logo = NULL WHERE instances_id = ?", [a.instanceId]);
    }
  });

  test("a driver setting that isn't spelt exactly is still used everywhere", async ({ asA, tenants: { a } }) => {
    // Values from environment variables aren't validated, so "local" must mean Local to the uploader, the page and the endpoints alike
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_STORAGE_DRIVER', 'local')");
    try {
      const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE" });
      expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
      expect(fileRow(uploaded.json.response.id).s3files_storage).toBe("Local");
      const profile = await asA.page("/user.php");
      expect(profile.body).toContain("Uppy.XHRUpload");
      expect(profile.body).not.toContain("Uppy.AwsS3");
    } finally {
      dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_STORAGE_DRIVER', 'Local')");
    }
  });

  test("a file is only public when the upload says so", async ({ asA, tenants: { a } }) => {
    for (const [value, expected] of [["false", 0], ["0", 0], ["", 0], ["true", 1], ["1", 1]] as const) {
      const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE", public: value });
      expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
      expect(dbQuery<{ s3files_meta_public: number }>("SELECT s3files_meta_public FROM s3files WHERE s3files_id = ?", [uploaded.json.response.id])[0].s3files_meta_public, `public=${value}`).toBe(expected);
    }
  });

  test("a storage folder that isn't an absolute path is refused", async ({ asA, tenants: { a } }) => {
    // One from an environment variable isn't validated, and a relative one would mean a different folder to each script
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_LOCAL_PATH', 'relative-e2e-storage')");
    try {
      const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE" });
      expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(false);
      expect(uploaded.json?.error?.message).toBe("Could not store the file");
      expect(fs.existsSync(path.resolve(__dirname, "../../src/api/s3files/relative-e2e-storage"))).toBe(false);
    } finally {
      dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_LOCAL_PATH', ?)", [folder]);
    }
  });

  test("the storage folder setting accepts absolute paths only", () => {
    const verify = (value: string) => JSON.parse(execFileSync(PHP_BINARY, ["-r", `require "src/common/libs/Config/configStructureArray.php"; echo json_encode($configStructureArray["FILES_LOCAL_PATH"]["form"]["verifyMatch"]($argv[1], []));`, value], { cwd: path.resolve(__dirname, "../.."), encoding: "utf8" }));
    expect(verify(folder + "/")).toEqual({ valid: true, value: folder, error: "" });
    expect(verify("relative-e2e-storage")).toMatchObject({ valid: false, error: "The folder must be an absolute path" });
  });

  test("a file too large for PHP to accept says so", async ({ asA, tenants: { a } }) => {
    // Over post_max_size (8M by default, 64M in the Docker image and the test server) PHP drops the whole request body, fields and all
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Big.bin", typename: "ASSET-TYPE-FILE" }, { name: "Big.bin", mimeType: "application/octet-stream", buffer: Buffer.alloc(65 * 1024 * 1024) });
    expect(uploaded.json?.result, uploaded.body.slice(0, 500)).toBe(false);
    expect(uploaded.json.error.message).toBe("The file is too large to upload");
  });

  test("files are cached only briefly, however long the link lasts", async ({ asA, tenants: { a } }) => {
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE" });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    const served = await asA.request.get(await linkFor(asA, uploaded.json.response.id, { e: "+1 day" }));
    expect(served.status()).toBe(200);
    const maxAge = Number(served.headers()["cache-control"].match(/max-age=(\d+)/)?.[1]);
    expect(maxAge).toBeLessThanOrEqual(300);
  });

  test("bin/file-storage.php reports, checks and purges locally stored files", async ({ asA, tenants: { a } }) => {
    const cli = (...args: string[]) => {
      try {
        return { status: 0, output: execFileSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" }) };
      } catch (error: any) {
        return { status: error.status as number, output: `${error.stdout}${error.stderr}` };
      }
    };
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Old.png", typename: "ASSET-TYPE-FILE" });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    const file = fileRow(uploaded.json.response.id);

    const status = cli("status");
    expect(status.status, status.output).toBe(0);
    expect(status.output).toContain("New uploads go to:     Local");
    expect(status.output).toContain(`${folder} (writable)`);
    expect(status.output).toMatch(/Local: [1-9]\d* files/);

    expect(cli("verify", "--driver=Local")).toMatchObject({ status: 0 });
    fs.renameSync(onDisk(file), `${onDisk(file)}.moved`);
    const missing = cli("verify", "--driver=Local");
    expect(missing.status, missing.output).toBe(1);
    expect(missing.output).toContain(`Missing: file ${file.s3files_id} (Local: ${file.s3files_path}/${file.s3files_filename}.png)`);
    fs.renameSync(`${onDisk(file)}.moved`, onDisk(file));

    // S3 files are listed for a move without contacting S3
    const dryRun = cli("migrate", "--to=Local", "--dry-run");
    expect(dryRun.status, dryRun.output).toBe(0);
    expect(dryRun.output).toContain(`Would move file ${a.fileId}: e2e/e2e-tenant-a-file.pdf`);
    expect(fileRow(a.fileId).s3files_storage).toBe("S3");

    // Deleted 40 days ago: removed by a 30 day purge, but not a 60 day one, and not by a dry run
    dbQuery("UPDATE s3files SET s3files_meta_deleteOn = NOW() - INTERVAL 40 DAY WHERE s3files_id = ?", [file.s3files_id]);
    expect(cli("purge", "--days=60").output).not.toContain(`file ${file.s3files_id}:`);
    expect(cli("purge", "--dry-run").output).toContain(`Would remove file ${file.s3files_id}:`);
    expect(fs.existsSync(onDisk(file))).toBe(true);
    const purge = cli("purge");
    expect(purge.status, purge.output).toBe(0);
    expect(purge.output).toContain(`Removed file ${file.s3files_id}:`);
    expect(fs.existsSync(onDisk(file))).toBe(false);
    expect(dbQuery("SELECT s3files_meta_physicallyStored FROM s3files WHERE s3files_id = ?", [file.s3files_id])).toEqual([{ s3files_meta_physicallyStored: 0 }]);

    expect(cli("migrate").status).toBe(2);
    expect(cli("migrate", "--to=FTP").status).toBe(2);
  });
});

/**
 * Moving files between the drivers from the server admin (server/fileStorage.php, api/server/fileStorageMove.php).
 * The bucket is e2e/setup/fakeS3.php, which Playwright starts.
 */
test.describe("Moving files between S3 and local storage", () => {
  const S3_KEYS = ["AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];
  const BUCKET = "e2e-storage-bucket";
  /** What the bucket holds under a key, or null */
  const bucketHolds = async (key: string) => {
    const response = await fetch(`${FAKE_S3_URL}/${BUCKET}/${key}`);
    return response.status === 200 ? Buffer.from(await response.arrayBuffer()) : null;
  };
  let admin: Session;

  test.beforeAll(async ({ playwright }) => {
    const values = [["AWS_S3_BUCKET", BUCKET], ["AWS_S3_KEY", "e2e"], ["AWS_S3_SECRET", "e2e"], ["AWS_S3_SERVER_ENDPOINT", FAKE_S3_URL], ["AWS_S3_BROWSER_ENDPOINT", FAKE_S3_URL], ["AWS_S3_ENDPOINT_PATHSTYLE", "Enabled"], ["AWS_S3_REGION", "us-east-1"]];
    for (const [key, value] of values) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
    admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
    await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
  });

  test.afterAll(() => {
    dbQuery(`DELETE FROM config WHERE config_key IN (${S3_KEYS.map(() => "?").join(",")})`, S3_KEYS);
  });

  const keyOf = (file: FileRow) => `${file.s3files_path}/${file.s3files_filename}.${file.s3files_extension}`;
  /** Calls the endpoint until nothing remains, as the page does */
  async function moveAll(to: string, deleteSource = 0) {
    const total = { moved: 0, failed: [] as { id: number; reason: string }[] };
    for (let after = 0, remaining = 1; remaining > 0; ) {
      const response = await admin.api("/api/server/fileStorageMove.php", { to, deleteSource, after });
      expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
      ({ after, remaining } = response.json.response);
      total.moved += response.json.response.moved;
      total.failed.push(...response.json.response.failed);
    }
    return total;
  }

  test("only a server admin can move files, and only between drivers that are set up", async ({ asA, tenants: { a } }) => {
    const refused = await asA.api("/api/server/fileStorageMove.php", { to: "S3" });
    expect(refused.json?.error?.code, refused.body.slice(0, 300)).toBe("AUTH-ERROR");
    expect((await admin.api("/api/server/fileStorageMove.php", { to: "FTP" })).json?.error?.code).toBe("PARAM-ERROR");

    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('AWS_S3_BUCKET', '')");
    try {
      const notSetUp = await admin.api("/api/server/fileStorageMove.php", { to: "Local" });
      expect(notSetUp.json?.error, notSetUp.body.slice(0, 300)).toEqual({ code: "STATUS-ERROR", message: "The S3 bucket's details haven't been filled in" });
      const page = await admin.page("/server/fileStorage.php");
      expect(page.body).toMatch(/class="[^"]*storageProblem"[^\n]*details haven(&#039;|&#39;|')t been filled in/);
      expect(page.body).toContain('id="moveUnavailable"');
    } finally {
      dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('AWS_S3_BUCKET', 'e2e-storage-bucket')");
    }
    expect(fileRow(a.fileId).s3files_storage, "nothing was moved").toBe("S3");
  });

  test("files move to the bucket, keeping the originals, and back again from the page, deleting them", async ({ page, asA, tenants: { a } }) => {
    const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "ASSET-TYPE-FILE" });
    expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
    const id = uploaded.json.response.id as number;
    const file = fileRow(id);
    const local = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE s3files_storage = 'Local' AND s3files_meta_physicallyStored = 1")[0].n;

    // To the bucket: every local file that's still on disk goes, and the originals stay
    const toBucket = await moveAll("S3");
    expect(toBucket.moved).toBeGreaterThanOrEqual(1);
    expect(toBucket.moved + toBucket.failed.length).toBe(local);
    expect(fileRow(id).s3files_storage).toBe("S3");
    expect((await bucketHolds(keyOf(file)))?.equals(PNG)).toBe(true);
    expect(fs.existsSync(onDisk(file))).toBe(true);
    expect(dbQuery("SELECT auditLog_actionData FROM auditLog WHERE auditLog_actionType = 'MOVE-FILES' ORDER BY auditLog_id DESC LIMIT 1")[0]).toEqual({ auditLog_actionData: `${toBucket.moved} files moved from Local to S3` });
    // It's now read from the bucket: the link is a signed one to it
    expect(await linkFor(asA, id)).toContain(`/e2e-storage-bucket/${keyOf(file)}?`);

    // And back, from the page. The seeded files were never in the bucket, so they can't be moved and stay as they are
    fs.rmSync(onDisk(file));
    await cacheCdn(page.context());
    await login(page, TEST_USER.email, TEST_USER.password);
    await page.goto("/server/fileStorage.php", { waitUntil: "domcontentloaded" });
    await expect(page.locator('.storageDriver[data-driver="Local"] .badge')).toHaveText("New uploads");
    const inBucket = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE (s3files_storage = 'S3' OR s3files_storage IS NULL) AND s3files_meta_physicallyStored = 1")[0].n;
    await expect(page.locator('.storageDriver[data-driver="S3"] .storageFiles')).toHaveText(String(inBucket));
    await page.locator("label[for=moveDeleteSource]").click();
    await page.locator('.moveFiles[data-to="Local"]').click();
    await page.locator(".bootbox .btn-danger").click();
    await expect(page.locator("#moveSummary")).toContainText(`${toBucket.moved} files moved to the local folder`.replace(/^1 files/, "1 file"), { timeout: 60_000 });
    await expect(page.locator("#moveFailures li").filter({ hasText: `(file ${a.fileId}): Couldn't be read from S3` })).toHaveCount(1);

    expect(fileRow(id).s3files_storage).toBe("Local");
    expect(fs.readFileSync(onDisk(file)).equals(PNG)).toBe(true);
    expect(await bucketHolds(keyOf(file)), "the original was deleted from the bucket").toBeNull();
    expect(fileRow(a.fileId).s3files_storage).toBe("S3");
  });

  /**
   * The rules that send some new files to the other driver (FileStorage::forUpload), saved from the page. New uploads
   * go to the local folder here, and the bucket is reached straight from browsers (FILES_TRANSFER_MODE = Direct).
   */
  test.describe("storage rules", () => {
    const RULE_KEYS = ["FILES_STORAGE_KINDS", "FILES_STORAGE_LARGE_MB", "FILES_STORAGE_LARGE_DRIVER"];
    const TEXT = { name: "Note.txt", mimeType: "text/plain", buffer: Buffer.from("small") }; // 5 bytes, where the picture is 68
    /** A size between the two files', in megabytes */
    const BETWEEN = String(50 / 1048576);
    let asB: Session;

    test.beforeAll(async ({ playwright, tenants }) => {
      asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), tenants.b.users.full.email, tenants.password);
    });
    const clearRules = () => {
      dbQuery(`DELETE FROM config WHERE config_key IN (${RULE_KEYS.map(() => "?").join(",")})`, RULE_KEYS);
      dbQuery("UPDATE instances SET instances_storageDriver = NULL, instances_storageLocation = NULL");
    };
    test.afterEach(clearRules);

    /** Saves rules as the page's form does. Anything not given is as the form shows it with no rules */
    async function saveRules(session: Session, rules: { kinds?: Record<number, string>; businesses?: Record<number, string>; largeMb?: string; largeDriver?: string }) {
      const form: Record<string, string> = { savingStorageRules: "true", FILES_STORAGE_LARGE_MB: rules.largeMb ?? "0", FILES_STORAGE_LARGE_DRIVER: rules.largeDriver ?? "S3" };
      for (const [kind, driver] of Object.entries(rules.kinds ?? {})) form[`kind[${kind}]`] = driver;
      for (const [business, driver] of Object.entries(rules.businesses ?? {})) form[`business[${business}]`] = driver;
      const response = await session.request.post("/server/fileStorage.php", { form, maxRedirects: 0 });
      return { status: response.status(), location: response.headers()["location"], body: await response.text() };
    }
    const storedIn = async (session: Session, fields: Record<string, string | number>, file?: Upload) => {
      const uploaded = await upload(session, { filename: file?.name ?? "Rider.png", typename: "E2E-RULES", ...fields }, file);
      expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
      const row = fileRow(uploaded.json.response.id);
      // It is really there, not only recorded as being there
      expect(row.s3files_storage === "S3" ? (await bucketHolds(keyOf(row))) !== null : fs.existsSync(onDisk(row)), `file ${row.s3files_id} is in ${row.s3files_storage}`).toBe(true);
      return row.s3files_storage;
    };

    test("a business's rule comes first, then the file's kind, then its size, then the storage driver", async ({ tenants: { a, b }, asA }) => {
      const saved = await saveRules(admin, { kinds: { 3: "Local", 14: "S3" }, businesses: { [b.instanceId]: "S3" }, largeMb: BETWEEN, largeDriver: "S3" });
      expect(saved, saved.body.slice(0, 300)).toMatchObject({ status: 302, location: `${BASE_URL}/server/fileStorage.php?saved` });
      expect(dbQuery("SELECT instances_storageDriver d FROM instances WHERE instances_id IN (?, ?) ORDER BY instances_id", [a.instanceId, b.instanceId]).map((row: any) => row.d).sort()).toEqual(["S3", null].sort());

      // Its kind is kept locally, whatever its size
      expect(await storedIn(asA, { typeid: 3, subtype: a.assetTypeId })).toBe("Local");
      // No rule for its kind: the large one goes to the bucket, and the small one where everything else does
      expect(await storedIn(asA, { typeid: 7, subtype: a.projectId })).toBe("S3");
      expect(await storedIn(asA, { typeid: 7, subtype: a.projectId }, TEXT)).toBe("Local");
      // The other business's files all go to the bucket, even of a kind that is kept locally
      expect(await storedIn(asB, { typeid: 3, subtype: b.assetTypeId }, TEXT)).toBe("S3");

      // The page shows the rules as saved, and how many stored files they would now put elsewhere
      const page = await admin.page("/server/fileStorage.php?saved");
      expect(page.body).toContain('id="rulesSaved"');
      const selected = (id: string) => page.body.slice(page.body.indexOf(`id="${id}"`)).match(/<option value="([^"]*)" selected/)?.[1];
      expect(selected("rule-kind-3")).toBe("Local");
      expect(selected("rule-kind-14")).toBe("S3");
      expect(selected(`rule-business-${b.instanceId}`)).toBe("S3");
      expect(selected("rule-large-driver")).toBe("S3");
      expect(page.body).toMatch(/id="moveMisplaced">\s*[1-9]\d* stored files? (is|are) somewhere other than the rules/);
    });

    test("rules are saved by server admins only, and can't send files to a place that isn't set up", async ({ asA, tenants: { a } }) => {
      await saveRules(asA, { kinds: { 3: "S3" }, businesses: { [a.instanceId]: "S3" } });
      expect(dbQuery("SELECT config_value FROM config WHERE config_key = 'FILES_STORAGE_KINDS'")).toHaveLength(0);
      expect(dbQuery("SELECT instances_storageDriver d FROM instances WHERE instances_id = ?", [a.instanceId])).toEqual([{ d: null }]);

      dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('AWS_S3_BUCKET', '')");
      try {
        const refused = await saveRules(admin, { kinds: { 3: "S3" } });
        expect(refused.status).toBe(200);
        expect(refused.body).toContain('id="rulesError"');
        expect(dbQuery("SELECT config_value FROM config WHERE config_key = 'FILES_STORAGE_KINDS'")).toHaveLength(0);
      } finally {
        dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('AWS_S3_BUCKET', 'e2e-storage-bucket')");
      }
      const invalid = await saveRules(admin, { largeMb: "-4" });
      expect(invalid.body).toContain('id="rulesError"');
      expect(await storedIn(asA, { typeid: 3, subtype: a.assetTypeId })).toBe("Local");
    });

    test("a browser is told where to send each file, and a file sent to the wrong place for its size is moved", async ({ asA, playwright, tenants }) => {
      const { a } = tenants;
      expect((await saveRules(admin, { largeMb: BETWEEN, largeDriver: "S3" })).status).toBe(302);
      const ask = async (size: number, name = "uploads/E2E-RULES/x.png") => (await asA.request.post("/api/s3files/generateSignatureUppy.php", { data: { filename: name, contentType: "image/png", typeid: 7, size } })).json();
      const record = (key: string) => asA.api("/api/s3files/uploadSuccess.php", { name: key, public: 0, typeid: 7, subtype: a.projectId, originalName: "Rider.png" });

      // Large: a signed request to the bucket, as before
      const large = await ask(PNG.length);
      expect(large).toMatchObject({ method: "PUT" });
      expect(large.url).toContain(`/e2e-storage-bucket/${large.key}?`);
      expect((await asA.request.put(large.url, { data: PNG, headers: { "content-type": "image/png" } })).status()).toBe(200);
      const inBucket = await record(large.key);
      expect(succeeded(inBucket), inBucket.body.slice(0, 300)).toBe(true);
      expect(fileRow(inBucket.json.response.id)).toMatchObject({ s3files_storage: "S3", s3files_meta_size: PNG.length });

      // Small: a form to post to this server, which keeps it in the folder under the key it gave
      const small = await ask(TEXT.buffer.length, "uploads/E2E-RULES/x.txt");
      expect(small).toMatchObject({ method: "POST", url: `${BASE_URL}/api/s3files/localUpload.php`, fields: { key: small.key } });
      expect(JSON.stringify(small)).not.toContain("e2e-storage-bucket");
      // Only the user it was given to can use the key, and only once
      await anonymously(playwright, async (request) => {
        await newSession(request, a.users.limited.email, tenants.password);
        expect((await request.post("/api/s3files/localUpload.php", { multipart: { key: small.key, file: TEXT } })).status()).toBe(403);
      });
      expect((await asA.request.post("/api/s3files/localUpload.php", { multipart: { key: "uploads/E2E-RULES/made-up.txt", file: TEXT } })).status()).toBe(403);
      expect((await asA.request.post("/api/s3files/localUpload.php", { multipart: { key: large.key, file: TEXT } })).status(), "a key that was for the bucket").toBe(403);
      expect((await asA.request.post("/api/s3files/localUpload.php", { multipart: { key: small.key, file: TEXT } })).status()).toBe(200);
      expect((await asA.request.post("/api/s3files/localUpload.php", { multipart: { key: small.key, file: { ...TEXT, buffer: Buffer.from("again") } } })).status()).toBe(403);
      const inFolder = await record(small.key);
      expect(succeeded(inFolder), inFolder.body.slice(0, 300)).toBe(true);
      const row = fileRow(inFolder.json.response.id);
      expect(row).toMatchObject({ s3files_storage: "Local", s3files_meta_size: 5 });
      expect(fs.readFileSync(onDisk(row), "utf8")).toBe("small");

      // Said to be large, so sent to the bucket, but small: it's moved to the folder when it's recorded
      const lied = await ask(1000000, "uploads/E2E-RULES/x.txt");
      expect(lied.method).toBe("PUT");
      await asA.request.put(lied.url, { data: "small", headers: { "content-type": "text/plain" } });
      const moved = await record(lied.key);
      expect(succeeded(moved), moved.body.slice(0, 300)).toBe(true);
      expect(fileRow(moved.json.response.id).s3files_storage).toBe("Local");
      expect(fs.existsSync(onDisk(fileRow(moved.json.response.id)))).toBe(true);
      expect(await bucketHolds(lied.key)).toBeNull();

      // Kinds that never go to the bucket still upload through appUploader.php alone
      expect((await saveRules(admin, { kinds: { 7: "Local" }, largeMb: BETWEEN, largeDriver: "S3" })).status).toBe(302);
      expect((await ask(PNG.length)).result).toBe(false);
    });

    test("the browser uploader sends a file that is kept on the server there, when others of its kind go to the bucket", async ({ page, tenants }) => {
      const { a } = tenants;
      expect((await saveRules(admin, { largeMb: "1", largeDriver: "S3" })).status).toBe(302);
      await cacheCdn(page.context());
      await login(page, a.users.full.email, tenants.password);
      try {
        await page.goto("/user.php#profilepicture", { waitUntil: "domcontentloaded" });
        expect(await page.content()).toContain("Uppy.AwsS3");
        await page.locator("#profilepicture .uppy-Dashboard-input").first().setInputFiles({ name: "Me.png", mimeType: "image/png", buffer: PNG });
        const stored = page.waitForResponse((response) => response.url().includes("/api/s3files/localUpload.php"));
        const recorded = page.waitForResponse((response) => response.url().includes("/api/s3files/uploadSuccess.php"));
        await page.locator("#profilepicture .uppy-StatusBar-actionBtn--upload").click();
        expect((await stored).status()).toBe(200);
        const id = (await (await recorded).json()).response.id as number;
        const row = fileRow(id);
        expect(row).toMatchObject({ s3files_storage: "Local", s3files_meta_type: 9, s3files_original_name: "Me.png", s3files_meta_size: PNG.length });
        expect(fs.readFileSync(onDisk(row)).equals(PNG)).toBe(true);
      } finally {
        dbQuery("UPDATE users SET users_thumbnail = NULL WHERE users_userid = ?", [a.users.full.id]);
      }
    });

    test("files of a business, a kind or a size can be moved on their own, and all can be moved to match the rules", async ({ asA, tenants: { a, b } }) => {
      const mine = { png: 0, text: 0, other: 0 };
      const add = async (session: Session, fields: Record<string, string | number>, file?: Upload) => {
        const uploaded = await upload(session, { filename: file?.name ?? "Rider.png", typename: "E2E-MOVE", ...fields }, file);
        expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
        return uploaded.json.response.id as number;
      };
      mine.png = await add(asA, { typeid: 3, subtype: a.assetTypeId });
      mine.text = await add(asA, { typeid: 7, subtype: a.projectId }, TEXT);
      mine.other = await add(asB, { typeid: 3, subtype: b.assetTypeId }, TEXT);
      const where = () => [mine.png, mine.text, mine.other].map((id) => fileRow(id).s3files_storage);
      const move = async (params: Record<string, string | number>) => {
        const total = { moved: 0, remaining: 1, after: 0 };
        while (total.remaining > 0) {
          const response = await admin.api("/api/server/fileStorageMove.php", { ...params, after: total.after });
          expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
          total.moved += response.json.response.moved;
          ({ remaining: total.remaining, after: total.after } = response.json.response);
        }
        return total.moved;
      };
      const preview = async (params: Record<string, string | number>) => (await admin.api("/api/server/fileStorageMove.php", { ...params, preview: 1 })).json.response;

      // A preview counts and moves nothing
      expect(await preview({ to: "S3", business: b.instanceId, kind: 3 })).toMatchObject({ moved: 0, remaining: 1 });
      expect(where()).toEqual(["Local", "Local", "Local"]);
      // One business's files
      expect(await move({ to: "S3", business: b.instanceId })).toBeGreaterThanOrEqual(1);
      expect(where()).toEqual(["Local", "Local", "S3"]);
      // One kind's, of at least a size: the picture, and not the other business's smaller file of the same kind
      await move({ to: "Local", business: b.instanceId, deleteSource: 1 });
      expect(await preview({ to: "S3", kind: 3, minSize: BETWEEN })).toMatchObject({ remaining: expect.any(Number) });
      await move({ to: "S3", kind: 3, minSize: BETWEEN });
      expect(where()).toEqual(["S3", "Local", "Local"]);
      // Smaller than a size, of one business
      await move({ to: "S3", business: a.instanceId, maxSize: BETWEEN });
      expect(where()).toEqual(["S3", "S3", "Local"]);
      for (const bad of [{ to: "S3", business: "1 OR 1=1" }, { to: "S3", minSize: "lots" }, { to: "everywhere" }]) {
        expect((await admin.api("/api/server/fileStorageMove.php", bad)).json?.error?.code, JSON.stringify(bad)).toBe("PARAM-ERROR");
      }

      // With the rules: the other business's files belong in the bucket, and everything else in the folder
      expect((await saveRules(admin, { businesses: { [b.instanceId]: "S3" } })).status).toBe(302);
      await move({ to: "rules", deleteSource: 1 });
      expect(where()).toEqual(["Local", "Local", "S3"]);
      expect(fs.existsSync(onDisk(fileRow(mine.png)))).toBe(true);
      expect(await bucketHolds(keyOf(fileRow(mine.png))), "the original was deleted from the bucket").toBeNull();
      expect(await bucketHolds(keyOf(fileRow(mine.other)))).not.toBeNull();
      // Nothing that could be moved is left out of place: only the seeded files, which were never in the bucket
      const left = await preview({ to: "rules" });
      expect(left.remaining).toBe(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE s3files_storage = 'S3' AND s3files_meta_physicallyStored = 1 AND instances_id <> ?", [b.instanceId])[0].n);

      // Put back, so the files left for other tests are all in the folder again
      clearRules();
      await move({ to: "Local", business: b.instanceId, kind: 3, maxSize: BETWEEN, deleteSource: 1 });
    });

    /** A storage location besides the built-in two (storageLocations): another bucket, with settings of its own */
    test.describe("with a second bucket", () => {
      const SECOND = "e2e-second-bucket";
      const secondHolds = async (key: string) => {
        const response = await fetch(`${FAKE_S3_URL}/${SECOND}/${key}`);
        return response.status === 200 ? Buffer.from(await response.arrayBuffer()) : null;
      };
      let second: number;
      const setSecond = (values: Record<string, string | number | null>) => dbQuery(`UPDATE storageLocations SET ${Object.keys(values).map((column) => `storageLocations_${column} = ?`).join(", ")} WHERE storageLocations_id = ?`, [...Object.values(values), second]);
      const setConfig = (key: string, value: string) => dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
      const settings = { bucket: SECOND, key: "e2e-second", secret: "e2e-second", region: "us-east-1", serverEndpoint: FAKE_S3_URL, browserEndpoint: FAKE_S3_URL, pathStyle: "Enabled" };

      test.beforeEach(() => {
        dbQuery("INSERT INTO storageLocations (storageLocations_name, storageLocations_type, storageLocations_settings) VALUES ('E2E archive', 'S3', ?)", [JSON.stringify(settings)]);
        second = dbQuery<{ id: number }>("SELECT MAX(storageLocations_id) id FROM storageLocations")[0].id;
      });
      test.afterEach(() => {
        dbQuery("DELETE FROM s3files WHERE storageLocations_id = ?", [second]);
        dbQuery("DELETE FROM storageLocations WHERE storageLocations_id = ?", [second]);
        dbQuery("DELETE FROM config WHERE config_key = 'CSP_ENABLED'");
        setConfig("FILES_STORAGE_DRIVER", "Local");
      });

      test("a rule sends files there, however they are uploaded, and they are read back and moved", async ({ asA, tenants: { a } }) => {
        expect((await saveRules(admin, { kinds: { 3: String(second) } })).status).toBe(302);
        const page = await admin.page("/server/fileStorage.php");
        expect(page.body.slice(page.body.indexOf('id="rule-kind-3"')).match(/<option value="([^"]*)" selected/)?.[1]).toBe(String(second));
        const fields = { typeid: 3, subtype: a.assetTypeId };

        // Through the app's uploader, and read straight from the second bucket
        const uploaded = await upload(asA, { ...fields, filename: "Rider.png", typename: "E2E-SECOND" });
        expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
        const file = fileRow(uploaded.json.response.id);
        expect(file).toMatchObject({ storageLocations_id: second, s3files_storage: "S3" });
        expect((await secondHolds(keyOf(file)))?.equals(PNG)).toBe(true);
        expect(await bucketHolds(keyOf(file))).toBeNull();
        const link = await linkFor(asA, file.s3files_id);
        expect(link).toContain(`/${SECOND}/${keyOf(file)}?`);
        expect((await (await asA.request.get(link)).body()).equals(PNG)).toBe(true);
        expect((await (await asA.request.get(`/api/file/original.php?s3files_id=${file.s3files_id}`)).body()).equals(PNG)).toBe(true);
        expect((await asA.api("/api/file/dimensions.php", { "s3files_ids[]": file.s3files_id })).json?.response?.dimensions).toEqual({ [file.s3files_id]: { width: 1, height: 1 } });

        // Straight from the browser
        const ask = async (size: number) => (await asA.request.post("/api/s3files/generateSignatureUppy.php", { data: { filename: "uploads/E2E-SECOND/x.png", contentType: "image/png", typeid: 3, size } })).json();
        const record = async (key: string) => {
          const recorded = await asA.api("/api/s3files/uploadSuccess.php", { ...fields, name: key, public: 0, originalName: "Rider.png" });
          expect(succeeded(recorded), recorded.body.slice(0, 300)).toBe(true);
          return fileRow(recorded.json.response.id);
        };
        const direct = await ask(PNG.length);
        expect(direct.url).toContain(`/${SECOND}/${direct.key}?`);
        expect((await asA.request.put(direct.url, { data: PNG, headers: { "content-type": "image/png" } })).status()).toBe(200);
        expect((await record(direct.key)).storageLocations_id).toBe(second);

        // With its own delivery and upload method, though the server's configuration is Direct
        setSecond({ delivery: "server", upload: "server" });
        const throughServer = await asA.upload("/api/s3files/upload.php", { typeid: "3", subtype: String(a.assetTypeId), type: "E2E-SECOND", file: { name: "Rider.png", mimeType: "image/png", buffer: PNG } });
        expect(succeeded(throughServer), throughServer.body.slice(0, 300)).toBe(true);
        const served = fileRow(throughServer.json.response.id);
        expect(served.storageLocations_id).toBe(second);
        const stream = await linkFor(asA, served.s3files_id);
        expect(stream).toContain("/api/file/stream.php?");
        expect((await (await asA.request.get(stream)).body()).equals(PNG)).toBe(true);
        // Where only some files of a kind go straight to a bucket, the others are posted to this server for it. The configured location is the second here, by its id
        clearRules();
        setConfig("FILES_STORAGE_DRIVER", String(second));
        // The configuration page offers it though it isn't one of the setting's options, so saving the page keeps it
        const configuration = (await admin.page("/server/config.php")).body;
        expect(configuration.slice(configuration.indexOf('id="config-FILES_STORAGE_DRIVER"')).match(/<option value="([^"]*)" selected/)?.[1]).toBe(String(second));
        expect((await saveRules(admin, { largeMb: "1", largeDriver: "S3" })).status).toBe(302);
        expect((await ask(2 * 1048576)).url).toContain(`/${BUCKET}/`);
        const posted = await ask(PNG.length);
        expect(posted.url).toBe(`${BASE_URL}/api/s3files/localUpload.php`);
        expect((await asA.request.post(posted.url, { multipart: { key: posted.key, file: { name: "x.png", mimeType: "image/png", buffer: PNG } } })).status()).toBe(200);
        expect((await record(posted.key)).storageLocations_id).toBe(second);
        expect((await secondHolds(posted.key))?.equals(PNG)).toBe(true);
        setConfig("FILES_STORAGE_DRIVER", "Local");
        clearRules();

        // To the first bucket, to the folder, and back again
        const move = async (to: string) => {
          for (let after = 0, remaining = 1; remaining > 0; ) {
            const response = await admin.api("/api/server/fileStorageMove.php", { to, business: a.instanceId, kind: 3, deleteSource: 1, after });
            expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
            ({ after, remaining } = response.json.response);
          }
          return fileRow(file.s3files_id);
        };
        expect(await move("S3")).toMatchObject({ storageLocations_id: 1, s3files_storage: "S3" });
        expect((await bucketHolds(keyOf(file)))?.equals(PNG)).toBe(true);
        expect(await secondHolds(keyOf(file)), "the original was deleted from the second bucket").toBeNull();
        expect(await move("Local")).toMatchObject({ storageLocations_id: 2, s3files_storage: "Local" });
        expect(fs.readFileSync(onDisk(file)).equals(PNG)).toBe(true);
        // A link made while the second bucket held a file still works
        expect((await (await asA.request.get(stream)).body()).equals(PNG)).toBe(true);
        expect(await move(String(second))).toMatchObject({ storageLocations_id: second, s3files_storage: "S3" });
        expect(fs.existsSync(onDisk(file))).toBe(false);
        // A second location for the bucket a file is already in: moving it there mustn't delete the only copy
        setSecond({ settings: JSON.stringify({ ...settings, bucket: BUCKET }) });
        await move("Local");
        dbQuery("UPDATE s3files SET storageLocations_id = ?, s3files_storage = 'S3' WHERE s3files_id = ?", [second, file.s3files_id]);
        await fetch(`${FAKE_S3_URL}/${BUCKET}/${keyOf(file)}`, { method: "PUT", body: new Uint8Array(PNG) });
        expect(await move("S3")).toMatchObject({ storageLocations_id: 1 });
        expect((await bucketHolds(keyOf(file)))?.equals(PNG)).toBe(true);
        await move("Local");
      });

      test("a rule for a location that doesn't exist is passed over, and files keep the location they were put in", async ({ request, asA, tenants: { a } }) => {
        const stored = async () => {
          const uploaded = await upload(asA, { typeid: 3, subtype: a.assetTypeId, filename: "Rider.png", typename: "E2E-RULES" });
          expect(succeeded(uploaded), uploaded.body.slice(0, 500)).toBe(true);
          return fileRow(uploaded.json.response.id);
        };
        // Deleting a location stops new files going there, but what it holds is still read from it
        setConfig("FILES_STORAGE_KINDS", JSON.stringify({ 3: second }));
        const kept = await stored();
        expect(kept.storageLocations_id).toBe(second);
        setSecond({ deleted: 1 });
        expect((await stored()).storageLocations_id).toBe(2);
        expect(await linkFor(asA, kept.s3files_id)).toContain(`/${SECOND}/`);

        // Ids there have never been, in every rule: the storage driver decides, and the bucket is the default for that
        setConfig("FILES_STORAGE_KINDS", '{"3":"999999"}');
        setConfig("FILES_STORAGE_LARGE_MB", "0.00001");
        setConfig("FILES_STORAGE_LARGE_DRIVER", "999999");
        dbQuery("UPDATE instances SET instances_storageLocation = 999999 WHERE instances_id = ?", [a.instanceId]);
        expect((await stored()).storageLocations_id).toBe(2);
        setConfig("FILES_STORAGE_DRIVER", "999999");
        const byDefault = await stored();
        expect(byDefault).toMatchObject({ storageLocations_id: 1, s3files_storage: "S3" });
        // The names from before there were locations, spelt any way
        setConfig("FILES_STORAGE_KINDS", '{"3":" local"}');
        const local = await stored();
        expect(local).toMatchObject({ storageLocations_id: 2, s3files_storage: "Local" });

        // The migration made these two, and a file with no location recorded is in the one for its driver
        expect(dbQuery("SELECT storageLocations_id id, storageLocations_type type, storageLocations_builtIn builtIn, storageLocations_settings settings FROM storageLocations WHERE storageLocations_id IN (1, 2) ORDER BY storageLocations_id")).toEqual([
          { id: 1, type: "S3", builtIn: 1, settings: null },
          { id: 2, type: "Local", builtIn: 1, settings: null },
        ]);
        dbQuery("UPDATE s3files SET storageLocations_id = NULL WHERE s3files_id IN (?, ?)", [byDefault.s3files_id, local.s3files_id]);
        expect(await linkFor(asA, byDefault.s3files_id)).toContain(`/${BUCKET}/${keyOf(byDefault)}?`);
        const localLink = await linkFor(asA, local.s3files_id);
        expect(localLink).toContain("/api/file/local.php?");
        expect((await asA.request.get(localLink)).status()).toBe(200);

        // The Content-Security-Policy allows a bucket that browsers reach, and not one that is only reached by the server
        setSecond({ deleted: 0, settings: JSON.stringify({ ...settings, browserEndpoint: "https://second.example" }) });
        setConfig("CSP_ENABLED", "Enabled");
        const policy = async () => (await request.get("/login/")).headers()["content-security-policy"];
        expect(await policy()).toContain(`https://second.example https://${SECOND}.second.example`);
        setSecond({ delivery: "server", upload: "server" });
        expect(await policy()).not.toContain("second.example");
        // Left where other tests expect their files
        await fetch(`${FAKE_S3_URL}/${BUCKET}/${keyOf(byDefault)}`, { method: "DELETE" });
        dbQuery("DELETE FROM s3files WHERE s3files_id = ?", [byDefault.s3files_id]);
      });
    });
  });
});

test.afterAll(() => seedTenants());
