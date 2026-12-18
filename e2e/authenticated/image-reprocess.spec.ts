import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { FAKE_S3_URL } from "../env";
import { login } from "../fixtures";
import { BROWSER_ENDPOINT, BUCKET, startFakeS3, type FakeS3 } from "../s3";
import { test, expect, dbQuery, type Tenant } from "../tenants";

// Pictures already stored can be resized, or have a plain background removed, and put back in the place of the
// original: one at a time from a picture's actions, or several at once from the business's settings. The browser does
// the work with the uploader's own tools (window.imageTools in src/assets/templates/imageTools.twig), and stores the
// result through the same upload endpoints. Nothing is changed unless someone asks for it.

let s3: FakeS3;
test.beforeEach(async () => {
  s3 = await startFakeS3();
});
test.afterEach(async () => {
  await s3.stop();
  dbQuery("DELETE FROM s3files WHERE s3files_name LIKE 'e2e-reprocess-%' OR s3files_original_name LIKE 'e2e-reprocess-%'");
});

type FileRow = {
  s3files_id: number; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_name: string; s3files_meta_size: number;
  s3files_meta_uploaded: string; s3files_meta_deleteOn: string | null; s3files_meta_type: number; s3files_meta_subType: number; s3files_meta_public: number;
};
const key = (row: FileRow) => `${row.s3files_path}/${row.s3files_filename}.${row.s3files_extension}`;

/** Every file of ours attached to the record, retired ones included, oldest first */
function files(type: number, subtype: number) {
  return dbQuery<FileRow>("SELECT * FROM s3files WHERE s3files_meta_type = ? AND s3files_meta_subType = ? AND s3files_name LIKE 'e2e-reprocess-%' ORDER BY s3files_id", [type, subtype]);
}
const file = (id: number) => dbQuery<FileRow>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];

/** A photo, `width` x `height`: a dark box with a white panel set into it, on a white background */
async function photo(page: Page, width: number, height: number, type = "image/jpeg") {
  return Buffer.from(await page.evaluate(({ width, height, type }) => {
    const canvas = document.createElement("canvas");
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext("2d")!;
    context.fillStyle = "#ffffff";
    context.fillRect(0, 0, width, height);
    context.fillStyle = "#2a2a2a";
    context.fillRect(width * 0.125, height * 0.25, width * 0.75, height * 0.5);
    context.fillStyle = "#ffffff";
    context.fillRect(width * 0.1875, height * 0.32, width * 0.625, height * 0.2);
    return canvas.toDataURL(type, 0.95).split(",")[1];
  }, { width, height, type }), "base64");
}

/** An image's size, and the opacity of its top left corner */
async function measure(page: Page, image: Buffer) {
  return page.evaluate(async (base64) => {
    const bitmap = await createImageBitmap(await (await fetch(`data:application/octet-stream;base64,${base64}`)).blob());
    const canvas = document.createElement("canvas");
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const context = canvas.getContext("2d")!;
    context.drawImage(bitmap, 0, 0);
    return { width: bitmap.width, height: bitmap.height, cornerAlpha: context.getImageData(1, 1, 1, 1).data[3] };
  }, image.toString("base64"));
}

/** Puts an object in the bucket the app is using: the in-test fake S3, or the PHP one when files go through the server */
type Put = (key: string, body: Buffer) => Promise<void>;
const putInTestBucket: Put = async (objectKey, body) => {
  s3.objects.set(objectKey, body);
};
const putInServerBucket: Put = async (objectKey, body) => {
  const response = await fetch(`${FAKE_S3_URL}/${BUCKET}/${objectKey}`, { method: "PUT", body });
  expect(response.ok).toBe(true);
};
async function getFromServerBucket(objectKey: string) {
  return Buffer.from(await (await fetch(`${FAKE_S3_URL}/${BUCKET}/${objectKey}`)).arrayBuffer());
}

let stored = 0;
/** Stores an image as if it had been uploaded on `uploaded`, attached to a record of business `t`. Returns its id. */
async function store(t: Tenant, type: number, subtype: number, name: string, image: Buffer, uploaded: string, extension = "jpg", put = putInTestBucket) {
  const filename = `e2e-reprocess-${Date.now()}-${++stored}`;
  await put(`uploads/E2E-REPROCESS/${filename}.${extension}`, image);
  dbQuery(`INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size,
    s3files_meta_public, s3files_meta_type, s3files_meta_subType, s3files_meta_uploaded, users_userid, s3files_meta_physicallyStored)
    VALUES (?, 'uploads/E2E-REPROCESS', ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 1)`,
  [t.instanceId, name, filename, extension, `${name}.${extension}`, image.length, type, subtype, uploaded, t.users.full.id]);
  return dbQuery<{ id: number }>("SELECT s3files_id AS id FROM s3files WHERE s3files_filename = ?", [filename])[0].id;
}

