import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { startFakeS3, type FakeS3 } from "../s3";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * The assets page's card view (issue #58): every card is the same size and the cards line up in a grid,
 * whatever each asset type's name, description, image and number of assets.
 */

// A short word every test asset type's name starts with, to search for, so the short names stay short
const run = `cg${Date.now().toString(36).slice(-6)}`;
const longName = `${run} Very long asset type name that goes on and on well past the width of a card so that it would wrap onto many lines`;
// Shared categories (see the seeded assetCategories), which have short names and real icons; manufacturer 1 is "none", which a card doesn't show
const category = { movingLights: 2, leds: 3, mixingDesks: 7, microphones: 9, speakers: 11 };
const types: { name: string; description?: string; assets: number; image?: boolean; category?: number; manufacturer?: boolean }[] = [
  { name: `${run} Mic`, category: category.microphones, assets: 1 },
  { name: longName, description: "A long description that is much longer than sixty characters\nand has a second line\nand a third", assets: 3, manufacturer: true },
  { name: `${run} Par`, category: category.leds, description: "Short", assets: 2 },
  { name: `${run} Spot`, category: category.movingLights, description: "Has a picture", assets: 1, image: true, manufacturer: true },
  { name: `${run} DI`, category: category.microphones, assets: 2 },
  { name: `${run} Desk`, category: category.mixingDesks, description: "Another description of middling length here", assets: 1 },
  { name: `${run} Speaker`, category: category.speakers, assets: 4 },
];
const viewports = { desktop: { width: 1440, height: 900 }, phone: { width: 390, height: 844 } };

let s3: FakeS3;
const imageName = `${run}.png`;

async function createTypes(asA: Session, a: Tenant) {
  for (const type of types) {
    const created = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
      manufacturers_id: type.manufacturer ? a.manufacturerId : 1, assetCategories_id: type.category ?? a.categoryId, assetTypes_name: type.name, assetTypes_description: type.description ?? "",
      assetTypes_dayRate: "3.00", assetTypes_weekRate: "9.00",
    }) });
    expect(created.json, `creating ${type.name}`).toMatchObject({ result: true });
    const typeId = created.json.response.assetTypes_id;
    for (let i = 0; i < type.assets; i++) {
      const asset = await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: typeId }) });
      expect(asset.json, `adding an asset to ${type.name}`).toMatchObject({ result: true });
    }
    if (type.image) {
      // Registered as the browser does it (see s3.ts's uploadFile), as an image of the asset type (file type 2)
      const signature = await asA.api("/api/s3files/generateSignatureUppy.php", { filename: "uploads/E2E-FILE/photo.png", contentType: "image/png" });
      s3.objects.set(signature.json.key, Buffer.from("png"));
      const upload = await asA.api("/api/s3files/uploadSuccess.php", { name: signature.json.key, size: 3, typeid: 2, subtype: typeId, originalName: imageName, public: 0 });
      expect(upload.json, "registering the asset type's image").toMatchObject({ result: true });
    }
  }
}

/** A wide picture, served for every file link on the page (the browser doesn't route the redirect to the fake bucket) */
async function servePicture(page: Page) {
  await page.setContent(`<div style="width:600px;height:300px;background:linear-gradient(135deg,#c0392b,#2980b9)"></div>`);
  const picture = await page.screenshot({ clip: { x: 0, y: 0, width: 600, height: 300 } });
  await page.context().route("**/api/file/index.php?*", (route) => route.fulfill({ status: 200, contentType: "image/png", body: picture }));
}

type Card = { x: number; y: number; width: number; height: number; list: number; footer: number; title: number; image: boolean; imageInside: boolean };

/** Each card's position and size, and where its parts start relative to its top */
async function cards(page: Page): Promise<Card[]> {
  const result = page.locator(".card-solid > .card-body .card");
  await expect(result).toHaveCount(types.length);
  return result.evaluateAll((elements) => elements.map((card) => {
    const box = card.getBoundingClientRect();
    const top = (selector: string) => card.querySelector(selector)!.getBoundingClientRect().top - box.top;
    const img = card.querySelector("img");
    const imgBox = img?.getBoundingClientRect();
    return {
      x: Math.round(box.left), y: Math.round(box.top), width: box.width, height: box.height,
      title: card.querySelector("h2")!.getBoundingClientRect().height, list: top("ul.fa-ul"), footer: top(".card-footer"),
      image: !!img,
      imageInside: !imgBox || (imgBox.left >= box.left - 1 && imgBox.right <= box.right + 1 && imgBox.top >= box.top && imgBox.bottom <= top(".card-footer") + box.top),
    };
  }));
}

