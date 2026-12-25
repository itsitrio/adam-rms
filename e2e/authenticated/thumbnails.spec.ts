import { execFileSync, spawnSync } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { APP_ENV, BASE_URL, FAKE_S3_URL, PHP_BINARY, TEST_USER } from "../env";
import { dbQuery, expect, newSession, type Params, seedTenants, Session, succeeded, test } from "../tenants";

/**
 * The smaller copies of pictures kept beside them (Thumbnails), which pages that show a picture small are given.
 */

const BUCKET = "e2e-thumbnails";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH", "FILES_TRANSFER_MODE", "CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN",
  "AWS_S3_BUCKET", "AWS_S3_KEY", "AWS_S3_SECRET", "AWS_S3_SERVER_ENDPOINT", "AWS_S3_BROWSER_ENDPOINT", "AWS_S3_ENDPOINT_PATHSTYLE", "AWS_S3_REGION"];
const setConfig = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
const repoRoot = path.resolve(__dirname, "../..");
/** A picture GD draws, whose left half is red and right half is blue, with noise all over so that a smaller copy is a smaller file */
const draw = (width: number, height: number, save: string) =>
  execFileSync(PHP_BINARY, ["-r", `mt_srand(1); $i = imagecreatetruecolor($argv[1], $argv[2]);
    for ($x = 0; $x < $argv[1]; $x++) for ($y = 0; $y < $argv[2]; $y++) imagesetpixel($i, $x, $y, ($x < $argv[1] / 2 ? 0xC00000 : 0x0000C0) | (mt_rand(0, 63) << 8)); ${save}`, String(width), String(height)], { maxBuffer: 1 << 26 });
/** The size of a picture, and whether each corner is mostly red or blue */
const look = (picture: Buffer) =>
  JSON.parse(execFileSync(PHP_BINARY, ["-r", `$s = stream_get_contents(STDIN); $i = imagecreatefromstring($s); $w = imagesx($i); $h = imagesy($i); $one = imagescale($i, 2, 2, IMG_BICUBIC_FIXED); $c = [];
    foreach ([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $y]) { $p = imagecolorsforindex($one, imagecolorat($one, $x, $y)); $c[] = $p["red"] > $p["blue"] ? "red" : "blue"; }
    echo json_encode(["width" => $w, "height" => $h, "type" => getimagesizefromstring($s)["mime"], "corners" => $c]);`], { input: picture, encoding: "utf8" })) as { width: number; height: number; type: string; corners: string[] };
/** A JPEG that says the camera was turned: Exif orientation 6, which is shown turned a quarter clockwise */
const turned = (jpeg: Buffer) =>
  Buffer.concat([jpeg.subarray(0, 2), Buffer.from("ffe10022457869660000" + "4d4d002a00000008" + "0001" + "011200030000000100060000" + "00000000", "hex"), jpeg.subarray(2)]);

let admin: Session;
let folder: string;
let png: Buffer;
let jpeg: Buffer;
test.beforeAll(async ({ playwright }) => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-thumbnails-"));
  png = draw(1200, 600, "imagepng($i);");
  jpeg = draw(1200, 600, "imagejpeg($i, null, 95);");
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
});
test.beforeEach(() => {
  setConfig({
    FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder, FILES_TRANSFER_MODE: "Server",
    AWS_S3_BUCKET: BUCKET, AWS_S3_KEY: "e2e", AWS_S3_SECRET: "e2e", AWS_S3_SERVER_ENDPOINT: FAKE_S3_URL, AWS_S3_BROWSER_ENDPOINT: FAKE_S3_URL, AWS_S3_ENDPOINT_PATHSTYLE: "Enabled", AWS_S3_REGION: "us-east-1",
  });
});
test.afterEach(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_path LIKE 'uploads/E2E-THUMBNAILS%'");
  dbQuery("DELETE FROM storageLocations WHERE storageLocations_id > 2");
});
test.afterAll(() => {
  fs.rmSync(folder, { recursive: true, force: true });
  seedTenants();
});

type Row = { s3files_id: number; storageLocations_id: number; s3files_path: string; s3files_filename: string; s3files_extension: string; s3files_meta_size: number; s3files_thumbnails: number | null };
const fileRow = (id: number) => dbQuery<Row>("SELECT * FROM s3files WHERE s3files_id = ?", [id])[0];
const thumbKey = (file: Row, size: string, extension = file.s3files_extension) => `${file.s3files_path}/${file.s3files_filename}.thumb-${size}.${extension}`;
async function upload(session: Session, subtype: number, name: string, buffer: Buffer, typeid = 3) {
  const response = await session.upload("/api/s3files/appUploader.php", { typeid: String(typeid), subtype: String(subtype), filename: name, typename: "E2E-THUMBNAILS", file: { name, mimeType: "application/octet-stream", buffer } });
  expect(succeeded(response), response.body.slice(0, 500)).toBe(true);
  return fileRow(response.json.response.id);
}
async function linkFor(session: Session, id: number, params: Params = {}) {
  const response = await session.api("/api/file/index.php", { f: id, ...params });
  return response.json?.result ? (response.json.response.url as string) : null;
}
const fetched = async (url: string) => Buffer.from(await (await fetch(url)).arrayBuffer());
function cli(...args: string[]) {
  const result = spawnSync(PHP_BINARY, ["bin/file-storage.php", ...args], { cwd: repoRoot, env: { ...process.env, ...APP_ENV }, encoding: "utf8" });
  return { status: result.status, output: result.stdout + result.stderr };
}