async function asUser(page: Page, t: Tenant, password: string) {
  await cacheCdn(page.context());
  await s3.routeBrowser(page.context());
  await login(page, t.users.full.email, password);
  // Bootstrap ignores a request to close a modal that is still opening, so tests answer a dialog only once it has opened
  await page.addInitScript(() => {
    document.addEventListener("DOMContentLoaded", () => {
      (window as any).$?.(document).on("shown.bs.modal", ".bootbox", (event: Event) => (event.target as HTMLElement).setAttribute("data-opened", ""));
    });
  });
}

/** Opens the thumbnails of the asset type and presses "Reprocess" on one */
async function openReprocess(page: Page, t: Tenant, fileId: number) {
  await page.goto(`/asset.php?id=${t.assetTypeId}`, { waitUntil: "domcontentloaded" });
  await page.locator('a[href="#settings"]').click();
  await page.locator('a[href="#thumbnail"]').click();
  await page.locator(`#thumbnail .fileBox[data-s3fileid="${fileId}"] .reprocessImage`).click();
  const dialog = page.locator(".bootbox.modal.show[data-opened]", { has: page.locator(".modal-title", { hasText: "Reprocess picture" }) });
  await expect(dialog).toHaveCount(1);
  return dialog;
}

/** Presses a button in the background removal preview, once it has opened */
async function answerPreview(page: Page, button: "Use this" | "Keep the original") {
  const preview = page.locator(".bootbox.modal.show[data-opened]", { has: page.locator(".modal-title", { hasText: "Check the background removal" }) });
  await expect(preview).toHaveCount(1);
  expect(await preview.locator("img").count(), "the original and the result side by side").toBe(2);
  await preview.getByRole("button", { name: button }).click();
  await expect(preview).toHaveCount(0);
}

test("a stored picture can be reprocessed from its actions, and a smaller copy takes its place", async ({ page, tenants: { a, password } }) => {
  await asUser(page, a, password);
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const big = await photo(page, 1000, 600);
  const first = await store(a, 2, a.assetTypeId, "e2e-reprocess-first", big, "2020-01-01 10:00:00");
  const second = await store(a, 2, a.assetTypeId, "e2e-reprocess-second", await photo(page, 300, 200), "2020-01-02 10:00:00");
  const original = file(first);
  const otherBefore = file(second);

  const dialog = await openReprocess(page, a, first);
  // The uploader's choices and wording, with nothing chosen
  const sizes = await dialog.locator('select[id$="Resize"] option').evaluateAll((list) => list.map((option) => [(option as HTMLOptionElement).value, option.textContent]));
  expect(sizes).toEqual([["0", "Keep original size"], ["2560", "Large (2560px)"], ["1600", "Medium (1600px)"], ["800", "Small (800px)"], ["400", "Extra small (400px)"], ["200", "Tiny (200px)"]]);
  await expect(dialog.locator('select[id$="Resize"]')).toHaveValue("0");
  await expect(dialog.locator('label[for$="RemoveBackground"]')).toHaveText("Remove plain background");
  await expect(dialog.locator('input[id$="RemoveBackground"]')).not.toBeChecked();
  await expect(dialog.locator('input[id$="ClearGaps"]')).toBeDisabled();

  await dialog.locator('select[id$="Resize"]').selectOption("400");
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await expect(dialog.locator(".bootbox-body")).toContainText("The picture has been replaced", { timeout: 20000 });

  const rows = files(2, a.assetTypeId);
  const replacement = rows.find((row) => row.s3files_id !== first && row.s3files_id !== second)!;
  expect(rows, "one new file").toHaveLength(3);
  expect(file(first).s3files_meta_deleteOn, "the original is retired").not.toBeNull();
  expect(s3.objects.has(key(original)), "but not deleted from storage here").toBe(true);
  expect(file(second), "the other picture is left alone").toEqual(otherBefore);
  // In the original's place: same record, same name, and the same upload time, which orders the thumbnails
  expect(replacement).toMatchObject({
    s3files_meta_type: 2, s3files_meta_subType: a.assetTypeId, s3files_name: "e2e-reprocess-first", s3files_extension: "jpg",
    s3files_meta_uploaded: original.s3files_meta_uploaded, s3files_meta_deleteOn: null, s3files_meta_public: original.s3files_meta_public,
  });
  const image = await measure(page, s3.objects.get(key(replacement))!);
  expect([image.width, image.height]).toEqual([400, 240]);
  expect(Number(replacement.s3files_meta_size)).toBeLessThan(big.length);

  // Closing the dialog shows the page again with the new picture first
  const reloaded = page.waitForEvent("load");
  await dialog.getByRole("button", { name: "Close" }).click();
  await reloaded;
  await page.locator('a[href="#settings"]').click();
  await page.locator('a[href="#thumbnail"]').click();
  await expect(page.locator("#thumbnail .fileBox").first()).toHaveAttribute("data-s3fileid", String(replacement.s3files_id));
  await expect(page.locator(`#thumbnail .fileBox[data-s3fileid="${first}"]`)).toHaveCount(0);
});

