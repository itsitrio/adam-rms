import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { FAKE_S3_URL } from "../env";
import { login } from "../fixtures";
import { startFakeS3, type FakeS3 } from "../s3";
import { test, expect, dbQuery } from "../tenants";

// The uploader (src/assets/templates/uppy.twig) can shrink images, and make a plain background transparent, in the
// browser before they're uploaded. Background removal can go wrong on a light subject on a light background, so the
// user is shown the result before anything is uploaded. These draw synthetic photos and check the pixels stored.

let s3: FakeS3;
test.beforeEach(async () => {
  s3 = await startFakeS3();
});
test.afterEach(async () => {
  await s3.stop();
  dbQuery("DELETE FROM s3files WHERE s3files_original_name LIKE 'e2e-image-%'");
});

/** What to draw on a white canvas: filled or outlined (1px) rectangles, optionally blurred by some pixels */
type Shape = { fill?: string; stroke?: string; blur?: number; x: number; y: number; w: number; h: number };
async function draw(page: Page, width: number, height: number, shapes: Shape[], type = "image/jpeg") {
  return Buffer.from(await page.evaluate(({ width, height, shapes, type }) => {
    const canvas = document.createElement("canvas");
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext("2d")!;
    context.fillStyle = "#ffffff";
    context.fillRect(0, 0, width, height);
    for (const shape of shapes) {
      context.filter = shape.blur ? `blur(${shape.blur}px)` : "none";
      if (shape.fill) {
        context.fillStyle = shape.fill;
        context.fillRect(shape.x, shape.y, shape.w, shape.h);
      } else {
        context.strokeStyle = shape.stroke!;
        context.lineWidth = 1;
        context.strokeRect(shape.x + 0.5, shape.y + 0.5, shape.w - 1, shape.h - 1);
      }
    }
    return canvas.toDataURL(type, 0.95).split(",")[1];
  }, { width, height, shapes, type }), "base64");
}

/** The image's size and the RGBA of each point asked for */
async function pixels(page: Page, image: Buffer, points: Record<string, [number, number]>) {
  return page.evaluate(async ({ base64, points }) => {
    const bitmap = await createImageBitmap(await (await fetch(`data:application/octet-stream;base64,${base64}`)).blob());
    const canvas = document.createElement("canvas");
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const context = canvas.getContext("2d")!;
    context.drawImage(bitmap, 0, 0);
    const result: Record<string, number[]> = {};
    for (const [name, [x, y]] of Object.entries(points)) result[name] = [...context.getImageData(x, y, 1, 1).data];
    return { width: bitmap.width, height: bitmap.height, ...result };
  }, { base64: image.toString("base64"), points }) as Promise<{ width: number; height: number } & Record<string, number[]>>;
}

type Options = {
  resize?: string;
  removeBackground?: boolean;
  clearGaps?: boolean;
  /** The button to press in each preview, in turn */
  choices?: ("Use this" | "Keep the original")[];
  /** Tick "do the same for the rest" in the first preview */
  sameForRest?: boolean;
};
/** The selector of the uploader to use, and the page it's on */
type Uploader = { url: string; scope: string; before?: (page: Page) => Promise<void> };