const close = (values: number[], label: string) => {
  const spread = Math.max(...values) - Math.min(...values);
  expect(spread, `${label}: ${values.map((v) => v.toFixed(1)).join(", ")}`).toBeLessThanOrEqual(1);
};

function expectGrid(found: Card[], label: string) {
  close(found.map((card) => card.width), `${label} - card widths`);
  close(found.map((card) => card.height), `${label} - card heights`);
  close(found.map((card) => card.title), `${label} - name heights`);
  close(found.map((card) => card.list), `${label} - where the details start`);
  close(found.map((card) => card.footer), `${label} - where the buttons start`);
  // Cards in a row share a top, and each row's cards start at the first row's column positions
  const rows = new Map<number, number[]>();
  for (const card of found) rows.set(card.y, [...(rows.get(card.y) ?? []), card.x]);
  const columns = [...rows.values()][0];
  for (const [y, xs] of rows) expect(xs, `${label} - left edges of the row at ${y} against the first row's ${columns}`).toEqual(columns.slice(0, xs.length));
  return columns.length;
}

test.beforeAll(async ({ asA, seeded: { a } }) => {
  s3 = await startFakeS3();
  await createTypes(asA, a);
});
test.afterAll(async () => {
  await s3.stop();
  dbQuery("DELETE FROM s3files WHERE s3files_original_name = ?", [imageName]);
});

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await servePicture(page);
  await login(page, a.users.full.email, password);
});

const search = `keyword[]=${encodeURIComponent(run)}&resultsperpage=20`;

test("the cards are all the same size and line up in columns, on a wide screen and a phone", async ({ page }) => {
  for (const [size, viewport] of Object.entries(viewports)) {
    await page.setViewportSize(viewport);
    await page.goto(`/assets.php?${search}`);
    // The picture is lazy-loaded, so bring it into view and let it load before measuring
    const picture = page.locator(".card-solid > .card-body .card img");
    await picture.scrollIntoViewIfNeeded();
    await expect.poll(() => picture.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0), { message: "the asset type's picture loads" }).toBe(true);
    const found = await cards(page);
    const columns = expectGrid(found, size);
    if (size === "desktop") expect(columns, "columns on a wide screen").toBeGreaterThanOrEqual(3);
    else expect(columns, "columns on a phone").toBe(1);

    // Every card keeps a picture area, and the one picture loads inside its card
    expect(found.filter((card) => card.image)).toHaveLength(1);
    const pictured = found.find((card) => card.image)!;
    expect(pictured.imageInside, "the picture stays inside its card, above the buttons").toBe(true);

    // The long name is cut short on the card, and is there in full on hover
    await expect(page.locator(".card-solid > .card-body .card h2", { hasText: `${run} Very long` })).toHaveAttribute("title", longName);
  }
});

test("with pictures hidden no card keeps a space for one", async ({ page }) => {
  await page.setViewportSize(viewports.desktop);
  await page.goto(`/assets.php?${search}`);
  const withPictures = (await cards(page))[0].list;
  await page.goto(`/assets.php?${search}&hideimages=1`);
  const found = await cards(page);
  expectGrid(found, "pictures hidden");
  expect(found.filter((card) => card.image)).toHaveLength(0);
  expect(found[0].list, "the details move up into the picture's space").toBeLessThan(withPictures - 150);
});

test("the cards line up when adding assets to a project too", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-09-01 09:00:00", end: "2036-09-02 18:00:00" });
  for (const viewport of Object.values(viewports)) {
    await page.setViewportSize(viewport);
    await page.goto(`/assets.php?project=${project}&${search}`);
    expectGrid(await cards(page), `project, ${viewport.width}px`);
  }
});