test("removing a background is previewed first, and keeping the original changes nothing", async ({ page, tenants: { a, password } }) => {
  await asUser(page, a, password);
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const picture = await photo(page, 800, 600);
  const id = await store(a, 2, a.assetTypeId, "e2e-reprocess-background", picture, "2020-01-01 10:00:00");

  let dialog = await openReprocess(page, a, id);
  await dialog.locator('label[for$="RemoveBackground"]').click();
  await expect(dialog.locator('input[id$="ClearGaps"]')).toBeEnabled();
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await answerPreview(page, "Keep the original");
  await expect(dialog.locator(".bootbox-body")).toContainText("Nothing has been changed");
  expect(files(2, a.assetTypeId), "nothing uploaded, nothing retired").toEqual([file(id)]);
  expect(file(id).s3files_meta_deleteOn).toBeNull();

  dialog = await openReprocess(page, a, id);
  await dialog.locator('label[for$="RemoveBackground"]').click();
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await answerPreview(page, "Use this");
  await expect(dialog.locator(".bootbox-body")).toContainText("The picture has been replaced", { timeout: 20000 });
  const replacement = files(2, a.assetTypeId).find((row) => row.s3files_id !== id)!;
  expect(replacement.s3files_extension).toBe("png");
  const image = await measure(page, s3.objects.get(key(replacement))!);
  expect([image.width, image.height, image.cornerAlpha]).toEqual([800, 600, 0]);
  expect(file(id).s3files_meta_deleteOn).not.toBeNull();
});

test("a picture already smaller than the size chosen is left as it is", async ({ page, tenants: { a, password } }) => {
  await asUser(page, a, password);
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const id = await store(a, 2, a.assetTypeId, "e2e-reprocess-small", await photo(page, 300, 200), "2020-01-01 10:00:00");
  const dialog = await openReprocess(page, a, id);
  await dialog.locator('select[id$="Resize"]').selectOption("400");
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await expect(dialog.locator(".bootbox-body")).toContainText("Nothing has been changed");
  expect(files(2, a.assetTypeId)).toEqual([file(id)]);
});

test("if the new picture can't be stored, the original stays where it was", async ({ page, tenants: { a, password } }) => {
  await asUser(page, a, password);
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const id = await store(a, 2, a.assetTypeId, "e2e-reprocess-failure", await photo(page, 1000, 600), "2020-01-01 10:00:00");

  // The bucket refuses the upload
  await page.route(`${BROWSER_ENDPOINT}/**`, (route) => route.request().method() === "PUT"
    ? route.fulfill({ status: 500, headers: { "access-control-allow-origin": "*" } })
    : route.fallback());
  let dialog = await openReprocess(page, a, id);
  await dialog.locator('select[id$="Resize"]').selectOption("400");
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await expect(dialog.locator(".bootbox-body")).toContainText("The original picture hasn't been changed", { timeout: 20000 });
  expect(files(2, a.assetTypeId)).toEqual([file(id)]);
  expect(file(id).s3files_meta_deleteOn).toBeNull();
  await page.unroute(`${BROWSER_ENDPOINT}/**`);

  // The upload works but swapping it in doesn't: the new file is retired, not the original
  await page.route("**/api/file/replace.php", (route) => route.fulfill({ contentType: "application/json", body: JSON.stringify({ result: false, error: { message: "e2e refusal" } }) }));
  dialog = await openReprocess(page, a, id);
  await dialog.locator('select[id$="Resize"]').selectOption("400");
  await dialog.getByRole("button", { name: "Reprocess" }).click();
  await expect(dialog.locator(".bootbox-body")).toContainText("The original picture hasn't been changed", { timeout: 20000 });
  await expect(dialog.locator(".bootbox-body")).toContainText("e2e refusal");
  const rows = files(2, a.assetTypeId);
  expect(rows).toHaveLength(2);
  expect(file(id).s3files_meta_deleteOn, "the original is still in place").toBeNull();
  expect(rows.find((row) => row.s3files_id !== id)!.s3files_meta_deleteOn, "the new upload is retired").not.toBeNull();
});

