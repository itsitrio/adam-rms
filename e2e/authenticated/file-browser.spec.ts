import { spawnSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/** The Stored files page of the server admin (StoredFiles): what each file belongs to, and what is in a location without a record. */

const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE"];
let admin: Session;
let folder: string;
test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-browser-"));
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin and send them elsewhere
});
test.beforeEach(() => {
  for (const [key, value] of Object.entries({ FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, FILES_TRANSFER_MODE: "Server" })) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("UPDATE users SET users_thumbnail = NULL WHERE users_thumbnail IN (SELECT s3files_id FROM s3files WHERE s3files_path LIKE 'uploads/E2E-BROWSER%')");
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-BROWSER%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
  dbQuery("UPDATE storageLocations SET storageLocations_backup = 0, storageLocations_working = NULL, storageLocations_workedTime = NULL, storageLocations_failedTime = NULL, storageLocations_failure = NULL");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  seedTenants();
});

let made = 0;
/** A file's row, with something in the built-in folder for it */
function file(values: { kind: number; subType?: number | null; business: number | null; name: string; deleted?: boolean; missing?: boolean; user?: number }) {
  const name = `e2ebrowser${++made}`;
  fs.mkdirSync(path.join(folder, "uploads/E2E-BROWSER"), { recursive: true });
  fs.writeFileSync(path.join(folder, `uploads/E2E-BROWSER/${name}.txt`), values.name);
  dbQuery(`INSERT INTO s3files (instances_id, users_userid, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size, s3files_meta_type, s3files_meta_subType, s3files_storage, storageLocations_id, s3files_meta_deleteOn, s3files_missingSince)
    VALUES (?, ?, 'uploads/E2E-BROWSER', ?, ?, 'txt', 'x.txt', 2048, ?, ?, 'Local', 2, ${values.deleted ? "NOW() - INTERVAL 1 DAY" : "NULL"}, ${values.missing ? "NOW()" : "NULL"})`, [values.business, values.user ?? null, values.name, name, values.kind, values.subType ?? null]);
  return dbQuery<{ id: number }>("SELECT s3files_id id FROM s3files WHERE s3files_filename = ?", [name])[0].id;
}
/** The page's rows, by the file's id: its status, what it shows, and the page it links to */
async function rows(query: string) {
  const { body, status } = await admin.page(`/server/files.php?${query}`);
  expect(status).toBe(200);
  const found = body.split('<tr data-file="').slice(1).map((part) => {
    const row = part.split("</tr>")[0];
    return [Number(row.split('"')[0]), { status: row.match(/data-status="(\w+)"/)![1], text: row.slice(row.indexOf(">") + 1).replace(/<[^>]+>/g, " ").replace(/&#0?39;/g, "'").replace(/\s+/g, " ").trim(), link: row.match(/openRecord" href="[^"]*?(\/[a-zA-Z/]+\.php[^"]*)"/)?.[1].replace(/&amp;/g, "&") ?? null }] as const;
  });
  return new Map(found);
}
const ids = async (query: string) => [...(await rows(query)).keys()];
async function saveLocation(params: Params) {
  const response = await admin.api("/api/server/storageLocationSave.php", params);
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return response.json.response.storageLocations_id as number;
}
/** Everything a scan finds, over as many calls as it takes */
async function scan(id: number) {
  const total = { objects: [] as { key: string; size: number; modified: number; usable: boolean }[], looked: 0, copies: 0, recent: 0 };
  let cursor: string | null = "";
  while (cursor !== null) {
    const response = await admin.api("/api/server/storageLocationScan.php", { storageLocations_id: id, cursor });
    expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
    const found = response.json.response;
    total.objects.push(...found.objects);
    for (const count of ["looked", "copies", "recent"] as const) total[count] += found[count];
    cursor = found.cursor;
  }
  return total;
}
/** Runs PHP with the app's storage code, and gives what it printed */
function runPhp(code: string, ...args: string[]) {
  const result = spawnSync(PHP_BINARY, ["-r", `require "vendor/autoload.php"; require "src/common/libs/Config/Config.php"; require "src/common/libs/FileStorage/FileStorage.php"; $DBLIB = new MysqliDb(["host" => getenv("DB_HOSTNAME"), "username" => getenv("DB_USERNAME"), "password" => getenv("DB_PASSWORD"), "db" => getenv("DB_DATABASE"), "port" => getenv("DB_PORT") ?: 3306]); $CONFIGCLASS = new Config; $CONFIG = $CONFIGCLASS->getConfigArray(); ${code}`, ...args], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  return result.stdout + result.stderr;
}
const audits = (type: string) => dbQuery<{ data: string }>("SELECT auditLog_actionData data FROM auditLog WHERE auditLog_actionType = ? ORDER BY auditLog_id DESC LIMIT 5", [type]).map((row) => row.data);

test("each file is shown with what it belongs to, and can be found by where, whose, what and how it is", async ({ tenants: { a, b } }) => {
  const user = dbQuery<{ id: number }>("SELECT users_userid id FROM users WHERE users_email = ?", [TEST_USER.email])[0].id;
  const project = dbQuery<{ id: number; name: string }>("SELECT projects_id id, projects_name name FROM projects WHERE instances_id = ? AND projects_deleted = 0 LIMIT 1", [a.instanceId])[0];
  const files = {
    type: file({ kind: 3, subType: a.assetTypeId, business: a.instanceId, name: "E2EBR type", user }),
    invoice: file({ kind: 20, subType: project.id, business: a.instanceId, name: "E2EBR 100%_invoice" }),
    other: file({ kind: 3, subType: b.assetTypeId, business: b.instanceId, name: "E2EBR other" }),
    gone: file({ kind: 7, subType: 99999999, business: a.instanceId, name: "E2EBR gone", missing: true }),
    unset: file({ kind: 3, business: a.instanceId, name: "E2EBR unset" }),
    unknown: file({ kind: 99, subType: 1, business: a.instanceId, name: "E2EBR unknown" }),
    face: file({ kind: 9, business: null, name: "E2EBR face", user }),
    oldFace: file({ kind: 9, business: null, name: "E2EBR old face", user }),
    deleted: file({ kind: 3, subType: a.assetTypeId, business: a.instanceId, name: "E2EBR deleted", deleted: true }),
  };
  dbQuery("UPDATE users SET users_thumbnail = ? WHERE users_userid = ?", [files.face, user]);
  const all = await rows("q=E2EBR");
  const newestFirst = (...some: number[]) => some.sort((x, y) => y - x);
  expect([...all.keys()]).toEqual(newestFirst(...Object.values(files)));
  expect(Object.fromEntries(Object.entries(files).map(([name, id]) => [name, [all.get(id)!.status, all.get(id)!.link]]))).toEqual({
    type: ["linked", `/asset.php?id=${a.assetTypeId}`], invoice: ["linked", `/project/index.php?id=${project.id}`], other: ["linked", `/asset.php?id=${b.assetTypeId}`],
    gone: ["orphaned", null], unset: ["orphaned", null], unknown: ["orphaned", null], face: ["linked", `/user.php?id=${user}`], oldFace: ["orphaned", null], deleted: ["deleted", `/asset.php?id=${a.assetTypeId}`],
  });
  expect(all.get(files.invoice)!.text).toContain("Invoices, 2");
  expect(all.get(files.invoice)!.text).toContain(`Invoice of ${project.name}`);
  expect(all.get(files.gone)!.text).toContain("Not in use Missing");

  // The filters agree with what each row says
  expect(await ids("q=E2EBR&status=linked")).toEqual(newestFirst(files.type, files.invoice, files.other, files.face));
  expect(await ids("q=E2EBR&status=orphaned")).toEqual(newestFirst(files.gone, files.unset, files.unknown, files.oldFace));
  expect(await ids("q=E2EBR&status=deleted")).toEqual([files.deleted]);
  expect(await ids("q=E2EBR&status=missing")).toEqual([files.gone]);
  expect(await ids(`q=E2EBR&business=${b.instanceId}`)).toEqual([files.other]);
  expect(await ids("q=E2EBR&business=0")).toEqual(newestFirst(files.face, files.oldFace));
  expect(await ids("q=E2EBR&kind=20&location=2")).toEqual([files.invoice]);
  expect(await ids("q=E2EBR&location=1")).toEqual([]);
  expect(await ids("q=100%25_inv")).toEqual([files.invoice]);
  expect(await ids("q=E2EBR%25type")).toEqual([]);
  expect(await ids("q[]=x&kind[]=3&page[]=1&status=nonsense&location=x")).toContain(files.deleted);
  expect(await ids("q=E2EBR&page=999")).toEqual([]);

  // Opening one is a new way to a file, so it is only for server admins, and recorded
  const open = (session: Session, query: string) => session.request.get(`/api/server/storedFile.php?${query}`, { maxRedirects: 0 });
  const viewed = await open(admin, `s3files_id=${files.other}`);
  expect(viewed.status()).toBe(302);
  expect(await (await fetch(viewed.headers().location)).text()).toBe("E2EBR other");
  expect(audits("VIEW-STORED-FILE")[0]).toBe(`E2EBR other.txt (business ${b.instanceId})`);
  const downloaded = await fetch((await open(admin, `s3files_id=${files.invoice}&download=1`)).headers().location);
  expect(downloaded.headers.get("content-disposition")).toContain("attachment");
  expect(audits("DOWNLOAD-STORED-FILE")[0]).toBe(`E2EBR 100%_invoice.txt (business ${a.instanceId})`);
  for (const query of [`s3files_id=${files.deleted}`, "s3files_id=99999999", "s3files_id[]=1", "s3files_id=1%20OR%201", ""]) {
    const refused = await open(admin, query);
    expect([refused.status(), (await refused.json()).result], query).toEqual([200, false]);
  }
});

test("every kind of file has a record, whose table, columns and page are there", async () => {
  const code = `foreach (FileStorage::KINDS as $kind => $name) if (!isset(FileStorage::RECORDS[$kind])) echo "Add $name to FileStorage::RECORDS. "; foreach (FileStorage::RECORDS as $kind => $record) if (!is_file("src/" . strtok($record["page"], "?"))) echo "There is no " . $record["page"];
    StoredFiles::describe(array_map(fn($kind) => ["s3files_id" => 1, "s3files_meta_type" => $kind, "s3files_meta_subType" => 1, "s3files_meta_deleteOn" => null], array_keys(FileStorage::RECORDS)));`;
  expect(runPhp(code)).toBe("");
});

test("the page and what it uses are for server admins only", async ({ asA, tenants: { a } }) => {
  const id = file({ kind: 3, subType: a.assetTypeId, business: a.instanceId, name: "E2EBR mine" });
  fs.writeFileSync(path.join(folder, "uploads/E2E-BROWSER/stray.txt"), "stray");
  const key = "uploads/E2E-BROWSER/stray.txt";
  expect((await asA.page("/server/files.php?q=E2EBR")).body).not.toContain("storedFiles");
  const opened = await asA.request.get(`/api/server/storedFile.php?s3files_id=${id}`, { maxRedirects: 0 });
  expect([opened.status(), (await opened.json()).error.code], "even a file of their own business").toEqual([200, "AUTH-ERROR"]);
  expect((await (await asA.request.get(`/api/server/storedObject.php?storageLocations_id=2&key=${key}`)).json()).error.code).toBe("AUTH-ERROR");
  expect((await asA.api("/api/server/storedObject.php", { storageLocations_id: 2, key })).json.error.code).toBe("AUTH-ERROR");
  expect((await asA.api("/api/server/storageLocationScan.php", { storageLocations_id: 2 })).json.error.code).toBe("AUTH-ERROR");
  expect(fs.existsSync(path.join(folder, key))).toBe(true);
});

/** Stores objects in a location without giving them rows */
const stray = (id: number, objects: Record<string, string>) =>
  expect(runPhp(`$location = FileStorage::byId((int) $argv[1]); $file = tempnam(sys_get_temp_dir(), "e2e"); foreach (json_decode($argv[2], true) as $key => $contents) { file_put_contents($file, $contents); if (!$location->put($key, $file)) echo $location->failure(); } unlink($file);`, String(id), JSON.stringify(objects))).toBe("");

for (const type of ["a folder", "a bucket"]) {
  test(`what is in ${type} without a record is found by a scan, and can be downloaded and deleted`, async ({ tenants: { a } }) => {
    const place = path.join(folder, "scanned");
    const details: Params = type === "a folder" ? { type: "Local", name: "E2E scanned", path: place }
      : { type: "S3", preset: "other", name: "E2E scanned", bucket: `e2e-scan-${Date.now()}`, key: "e2e", secret: "e2e", serverEndpoint: FAKE_S3_URL, delivery: "server", upload: "server" };
    const id = await saveLocation(details);
    const row = (name: string, extra: Record<string, unknown>) => {
      const file = { instances_id: a.instanceId, s3files_path: "uploads/E2E-BROWSER", s3files_name: name, s3files_filename: name, s3files_extension: "jpg", s3files_original_name: name, s3files_meta_size: 5, s3files_meta_type: 3, storageLocations_id: id, s3files_storage: details.type, ...extra };
      dbQuery(`INSERT INTO s3files (${Object.keys(file).join(",")}) VALUES (${Object.keys(file).map(() => "?").join(",")})`, Object.values(file) as any[]);
    };
    row("known", {});
    row("deleted", { s3files_meta_deleteOn: "2020-01-01 00:00:00" }); // Still stored, so it isn't unlinked
    row("copied", { storageLocations_id: 2, s3files_storage: "Local", s3files_backupLocation: id, s3files_backupTime: "2026-01-01 00:00:00" });
    row("moved", { storageLocations_id: 2, s3files_storage: "Local" });
    const at = (name: string) => `uploads/E2E-BROWSER/${name}`;
    const odd = at(`<img src=x onerror=alert(1)> & "it's".html`);
    const many = Array.from({ length: 12 }, (_, i) => at(`deep/er/${i}.txt`)); // More than the stand-in lists at a time
    stray(id, Object.fromEntries([...["known.jpg", "known.thumb-small.jpg", "deleted.jpg", "copied.jpg", "moved.jpg", "KNOWN.jpg", "stray.jpg", "stray.thumb-small.jpg"].map(at), ...(type === "a folder" ? [] : [odd]), ...many, "uploads/CONNECTION-TEST/left.txt"].map((key) => [key, "12345"])));
    expect(await scan(id), "just stored, so they may be about to get a row").toMatchObject({ objects: [], copies: 1, recent: type === "a folder" ? 14 : 15 });
    if (type === "a folder") {
      for (const entry of fs.readdirSync(place, { recursive: true }) as string[]) fs.utimesSync(path.join(place, entry), Date.now() / 1000 - 7200, Date.now() / 1000 - 7200);
      fs.writeFileSync(path.join(place, "uploads/E2E-BROWSER/.upload-abc"), "half");
      fs.writeFileSync(path.join(place, odd), "12345"); // Put there by something else, as this isn't a name a folder is given
      fs.utimesSync(path.join(place, odd), Date.now() / 1000 - 7200, Date.now() / 1000 - 7200);
      fs.symlinkSync("/", path.join(place, "uploads/E2E-BROWSER/loop"));
    } else await fetch(`${FAKE_S3_URL}/_age`);

    const found = await scan(id);
    expect(found).toMatchObject({ looked: 19, copies: 1, recent: 0 });
    expect(found.objects.map((object) => object.key).sort()).toEqual([at("KNOWN.jpg"), at("stray.jpg"), odd, ...many].sort());
    expect(found.objects[0]).toMatchObject({ size: 5, modified: expect.any(Number) });
    expect(audits("SCAN-STORAGE-LOCATION")[0]).toBe("E2E scanned");

    // It is only ever a download, as nobody knows what it is
    const get = (key: string) => admin.request.get(`/api/server/storedObject.php?${new URLSearchParams({ storageLocations_id: String(id), key })}`);
    const name = type === "a folder" ? at("KNOWN.jpg") : odd;
    if (type === "a folder") expect((await (await get(odd)).json()).error.message).toContain("where it is kept");
    expect(Object.fromEntries(found.objects.map((object) => [object.key, object.usable]))).toMatchObject({ [name]: true, [odd]: type !== "a folder" });
    const download = await get(name);
    expect(await download.text()).toBe("12345");
    expect(download.headers()).toMatchObject({ "content-type": "application/octet-stream", "content-disposition": expect.stringMatching(/^attachment; filename="[A-Za-z0-9._-]+"$/), "x-content-type-options": "nosniff", "content-security-policy": "default-src 'none'; sandbox" });
    expect(audits("DOWNLOAD-STORED-OBJECT")[0]).toBe(`E2E scanned: ${name}`);
    // Nothing that belongs to a file, or is outside the folder files are kept in, can be reached this way
    const remove = async (key: unknown) => (await admin.api("/api/server/storedObject.php", { storageLocations_id: id, key: key as string })).json;
    for (const key of [...["known.jpg", "known.thumb-small.jpg", "deleted.jpg", "copied.jpg", "moved.jpg", "not/../known.jpg", "./stray.jpg", "/stray.jpg", "a\\b", "a\0b", ""].map(at), "uploads/../../etc/passwd", "/etc/passwd", "config.php", "uploads", "uploads/CONNECTION-TEST/left.txt"]) {
      expect((await (await get(key)).json()).result, key).toBe(false);
      expect((await remove(key)).result, key).toBe(false);
    }
    expect((await remove([at("stray.jpg")])).result).toBe(false);

    await saveLocation({ ...details, storageLocations_id: id, readOnly: 1 });
    expect((await remove(at("stray.jpg"))).error.message).toContain("read-only");
    expect((await admin.request.get(`/api/server/storedObject.php?storageLocations_id=${id}&key=${at("stray.jpg")}`)).status(), "a link deletes nothing").toBe(200);
    await saveLocation({ ...details, storageLocations_id: id, readOnly: 0 });
    expect((await remove(at("stray.jpg"))).result).toBe(true);
    expect((await remove(name)).result).toBe(true);
    expect(audits("DELETE-STORED-OBJECT").slice(0, 2)).toEqual([`E2E scanned: ${name}`, `E2E scanned: ${at("stray.jpg")}`]);
    expect((await scan(id)).objects).toHaveLength(13);
    if (type === "a folder") expect(fs.existsSync(path.join(place, at("stray.thumb-small.jpg"))), "its thumbnail went too").toBe(false);

    // What a location can't be carried on from, or doesn't answer, is said
    if (type === "a folder") for (const cursor of ['["uploads/../.."]', '["/etc"]', "x", "[[]]"]) expect((await admin.api("/api/server/storageLocationScan.php", { storageLocations_id: id, cursor })).json, cursor).toMatchObject({ result: false, error: { message: "The list can't be carried on with" } });
    else {
      await saveLocation({ ...details, storageLocations_id: id, serverEndpoint: "http://127.0.0.1:9" });
      expect((await admin.api("/api/server/storageLocationScan.php", { storageLocations_id: id })).json.error.message).toBe("The bucket couldn't be reached");
    }
  });
}

test("the page lists what a scan finds, shows a file's name as text, and asks before deleting", async ({ page }) => {
  const key = "uploads/E2E-BROWSER/stray here.txt", odd = "uploads/E2E-BROWSER/<img src=x onerror=window.e2eHit=1>.txt";
  fs.mkdirSync(path.join(folder, "uploads/E2E-BROWSER"), { recursive: true });
  for (const at of [key, odd]) {
    fs.writeFileSync(path.join(folder, at), "stray");
    fs.utimesSync(path.join(folder, at), Date.now() / 1000 - 7200, Date.now() / 1000 - 7200);
  }
  await login(page, TEST_USER.email, TEST_USER.password);
  await page.goto("/server/files.php");
  await page.locator("#scanLocation").selectOption("2");
  await page.getByRole("button", { name: "Scan for unlinked files" }).click();
  await expect(page.locator("#scanStatus")).toContainText("Finished.");
  const row = page.locator("#unlinkedFiles tbody tr").filter({ hasText: key });
  await expect(page.locator("#unlinkedFiles tbody tr").filter({ hasText: odd })).toContainText("where it is kept");
  await row.getByRole("button", { name: "Delete from storage" }).click();
  await expect(page.locator(".bootbox")).toContainText(key);
  await page.locator(".bootbox").getByRole("button", { name: "Delete" }).click();
  await expect(row).toHaveCount(0);
  expect([key, odd].map((at) => fs.existsSync(path.join(folder, at)))).toEqual([false, true]);
  expect(await page.evaluate(() => (window as any).e2eHit)).toBeUndefined();
});