/** Uploads the files with the given options, pressing a button in each preview that appears. Returns the previews seen, and each file's row */
async function upload(page: Page, uploader: Uploader, files: { name: string; buffer: Buffer }[], options: Options = {}) {
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  if (uploader.before) await uploader.before(page);
  const widget = page.locator(uploader.scope);
  if (options.resize) await widget.locator('select[id$="Resize"]').selectOption(options.resize);
  if (options.removeBackground) await widget.locator('label[for$="RemoveBackground"]').click();
  if (options.clearGaps) await widget.locator('label[for$="ClearGaps"]').click();
  await widget.locator(".uppy-Dashboard-input").first().setInputFiles(files.map((file) => ({ ...file, mimeType: file.name.endsWith(".png") ? "image/png" : "image/jpeg" })));
  const names = files.map((file) => file.name.replace(/\.[^.]+$/, ""));
  const stored = () => dbQuery<{ s3files_id: number }>(`SELECT s3files_id FROM s3files WHERE s3files_original_name REGEXP ?`, [`^(${names.join("|")})\\.`]).length;
  await widget.locator(".uppy-StatusBar-actionBtn--upload").click();
  const previews: { title: string; images: number }[] = [];
  const preview = page.locator(".bootbox.modal.show");
  const deadline = Date.now() + 30000;
  while (stored() < files.length) {
    expect(Date.now(), "every file is uploaded").toBeLessThan(deadline);
    if (await preview.isVisible()) {
      const choice = options.choices?.[previews.length] ?? "Use this";
      if (options.sameForRest && previews.length === 0) await preview.locator("label", { hasText: "Do the same" }).click();
      previews.push({ title: (await preview.locator(".modal-title").textContent()) ?? "", images: await preview.locator("img").count() });
      // The next preview can open as soon as this one closes, so wait for this one in particular to go
      await preview.evaluate((element) => element.setAttribute("data-answered", ""));
      await preview.getByRole("button", { name: choice }).click();
      await expect(page.locator(".bootbox[data-answered]")).toHaveCount(0);
      continue;
    }
    await page.waitForTimeout(100);
  }
  const rows = files.map((file, index) => dbQuery<{ s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_meta_size: number; s3files_original_name: string }>(
    "SELECT s3files_path, s3files_filename, s3files_extension, s3files_meta_size, s3files_original_name FROM s3files WHERE s3files_original_name REGEXP ?", [`^${names[index]}\\.`])[0]);
  return { previews, rows, stored: rows.map((row) => s3.objects.get(`${row.s3files_path}/${row.s3files_filename}.${row.s3files_extension}`)) };
}

async function locationFiles(page: Page, locationId: number, password: string, email: string): Promise<Uploader> {
  await cacheCdn(page.context());
  await s3.routeBrowser(page.context());
  await login(page, email, password);
  return { url: `/location/?id=${locationId}&files`, scope: "body" };
}

/** A dark product, 800x600, with a large white panel set into it (like the top of a DJ media player) */
const panelProduct: Shape[] = [{ fill: "#2a2a2a", x: 100, y: 150, w: 600, h: 300 }, { fill: "#ffffff", x: 150, y: 190, w: 500, h: 130 }];
/** A red box with background showing through a hole in its middle (like a coiled cable) */
const holeBox: Shape[] = [{ fill: "#ff0000", x: 300, y: 200, w: 400, h: 200 }, { fill: "#ffffff", x: 400, y: 250, w: 200, h: 100 }];

test("images can be resized to 400px or 200px, and are never enlarged", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const options = await page.locator('select[id$="Resize"] option').evaluateAll((list) => list.map((option) => [(option as HTMLOptionElement).value, option.textContent]));
  expect(options).toEqual([["0", "Keep original size"], ["2560", "Large (2560px)"], ["1600", "Medium (1600px)"], ["800", "Small (800px)"], ["400", "Extra small (400px)"], ["200", "Tiny (200px)"]]);

  const photo = await draw(page, 1000, 600, holeBox);
  for (const [size, expected] of [["400", [400, 240]], ["200", [200, 120]]] as const) {
    const result = await upload(page, uploader, [{ name: `e2e-image-${size}.jpg`, buffer: photo }], { resize: size });
    expect(result.previews, "resizing alone isn't previewed").toEqual([]);
    expect(result.rows[0].s3files_extension).toBe("jpg");
    const image = await pixels(page, result.stored[0]!, {});
    expect([image.width, image.height], size).toEqual(expected);
  }
  // Smaller than the size chosen: uploaded as it is
  const small = await draw(page, 300, 150, [{ fill: "#ff0000", x: 50, y: 50, w: 100, h: 50 }]);
  const result = await upload(page, uploader, [{ name: "e2e-image-small.jpg", buffer: small }], { resize: "400" });
  expect(result.stored[0]!.equals(small)).toBe(true);
});