test("the reprocess button is only on pictures, and only for someone who can replace them", async ({ page, tenants: { a, password } }) => {
  await asUser(page, a, password);
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const picture = await store(a, 3, a.assetTypeId, "e2e-reprocess-typefile", await photo(page, 300, 200), "2020-01-01 10:00:00");
  const pdf = await store(a, 3, a.assetTypeId, "e2e-reprocess-pdf", Buffer.from("%PDF-1.4"), "2020-01-01 10:00:00", "pdf");
  await page.goto(`/asset.php?id=${a.assetTypeId}`, { waitUntil: "domcontentloaded" });
  await expect(page.locator(`#typeFiles .fileBox[data-s3fileid="${picture}"] .reprocessImage`)).toHaveCount(1);
  await expect(page.locator(`#typeFiles .fileBox[data-s3fileid="${pdf}"] .reprocessImage`)).toHaveCount(0);

  // A replacement is a new file, so someone replacing a shared picture is told its links will stop working
  dbQuery("UPDATE s3files SET s3files_shareKey = 'e2e-reprocess-share' WHERE s3files_id = ?", [picture]);
  await page.goto(`/asset.php?id=${a.assetTypeId}`, { waitUntil: "domcontentloaded" });
  await page.locator('a[href="#typeFiles"]').click();
  await page.locator(`#typeFiles .fileBox[data-s3fileid="${picture}"] .reprocessImage`).click();
  const dialog = page.locator(".bootbox.modal.show[data-opened]", { has: page.locator(".modal-title", { hasText: "Reprocess picture" }) });
  await expect(dialog).toContainText("links to this one will stop working");
  await page.goto("/instances/reprocessImages.php", { waitUntil: "domcontentloaded" });
  await expect(page.locator(`tr[data-s3fileid="${picture}"]`)).toContainText("Shared");
  await expect(page.locator("body")).toContainText("links to the original will stop working");
});

test.describe("with FILES_TRANSFER_MODE = Server", () => {
  const CONFIG: Record<string, string> = {
    FILES_ENABLED: "Enabled", FILES_TRANSFER_MODE: "Server", AWS_S3_KEY: "e2e-key", AWS_S3_SECRET: "e2e-secret", AWS_S3_BUCKET: BUCKET,
    AWS_S3_REGION: "us-east-1", AWS_S3_BROWSER_ENDPOINT: "https://browser-endpoint.invalid", AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled",
  };
  test.afterEach(() => {
    dbQuery("DELETE FROM config WHERE config_key = 'FILES_TRANSFER_MODE'");
  });

  test("a picture is read and replaced through the server", async ({ page, tenants: { a, password } }) => {
    await asUser(page, a, password);
    for (const [name, value] of Object.entries(CONFIG)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [name, value]);
    await page.goto("/", { waitUntil: "domcontentloaded" });
    const id = await store(a, 2, a.assetTypeId, "e2e-reprocess-server", await photo(page, 1000, 600), "2020-01-01 10:00:00", "jpg", putInServerBucket);
    const dialog = await openReprocess(page, a, id);
    await dialog.locator('select[id$="Resize"]').selectOption("200");
    await dialog.getByRole("button", { name: "Reprocess" }).click();
    await expect(dialog.locator(".bootbox-body")).toContainText("The picture has been replaced", { timeout: 20000 });
    const replacement = files(2, a.assetTypeId).find((row) => row.s3files_id !== id)!;
    const image = await measure(page, await getFromServerBucket(key(replacement)));
    expect([image.width, image.height]).toEqual([200, 120]);
    expect(file(id).s3files_meta_deleteOn).not.toBeNull();
  });
});