test("a picture is given smaller copies when it is uploaded, for whoever may see it and nobody else", async ({ asA, playwright, tenants: { a, b, password } }) => {
  const file = await upload(asA, a.assetTypeId, "Wide.png", png);
  expect(file).toMatchObject({ s3files_thumbnails: 3, s3files_meta_size: png.length });
  expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_path = 'uploads/E2E-THUMBNAILS'"), "a thumbnail isn't a file of its own").toHaveLength(1);
  expect(look(fs.readFileSync(path.join(folder, thumbKey(file, "small"))))).toMatchObject({ width: 400, height: 200, type: "image/png", corners: ["red", "blue", "red", "blue"] });

  for (const [size, width] of [["tiny", 400], ["small", 400], ["medium", 1000], ["large", 1200], ["nonsense", 1200], [null, 1200]] as const) {
    const url = (await linkFor(asA, file.s3files_id, size === null ? {} : { s: size }))!;
    expect(look(await fetched(url)).width, String(size)).toBe(width);
    expect(url.includes("&t="), "a link to the original is as it always was").toBe(width < 1200);
  }
  expect(look(await fetched((await linkFor(asA, file.s3files_id, { s: "small", d: 1 }))!)).width, "a download is always the original").toBe(1200);

  // Another business gets no link, and a link can't be turned into one to something else
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  expect(await linkFor(asB, file.s3files_id, { s: "small" })).toBeNull();
  const small = (await linkFor(asA, file.s3files_id, { s: "small" }))!;
  for (const forged of [small.replace("t=small", "t=medium"), small.replace("&t=small", ""), small.replace("t=small", "t[]=small"), small.replace("t=small", "t=../x"), (await linkFor(asA, file.s3files_id))! + "&t=small"]) {
    expect((await fetch(forged)).status, forged).toBe(403);
  }
  // Without the thumbnail, the original is shown
  fs.rmSync(path.join(folder, thumbKey(file, "small")));
  expect(look(await fetched(small)).width).toBe(1200);
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = '2020-01-01' WHERE s3files_id = ?", [file.s3files_id]);
  expect((await fetch((small)))!.status, "a deleted file's thumbnail can't be opened either").toBe(404);
});

test("pictures that need no thumbnail, or can't have one, are shown as they are", async ({ asA, tenants: { a } }) => {
  const portrait = await upload(asA, a.assetTypeId, "Turned.JPG", turned(jpeg));
  expect(look(fs.readFileSync(path.join(folder, thumbKey(portrait, "small", "jpg")))), "the way up it is shown").toMatchObject({ width: 200, height: 400, type: "image/jpeg", corners: ["red", "red", "blue", "blue"] });
  for (const [name, buffer, bits] of [
    ["Tiny.png", draw(100, 50, "imagepng($i);"), 0], ["Between.png", draw(800, 800, "imagepng($i);"), 1], ["Broken.jpg", Buffer.from("not a picture"), 0],
    ["Page.svg", Buffer.from("<svg xmlns='http://www.w3.org/2000/svg'/>"), null], ["Notes.pdf", Buffer.from("%PDF-1.4"), null],
  ] as const) {
    const file = await upload(asA, a.assetTypeId, name, buffer);
    expect(file.s3files_thumbnails, name).toBe(bits);
    if (!bits) expect((await fetched((await linkFor(asA, file.s3files_id, { s: "small" }))!)).equals(buffer), name).toBe(true);
  }
});