test("a white panel set into the subject isn't removed with the background", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const photo = await draw(page, 800, 600, panelProduct);
  const result = await upload(page, uploader, [{ name: "e2e-image-panel.jpg", buffer: photo }], { removeBackground: true });
  expect(result.rows[0].s3files_extension).toBe("png");
  const image = await pixels(page, result.stored[0]!, { corner: [2, 2], outside: [50, 300], panel: [400, 255], panelEdge: [155, 195], body: [120, 400] });
  expect(image.corner[3]).toBe(0);
  expect(image.outside[3]).toBe(0);
  expect(image.panel, "the white panel stays, opaque").toEqual([255, 255, 255, 255]);
  expect(image.panelEdge[3], "right up to its edge").toBe(255);
  expect(image.body[3]).toBe(255);
  expect(result.previews.length, "the result was shown before it was uploaded").toBe(1);
});

test("background showing through a gap in the subject is cleared only when asked", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  // The gaps option can't be ticked unless the background is being removed
  await expect(page.locator('input[id$="ClearGaps"]')).toBeDisabled();
  await page.locator('label[for$="RemoveBackground"]').click();
  await expect(page.locator('input[id$="ClearGaps"]')).toBeEnabled();
  await expect(page.locator('input[id$="ClearGaps"]')).not.toBeChecked();

  const photo = await draw(page, 1000, 600, [...holeBox, { fill: "#ffffff", x: 320, y: 220, w: 10, h: 10 }]);
  const points = { corner: [2, 2], hole: [500, 300], box: [350, 300], highlight: [325, 225] } as Record<string, [number, number]>;
  const kept = await pixels(page, (await upload(page, uploader, [{ name: "e2e-image-gapkept.jpg", buffer: photo }], { removeBackground: true })).stored[0]!, points);
  expect(kept.corner[3]).toBe(0);
  expect(kept.hole[3], "the hole is left alone by default").toBe(255);
  const cleared = await pixels(page, (await upload(page, uploader, [{ name: "e2e-image-gapcleared.jpg", buffer: photo }], { removeBackground: true, clearGaps: true })).stored[0]!, points);
  expect(cleared.corner[3]).toBe(0);
  expect(cleared.hole[3], "the hole is cleared when asked").toBe(0);
  expect(cleared.box[3]).toBe(255);
  expect(cleared.highlight[3], "a small highlight is kept").toBe(255);
});

test("a white part of the subject with only a faint edge against a white background isn't removed", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const panels: Shape[] = [{ fill: "#202020", x: 200, y: 350, w: 150, h: 60 }, { fill: "#202020", x: 450, y: 350, w: 150, h: 60 }];
  const products: Record<string, Shape[]> = {
    // A near-white body (#f4f4f4) outlined by a line only a little darker than the background
    "a faint outline": [{ fill: "#f4f4f4", x: 150, y: 150, w: 500, h: 300 }, { stroke: "#e6e6e6", x: 150, y: 150, w: 500, h: 300 }, ...panels],
    // The same body with no outline at all
    "no outline": [{ fill: "#f4f4f4", x: 150, y: 150, w: 500, h: 300 }, ...panels],
    // A slightly darker white body whose edge is out of focus
    "a soft edge": [{ fill: "#f2f2f2", x: 150, y: 150, w: 500, h: 300, blur: 1.5 }, ...panels],
  };
  for (const [name, shapes] of Object.entries(products)) {
    const photo = await draw(page, 800, 600, shapes);
    const result = await upload(page, uploader, [{ name: `e2e-image-${name.replace(/ /g, "-")}.jpg`, buffer: photo }], { removeBackground: true });
    const image = await pixels(page, result.stored[0]!, { corner: [2, 2], outside: [100, 300], nearEdge: [156, 300], middle: [400, 250], panel: [250, 380] });
    expect(image.corner[3], name).toBe(0);
    expect(image.outside[3], name).toBe(0);
    expect(image.nearEdge[3], `${name}: the body near its edge`).toBe(255);
    expect(image.middle[3], `${name}: the middle of the body`).toBe(255);
    expect(image.panel[3], name).toBe(255);
  }
});