test.describe("the business-wide page", () => {
  test("lists pictures with their size, selects none, and reprocesses only those ticked", async ({ page, tenants: { a, password } }) => {
    await asUser(page, a, password);
    await page.goto("/", { waitUntil: "domcontentloaded" });
    const large = await store(a, 2, a.assetTypeId, "e2e-reprocess-bulk-large", await photo(page, 1200, 800), "2020-01-01 10:00:00");
    const small = await store(a, 2, a.assetTypeId, "e2e-reprocess-bulk-small", await photo(page, 300, 200), "2020-01-02 10:00:00");
    const assetPicture = await store(a, 4, a.assetId, "e2e-reprocess-bulk-asset", await photo(page, 1000, 600), "2020-01-03 10:00:00");
    const before = { small: file(small), assetPicture: file(assetPicture) };

    await page.goto("/instances/reprocessImages.php", { waitUntil: "domcontentloaded" });
    const row = (id: number) => page.locator(`tr[data-s3fileid="${id}"]`);
    await expect(row(large).locator(".imageDimensions")).toHaveText("1200 × 800");
    await expect(row(small).locator(".imageDimensions")).toHaveText("300 × 200");
    await expect(row(assetPicture).locator(".imageDimensions")).toHaveText("1000 × 600");
    await expect(row(assetPicture)).toContainText(a.assetTag);
    await expect(page.locator("#reprocessTable tbody input[type=checkbox]:checked"), "nothing is selected to start with").toHaveCount(0);
    await expect(page.getByRole("button", { name: /Reprocess selected/ })).toBeDisabled();

    // Filter to the large ones
    await page.locator("#reprocessMinSide").fill("500");
    await expect(row(small)).toBeHidden();
    await expect(row(large)).toBeVisible();
    await expect(row(assetPicture)).toBeVisible();

    await row(large).locator("input[type=checkbox]").check();
    await page.locator('select[id$="Resize"]').selectOption("400");
    await page.getByRole("button", { name: "Reprocess selected (1)" }).click();
    await expect(page.locator("#reprocessSummary")).toContainText("1 replaced", { timeout: 20000 });
    await expect(page.locator("#reprocessSummary")).toContainText("0 failed");

    expect(file(large).s3files_meta_deleteOn).not.toBeNull();
    const replacement = files(2, a.assetTypeId).find((r) => r.s3files_id !== large && r.s3files_id !== small)!;
    const image = await measure(page, s3.objects.get(key(replacement))!);
    expect([image.width, image.height]).toEqual([400, 267]);
    expect(file(small), "not ticked, so untouched").toEqual(before.small);
    expect(file(assetPicture), "not ticked, so untouched").toEqual(before.assetPicture);
    expect(files(4, a.assetId)).toHaveLength(1);
  });

  test("can be stopped part way through", async ({ page, tenants: { a, password } }) => {
    await asUser(page, a, password);
    await page.goto("/", { waitUntil: "domcontentloaded" });
    const ids = [
      await store(a, 2, a.assetTypeId, "e2e-reprocess-stop-one", await photo(page, 1200, 800), "2020-01-01 10:00:00"),
      await store(a, 2, a.assetTypeId, "e2e-reprocess-stop-two", await photo(page, 1100, 700), "2020-01-02 10:00:00"),
    ];
    await page.goto("/instances/reprocessImages.php", { waitUntil: "domcontentloaded" });
    for (const id of ids) await expect(page.locator(`tr[data-s3fileid="${id}"] .imageDimensions`)).toHaveText(/×/);
    for (const id of ids) await page.locator(`tr[data-s3fileid="${id}"] input[type=checkbox]`).check();
    await page.locator('select[id$="Resize"]').selectOption("400");

    // Hold the first replacement until Stop has been pressed
    let release!: () => void;
    const held = new Promise<void>((resolve) => (release = resolve));
    let reached!: () => void;
    const reachedReplace = new Promise<void>((resolve) => (reached = resolve));
    await page.route("**/api/file/replace.php", async (route) => {
      reached();
      await held;
      await route.continue();
    });
    await page.getByRole("button", { name: /Reprocess selected \(\d+\)/ }).click();
    await reachedReplace;
    await page.getByRole("button", { name: "Stop" }).click();
    release();
    await expect(page.locator("#reprocessSummary")).toContainText("Stopped", { timeout: 20000 });
    await expect(page.locator("#reprocessSummary")).toContainText("1 replaced");
    const retired = ids.filter((id) => file(id).s3files_meta_deleteOn !== null);
    expect(retired, "only the one under way when Stop was pressed").toHaveLength(1);
    expect(files(2, a.assetTypeId), "one new file").toHaveLength(3);
  });
});