test("thumbnails move with their picture, and are removed with it", async ({ asA, tenants: { a } }) => {
  const file = await upload(asA, a.assetTypeId, "Moves.png", png);
  const moved = await admin.api("/api/server/fileStorageMove.php", { to: "S3", business: a.instanceId, kind: 3, minSize: 0.001, deleteSource: 1, after: file.s3files_id - 1 });
  expect(moved.json).toMatchObject({ response: { moved: 1, failed: [], notDeleted: [] } });
  expect(fs.readdirSync(path.join(folder, file.s3files_path)).filter((name) => name.startsWith(file.s3files_filename))).toEqual([]);
  const small = (await linkFor(asA, file.s3files_id, { s: "small" }))!;
  expect(small).toContain("/api/file/stream.php?");
  expect(look(await fetched(small)).width).toBe(400);
  expect((await fetch(small.replace("t=small", "t=medium"))).status).toBe(403);
  // Straight from the bucket, by a signed link to the thumbnail itself
  setConfig({ FILES_TRANSFER_MODE: "Direct" });
  expect(new URL((await linkFor(asA, file.s3files_id, { s: "medium" }))!).pathname).toBe(`/${BUCKET}/${thumbKey(file, "medium")}`);
  // Cloudflare is given the thumbnail to make smaller still
  setConfig({ CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN: "https://images.example.com" });
  expect(await linkFor(asA, file.s3files_id, { s: "tiny" })).toMatch(new RegExp(`^https://images\\.example\\.com/cdn-cgi/image/onerror=redirect,width=50,fit=scale-down/${FAKE_S3_URL}/${BUCKET}/${thumbKey(file, "small")}`));
  setConfig({ FILES_TRANSFER_MODE: "Server" });
  await fetch(`${FAKE_S3_URL}/${BUCKET}/${thumbKey(file, "small")}`, { method: "DELETE" });
  setConfig({ CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN: "" });
  expect(look(await fetched((await linkFor(asA, file.s3files_id, { s: "small" }))!)).width, "the original, as the thumbnail isn't there").toBe(1200);

  const back = await admin.api("/api/server/fileStorageMove.php", { to: "Local", business: a.instanceId, kind: 3, after: file.s3files_id - 1 });
  expect(back.json).toMatchObject({ response: { moved: 1 } });
  expect(fileRow(file.s3files_id).s3files_thumbnails, "to be made again").toBeNull();
  expect(cli("thumbnails")).toMatchObject({ status: 0, output: expect.stringContaining("1 pictures given thumbnails") });
  expect(fs.existsSync(path.join(folder, thumbKey(file, "small")))).toBe(true);
  dbQuery("UPDATE s3files SET s3files_meta_deleteOn = '2020-01-01' WHERE s3files_id = ?", [file.s3files_id]);
  cli("purge");
  expect(fs.readdirSync(path.join(folder, file.s3files_path)).filter((name) => name.startsWith(file.s3files_filename))).toEqual([]);
});

test("pictures stored before there were thumbnails are given them, and a public location gives public links to them", async ({ asA, tenants: { a } }) => {
  const saved = await admin.api("/api/server/storageLocationSave.php", { name: "E2E public", type: "S3", preset: "other", bucket: "e2e-thumbnails-public", key: "e2e", secret: "e2e", serverEndpoint: FAKE_S3_URL, delivery: "public", upload: "server", publicUrl: `${FAKE_S3_URL}/e2e-thumbnails-public` });
  setConfig({ FILES_STORAGE_KINDS: JSON.stringify({ 2: String(saved.json.response.storageLocations_id) }) });
  try {
    const picture = await upload(asA, a.assetTypeId, "Public.png", png, 2);
    const link = (await linkFor(asA, picture.s3files_id, { s: "small" }))!;
    expect(link).toBe(`${FAKE_S3_URL}/e2e-thumbnails-public/${thumbKey(picture, "small")}`);
    expect(look(await fetched(link)).width).toBe(400);
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'FILES_STORAGE_KINDS'");
  }

  const old = await upload(asA, a.assetTypeId, "Old.png", png);
  const gone = await upload(asA, a.assetTypeId, "Gone.png", png);
  fs.rmSync(path.join(folder, `${gone.s3files_path}/${gone.s3files_filename}.png`));
  dbQuery("UPDATE s3files SET s3files_thumbnails = NULL WHERE s3files_id IN (?, ?)", [old.s3files_id, gone.s3files_id]);
  expect(look(await fetched((await linkFor(asA, old.s3files_id, { s: "small" }))!)).width).toBe(1200);
  for (const task of ["", "nonsense", ["thumbnails"]]) expect(succeeded(await admin.api("/api/server/fileStorageTask.php", { task })), String(task)).toBe(false);
  expect(succeeded(await asA.api("/api/server/fileStorageTask.php", { task: "thumbnails" })), "server admins only").toBe(false);
  const made = await admin.api("/api/server/fileStorageTask.php", { task: "thumbnails", after: old.s3files_id - 1 });
  expect(made.json).toEqual({ result: true, response: { done: 1, failed: [{ id: gone.s3files_id, name: "Gone.png", reason: expect.stringContaining("Couldn't be read from Local") }], remaining: 0, after: gone.s3files_id } });
  expect(fileRow(old.s3files_id).s3files_thumbnails).toBe(3);
  expect(cli("thumbnails", "--all", "--limit=0")).toMatchObject({ status: 0 });
});