// A colour-based remover can't see where a white subject ends when nothing at all marks its edge: these still go wrong.
// They're kept here so the limit is on record, and so a better remover can be checked against them.
test.fixme("a white part of the subject that meets the white background with no visible edge isn't removed", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const products: Record<string, Shape[]> = {
    // A pure white panel on the top edge of an outlined body, touching the background
    "a white panel on the edge": [{ fill: "#f4f4f4", x: 150, y: 150, w: 500, h: 300 }, { stroke: "#e6e6e6", x: 150, y: 150, w: 500, h: 300 }, { fill: "#ffffff", x: 300, y: 150, w: 200, h: 100 }],
    // A body only 5 levels from the background's white
    "an almost white body": [{ fill: "#fafafa", x: 150, y: 150, w: 500, h: 300 }, { fill: "#202020", x: 200, y: 350, w: 150, h: 60 }],
  };
  for (const [name, shapes] of Object.entries(products)) {
    const photo = await draw(page, 800, 600, shapes);
    const result = await upload(page, uploader, [{ name: `e2e-image-${name.replace(/ /g, "-")}.jpg`, buffer: photo }], { removeBackground: true });
    const image = await pixels(page, result.stored[0]!, { middle: [400, 200] });
    expect(image.middle[3], name).toBe(255);
  }
});

test("the result of removing a background is shown before upload, and the original can be kept", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const photo = await draw(page, 800, 600, panelProduct);

  const kept = await upload(page, uploader, [{ name: "e2e-image-kept.jpg", buffer: photo }], { removeBackground: true, choices: ["Keep the original"] });
  expect(kept.previews).toEqual([{ title: expect.stringContaining("Check the background removal"), images: 2 }]);
  expect(kept.rows[0].s3files_extension).toBe("jpg");
  expect(kept.stored[0]!.equals(photo), "the untouched file").toBe(true);

  const used = await upload(page, uploader, [{ name: "e2e-image-used.jpg", buffer: photo }], { removeBackground: true, choices: ["Use this"] });
  expect(used.previews).toHaveLength(1);
  expect(used.rows[0].s3files_extension).toBe("png");
  expect(used.stored[0]!.subarray(1, 4).toString()).toBe("PNG");
  expect((await pixels(page, used.stored[0]!, { corner: [2, 2] })).corner[3]).toBe(0);

  // Resized as well: keeping the original drops only the background removal
  const resized = await upload(page, uploader, [{ name: "e2e-image-keptresized.jpg", buffer: photo }], { resize: "400", removeBackground: true, choices: ["Keep the original"] });
  expect(resized.rows[0].s3files_extension).toBe("jpg");
  const resizedImage = await pixels(page, resized.stored[0]!, { corner: [2, 2] });
  expect([resizedImage.width, resizedImage.height, resizedImage.corner[3]]).toEqual([400, 300, 255]);

  // A background that isn't plain isn't removed, so there's nothing to check
  const busy = await draw(page, 400, 300, [...Array.from({ length: 20 }, (_, i) => ({ fill: `hsl(${i * 18}, 80%, 50%)`, x: i * 20, y: 0, w: 20, h: 300 }))]);
  const notRemoved = await upload(page, uploader, [{ name: "e2e-image-busy.jpg", buffer: busy }], { removeBackground: true });
  expect(notRemoved.previews).toEqual([]);
  expect(notRemoved.stored[0]!.equals(busy)).toBe(true);
});

test("several images are previewed one after another, or all at once with \"do the same\"", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  const photo = await draw(page, 800, 600, panelProduct);
  const files = (prefix: string) => [1, 2, 3].map((n) => ({ name: `e2e-image-${prefix}${n}.jpg`, buffer: photo }));

  const each = await upload(page, uploader, files("each"), { removeBackground: true, choices: ["Use this", "Keep the original", "Use this"] });
  expect(each.previews.map((preview) => preview.title)).toEqual([1, 2, 3].map((n) => expect.stringContaining(`${n} of 3`)));
  expect(each.rows.map((row) => row.s3files_extension)).toEqual(["png", "jpg", "png"]);

  const all = await upload(page, uploader, files("all"), { removeBackground: true, sameForRest: true, choices: ["Keep the original"] });
  expect(all.previews).toHaveLength(1);
  expect(all.rows.map((row) => row.s3files_extension)).toEqual(["jpg", "jpg", "jpg"]);
  expect(all.stored.every((stored) => stored!.equals(photo))).toBe(true);
});

test("a preview answered while it is still opening closes, and the answer is used", async ({ page, tenants: { a, password } }) => {
  const uploader = await locationFiles(page, a.locationId, password, a.users.full.email);
  await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
  /** Opens the preview for the given number of images and, in the same tick as it is created (so while it is still fading in), presses a button or Escape */
  const answerAtOnce = (count: number, answer: "Use this" | "Keep the original" | "Escape", sameForRest = false) => page.evaluate(async ({ count, answer, sameForRest }) => {
    const w = window as any;
    const blob = new Blob(["x"], { type: "image/png" });
    const original = w.bootbox.dialog;
    let opening: boolean | null = null;
    w.bootbox.dialog = function (...args: unknown[]) {
      w.bootbox.dialog = original;
      const dialog = original.apply(this, args);
      opening = dialog.data("bs.modal")._isTransitioning;
      if (sameForRest) dialog.find('input[type="checkbox"]').prop("checked", true);
      if (answer === "Escape") dialog.trigger(w.jQuery.Event("keyup", { which: 27 }));
      else dialog.find("button").filter((_: number, button: HTMLElement) => button.textContent!.trim() === answer).trigger("click");
      return dialog;
    };
    const items = Array.from({ length: count }, (_, i) => ({ name: `e2e-opening${i}.png`, before: blob, after: blob }));
    const choices = await Promise.race([w.imageTools.reviewBackgroundRemoval(items), new Promise((resolve) => setTimeout(() => resolve("never answered"), 5000))]);
    return { opening, choices: Array.isArray(choices) ? [...choices] : choices };
  }, { count, answer, sameForRest });

  const used = await answerAtOnce(1, "Use this");
  expect(used.opening, "the button is pressed while the preview is still opening").toBe(true);
  expect(used.choices).toEqual([true]);
  await expect(page.locator(".bootbox")).toHaveCount(0);

  expect((await answerAtOnce(1, "Keep the original")).choices).toEqual([false]);
  await expect(page.locator(".bootbox")).toHaveCount(0);

  expect((await answerAtOnce(1, "Escape")).choices).toEqual([false]);
  await expect(page.locator(".bootbox")).toHaveCount(0);

  // "Do the same for the other image" still applies to the rest
  expect((await answerAtOnce(2, "Use this", true)).choices).toEqual([true, true]);
  await expect(page.locator(".bootbox")).toHaveCount(0);
  await expect(page.locator("body")).not.toHaveClass(/modal-open/);
});

test.describe("with FILES_TRANSFER_MODE = Server", () => {
  const CONFIG: Record<string, string> = {
    FILES_ENABLED: "Enabled", FILES_TRANSFER_MODE: "Server", AWS_S3_KEY: "e2e-key", AWS_S3_SECRET: "e2e-secret", AWS_S3_BUCKET: "e2e-bucket",
    AWS_S3_REGION: "us-east-1", AWS_S3_BROWSER_ENDPOINT: "https://browser-endpoint.invalid", AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled",
  };
  test.afterEach(() => {
    dbQuery(`DELETE FROM config WHERE config_key IN (${Object.keys(CONFIG).map(() => "?").join(",")})`, Object.keys(CONFIG));
  });

  test("the preview works when files go through the server", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    for (const [key, value] of Object.entries(CONFIG)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
    const uploader: Uploader = { url: `/asset.php?id=${a.assetTypeId}`, scope: "#typeFiles", before: (page) => page.locator('a[href="#typeFiles"]').click() };
    await page.goto(uploader.url, { waitUntil: "domcontentloaded" });
    const photo = await draw(page, 800, 600, panelProduct);
    const result = await upload(page, uploader, [{ name: "e2e-image-server-kept.jpg", buffer: photo }, { name: "e2e-image-server-used.jpg", buffer: photo }],
      { removeBackground: true, choices: ["Keep the original", "Use this"] });
    expect(result.previews).toHaveLength(2);
    expect(result.rows.map((row) => row.s3files_extension)).toEqual(["jpg", "png"]);
    expect(Number(result.rows[0].s3files_meta_size), "the untouched file").toBe(photo.length);
  });
});

test("the preview works on top of an uploader that is itself in a modal, and leaves that modal open and scrollable", async ({ page, tenants: { a, password } }) => {
  const [{ files }] = dbQuery<{ files: number }>("SELECT projectsTypes_config_files AS files FROM projectsTypes WHERE projectsTypes_id = ?", [a.projectTypeId]);
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_files = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  try {
    await locationFiles(page, a.locationId, password, a.users.full.email);
    await page.setViewportSize({ width: 1280, height: 600 }); // So the files modal is taller than the window and has to scroll
    await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
    const photo = await draw(page, 800, 600, panelProduct);
    const modal = page.locator("#projectFilesModal");
    const preview = page.locator(".bootbox.modal.show");
    const stored = (name: string) => dbQuery<{ s3files_extension: string }>("SELECT s3files_extension FROM s3files WHERE s3files_original_name REGEXP ?", [`^${name}\\.`]);

    for (const [name, answer, extension] of [["e2e-image-inmodal-used", "Use this", "png"], ["e2e-image-inmodal-escaped", "Escape", "jpg"]] as const) {
      await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
      await page.evaluate(() => (window as any).$("#projectFilesModal").modal("show"));
      await expect(modal).toHaveClass(/show/);
      await page.evaluate(() => (window as any).$(document).on("shown.bs.modal", ".bootbox", () => { (window as any).previewOpened = true; }));
      await modal.locator('label[for$="RemoveBackground"]').click();
      await modal.locator(".uppy-Dashboard-input").first().setInputFiles({ name: `${name}.jpg`, mimeType: "image/jpeg", buffer: photo });
      await modal.locator(".uppy-StatusBar-actionBtn--upload").click();
      await expect(preview).toBeVisible();
      // Drawn above the files modal and its backdrop: the point at the middle of each button is the button
      for (const label of ["Use this", "Keep the original"]) {
        const button = preview.getByRole("button", { name: label });
        expect(await button.evaluate((element) => {
          const box = element.getBoundingClientRect();
          return element.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
        }), `${label} isn't covered`).toBe(true);
      }
      // As a keyboard user would: once the preview has finished opening (Bootstrap ignores a close while a modal
      // is still fading in) and has the focus
      await expect.poll(() => page.evaluate(() => (window as any).previewOpened === true), "the preview finishes opening").toBe(true);
      await expect.poll(() => preview.evaluate((element) => element.contains(document.activeElement)), "the preview takes the focus").toBe(true);
      if (answer === "Escape") await page.keyboard.press("Escape");
      else await preview.getByRole("button", { name: answer }).click();
      await expect(preview).toHaveCount(0);
      await expect.poll(() => stored(name).map((row) => row.s3files_extension), "the upload is recorded").toEqual([extension]);
      // The files modal underneath is still open, and still the thing that scrolls
      await expect(modal, "the files modal is still open").toHaveClass(/show/);
      await expect(page.locator("body"), "the page still knows a modal is open").toHaveClass(/modal-open/);
      expect(await modal.evaluate((element) => getComputedStyle(element).overflowY)).toBe("auto");
      expect(await page.evaluate(() => getComputedStyle(document.body).overflow)).toBe("hidden");
      await page.evaluate(() => (window as any).$("#projectFilesModal").modal("hide"));
      await expect(page.locator("body")).not.toHaveClass(/modal-open/);
    }
  } finally {
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_files = ? WHERE projectsTypes_id = ?", [files, a.projectTypeId]);
  }
});
