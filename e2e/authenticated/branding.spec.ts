import { test, expect, dbQuery, mentions, newSession, Session } from "../tenants";
import { BASE_URL, TEST_USER } from "../env";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";

/**
 * White-label branding (server/branding.php, common/libs/Branding/branding.php): server-wide settings that replace
 * the AnthroRMS images and the login page's look. Empty settings must leave everything exactly as it was.
 */
const NOT_FOUND = "Oops! Page not found.";
type Row = { config_key: string; config_value: string | null };
const brandingRows = () => dbQuery<Row>("SELECT config_key, config_value FROM config WHERE config_key LIKE 'BRANDING\\_%' OR config_key = 'CSP_ENABLED'");
const stored = (key: string) => dbQuery<Row>("SELECT config_value FROM config WHERE config_key = ?", [key])[0]?.config_value;
function setConfig(values: Record<string, string>) {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
}

let admin: Session;
let visitor: Session;
let before: Row[];
test.beforeAll(async ({ playwright }) => {
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // The first page after logging in may pick a business for the super admin
  visitor = new Session(await playwright.request.newContext({ baseURL: BASE_URL })); // Not logged in
  before = brandingRows();
});
test.beforeEach(() => {
  dbQuery("DELETE FROM config WHERE config_key LIKE 'BRANDING\\_%'");
  dbQuery("DELETE FROM brandingImages");
});
test.afterAll(() => {
  dbQuery("DELETE FROM config WHERE config_key LIKE 'BRANDING\\_%' OR config_key = 'CSP_ENABLED'");
  for (const row of before) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [row.config_key, row.config_value]);
});
const save = (session: Session, values: Record<string, string>) =>
  session.request.post("/server/branding.php", { form: { changingBranding: "true", ...values }, maxRedirects: 0 });

test("with nothing set, the login page and the app look exactly as they always have", async () => {
  const login = await visitor.page("/login/");
  expect(login.body).toContain(`<a href="${BASE_URL}/login/?"><img src="${BASE_URL}/static-assets/img/login/logo.svg" style="height:5em; margin-bottom: 15px; margin-top: 10px;" id="bCMSLogoHeader"/></a>`);
  expect(login.body).toContain(`<a style="margin-right: 15px;" href="https://github.com/itsitrio/adam-rms">About</a>`);
  expect(login.body, "the default project name").toContain("<title>AnthroRMS</title>");
  const logo = await visitor.request.get("/static-assets/img/login/logo.svg");
  expect(await logo.text(), "the default login logo is AnthroRMS's wordmark").toContain("<title>AnthroRMS</title>");
  expect(login.body, "the version number").toMatch(/<div class="col-4">\s*\S[^<]*<\/div>/);
  expect(login.body, "the box is in the centre, as it always was").toContain("\t<body>\n");
  for (const absent of ['id="loginHeading"', 'id="loginMessage"', 'id="loginExtraLink"', 'rel="icon"', "animation: none", "brandingPreviewBanner", "loginLayout"]) expect(login.body, absent).not.toContain(absent);

  const app = await admin.page("/server/config.php");
  expect(app.body).toMatch(new RegExp(`<img src="${BASE_URL}/static-assets/img/logoicon(-white)?\\.png" alt="AnthroRMS Logo" class="brand-image" style="object-fit: contain;">`));
  expect(app.body).toContain('<span class="brand-text font-weight-light">AnthroRMS</span>');
  expect(app.body, "the footer keeps Bithell Studios' copyright and credits AdamRMS").toMatch(/Bithell Studios Ltd<\/a>; &copy; 2026[\s\S]*AnthroRMS is based on <a href="https:\/\/github\.com\/adam-rms\/adam-rms">AdamRMS<\/a>\.<\/span>/);
  expect(app.body).toContain(`<link rel="apple-touch-icon" sizes="57x57" href="${BASE_URL}/static-assets/img/icons/apple-icon-57x57.png">`);
  expect(app.body).toContain(`<link rel="icon" type="image/png" sizes="16x16" href="${BASE_URL}/static-assets/img/icons/favicon-16x16.png">`);
});

test("server/branding.php and its preview are only for server admins, who can save every setting", async ({ asA, tenants: { a } }) => {
  for (const url of ["/server/branding.php", "/server/brandingPreview.php"]) {
    expect(mentions(await asA.page(url), NOT_FOUND), url).toBe(true);
    const control = await admin.page(url);
    expect(control.status, url).toBe(200);
    expect(mentions(control, NOT_FOUND), `${url} control`).toBe(false);
  }
  await save(asA, { BRANDING_LOGIN_HEADING: "E2E not allowed" });
  expect(stored("BRANDING_LOGIN_HEADING"), "a business admin can't change branding").toBeUndefined();
  expect(mentions(await admin.page("/server/config.php"), 'name="BRANDING_LOGIN_HEADING"'), "the configuration page leaves branding to its own page").toBe(false);

  const img = (name: string) => `https://images.example.com/e2e/${name}.png`;
  const values = {
    BRANDING_LOGIN_LOGO: img("logo"), BRANDING_ICON: img("icon"), BRANDING_ICON_DARK: "/static-assets/img/logo.png",
    BRANDING_FAVICON: img("favicon"), BRANDING_APP_ICON: "", BRANDING_LOGIN_BACKGROUND: "https://cdn.example.org:8443/e2e/bg.jpg?v=1&x=2",
    BRANDING_LOGIN_BACKGROUND_COLOUR: "#1A2B3C", BRANDING_LOGIN_HEADING: "Welcome to E2E Rentals", BRANDING_LOGIN_MESSAGE: "Ask the office for an account",
    BRANDING_LOGIN_LINK_TEXT: "Help", BRANDING_LOGIN_LINK_URL: "https://help.example.com/", BRANDING_LOGIN_ABOUT_URL: "", BRANDING_LOGIN_VERSION: "Hide",
    BRANDING_EMAIL_LOGO: img("email"), BRANDING_LABEL_LOGO: img("label"),
  };
  const saved = await save(admin, values);
  expect(saved.status(), (await saved.text()).slice(0, 500)).toBe(302);
  expect(stored("BRANDING_LOGIN_BACKGROUND_COLOUR"), "colours are stored in lower case").toBe("#1a2b3c");
  expect(stored("ROOTURL"), "the other settings are left alone").toBe(BASE_URL);
  const page = await admin.page("/server/branding.php");
  expect(page.body).toContain(`value="${img("logo")}"`);

  const login = await visitor.page("/login/");
  expect(login.body).toContain(`<img src="${img("logo")}" alt="AnthroRMS" style="max-height:5em; max-width: 100%;`);
  expect(login.body).toContain('<h4 id="loginHeading" class="mb-2">Welcome to E2E Rentals</h4>');
  expect(login.body).toContain('<p id="loginMessage" class="text-muted">Ask the office for an account</p>');
  expect(login.body).toContain('href="https://help.example.com/" target="_blank" rel="noopener" id="loginExtraLink">Help</a>');
  expect(login.body, "an empty About address hides the link").not.toContain(">About</a>");
  expect(login.body).toMatch(/<div class="col-4">\s*<\/div>/);
  expect(login.body).toContain("background-color: #1a2b3c;");
  expect(login.body).toContain(String.raw`url("https\3A \2F \2F cdn\2E example\2E org\3A 8443\2F e2e\2F bg\2E jpg\3F v\3D 1\26 x\3D 2")`);
  expect(login.body, "no home screen icon of its own: the favicon is used").toContain(`<link rel="apple-touch-icon" href="${img("favicon")}">`);
  expect(login.body).toContain(`<link rel="icon" href="${img("favicon")}">`);
  expect(login.body, "the sign-up button's icon").not.toContain("/static-assets/img/logoicon.png");

  const app = await admin.page("/server/config.php");
  expect(app.body).toMatch(new RegExp(`<img src="(${img("icon").replace(/\./g, "\\.")}|${BASE_URL}/static-assets/img/logo\\.png)" alt="AnthroRMS Logo" class="brand-image" style="object-fit: contain;">`));
  expect(app.body, "the dark icon is a path on this site, given the root URL").toContain(JSON.stringify(`${BASE_URL}/static-assets/img/logo.png`).replace(/\//g, "\\/"));
  expect(app.body).toContain(`<link rel="icon" href="${img("favicon")}">`);
  expect(app.body).not.toContain("apple-icon-57x57.png");

  const labels = await asA.page(`/maintenance/barcodePrint.php?ids=${a.assetId}&numStickers=8&adamrmslogo=1&type=printout`);
  expect(labels.body).toContain(`<img src="${img("label")}" style="height: 60px;" />`);

  // The preview is the login page with the saved branding, and says it is a preview
  const preview = await admin.page("/server/brandingPreview.php");
  expect(preview.body).toContain('id="brandingPreviewBanner"');
  expect(preview.body).toContain("Welcome to E2E Rentals");

  // With the Content-Security-Policy on, the images' sites are allowed, once each, and nothing else changes
  setConfig({ CSP_ENABLED: "Enabled" });
  const response = await (await admin.request.get("/server/config.php")).headers()["content-security-policy"];
  const imgSrc = response.split(";").find((part) => part.startsWith("img-src"))!.split(" ");
  expect(imgSrc).toEqual(expect.arrayContaining(["'self'", "https://images.example.com", "https://cdn.example.org:8443"]));
  expect(imgSrc.filter((origin) => origin === "https://images.example.com")).toHaveLength(1);
});

test("hostile values are refused when saved, and made harmless if they reach the database another way", async () => {
  const refused: Record<string, string> = {
    BRANDING_LOGIN_BACKGROUND: `https://example.com/bg.png");}body{display:none}/*`,
    BRANDING_LOGIN_LOGO: "javascript:alert(1)",
    BRANDING_ICON: "data:image/svg+xml,<svg onload=alert(1)>",
    BRANDING_FAVICON: "//evil.example.com/favicon.png",
    BRANDING_EMAIL_LOGO: "https://example.com/a b.png",
    BRANDING_LABEL_LOGO: "https://example.com/it's.png",
    BRANDING_LOGIN_LINK_URL: "javascript://example.com/%0Aalert(1)",
    BRANDING_LOGIN_ABOUT_URL: "ftp://example.com/",
    BRANDING_LOGIN_BACKGROUND_COLOUR: "red;background:url(https://evil.example.com)",
  };
  for (const [key, value] of Object.entries(refused)) {
    const response = await save(admin, { [key]: value });
    expect(response.status(), key).toBe(200);
    const body = await response.text();
    expect(body, key).toContain("Could not save");
    expect(body, key).toMatch(new RegExp(`id="config-${key}"[^>]*is-invalid|is-invalid[^>]*id="config-${key}"`));
    expect(stored(key), key).toBeUndefined();
  }
  // The box keeps what was typed, escaped, so it can be corrected
  const kept = await (await save(admin, { BRANDING_LOGIN_BACKGROUND: `https://example.com/bg.png"><script>alert(1)</script>` })).text();
  expect(kept).toContain('value="https://example.com/bg.png&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"');

  // Text is any text, and is escaped where it's shown
  expect((await save(admin, { BRANDING_LOGIN_HEADING: `<script>alert("e2e")</script>`, BRANDING_LOGIN_MESSAGE: `"><img src=x onerror=alert(1)>` })).status()).toBe(302);
  const login = await visitor.page("/login/");
  expect(login.body).toContain("&lt;script&gt;alert(&quot;e2e&quot;)&lt;/script&gt;");
  expect(login.body).toContain("&quot;&gt;&lt;img src=x onerror=alert(1)&gt;");
  expect(login.body).not.toContain(`<script>alert("e2e")`);

  // Values put straight into the database are checked again when shown: the built-in look instead
  setConfig({
    BRANDING_LOGIN_BACKGROUND: `https://example.com/bg.png");}body{display:none}/*`, BRANDING_LOGIN_LOGO: "javascript:alert(1)",
    BRANDING_LOGIN_ABOUT_URL: "javascript:alert(1)", BRANDING_LOGIN_LINK_TEXT: "Bad", BRANDING_LOGIN_LINK_URL: "javascript:alert(1)",
    BRANDING_LOGIN_BACKGROUND_COLOUR: "red;}body{display:none", BRANDING_ICON: `x" onerror="alert(1)`,
  });
  const fallback = await visitor.page("/login/");
  expect(fallback.body).not.toMatch(/(href|src)="javascript:/);
  expect(fallback.body).not.toContain("display:none");
  expect(fallback.body).toContain(`${BASE_URL}/static-assets/img/login/logo.svg`);
  expect(fallback.body).not.toContain('id="loginExtraLink"');
  expect(fallback.body).not.toContain("animation: none");
  expect((await admin.page("/server/config.php")).body).not.toContain('x" onerror');
});

// A 1x1 PNG, and an SVG that carries script (an SVG may: it is only ever shown as an image, and sent so nothing in it can run)
const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
const SVG = Buffer.from(`<?xml version="1.0"?>\n<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" onload="alert(1)"><script>alert(2)</script><rect width="10" height="10"/></svg>`);
const UPLOADED = /^\/api\/branding\/image\.php\?i=[a-f0-9]{32}$/;
const upload = (session: Session, buffer: Buffer, name = "logo.png", mimeType = "image/png") => session.upload("/api/branding/upload.php", { file: { name, mimeType, buffer } });
const images = () => dbQuery<{ token: string; deleted: number; kept: number }>("SELECT brandingImages_token AS token, brandingImages_deleted AS deleted, brandingImages_data IS NOT NULL AS kept FROM brandingImages ORDER BY brandingImages_id");

test("images are uploaded by server admins only, shown to everyone, and released once nothing uses them", async ({ asA }) => {
  // Who may upload, and what
  expect((await upload(asA, PNG)).json, "a business admin").toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect((await upload(visitor, PNG)).json?.result, "a visitor").toBe(false);
  expect(images()).toEqual([]);
  const refused: [string, Buffer, string][] = [
    ["a web page named like a picture", Buffer.from("<html><body><script>alert(1)</script></body></html>"), "NOT-AN-IMAGE"],
    ["something that only starts like a PNG", Buffer.concat([PNG.subarray(0, 8), Buffer.from("not a picture")]), "NOT-AN-IMAGE"],
    ["an SVG inside a web page", Buffer.from(`<html><svg xmlns="http://www.w3.org/2000/svg"></svg></html>`), "NOT-AN-IMAGE"],
    ["more than 4MB", Buffer.concat([PNG, Buffer.alloc(4 * 1024 * 1024)]), "TOO-LARGE"],
  ];
  for (const [what, buffer, code] of refused) expect((await upload(admin, buffer)).json, what).toMatchObject({ result: false, error: { code } });
  expect((await admin.api("/api/branding/upload.php")).json, "no file").toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(images()).toEqual([]);

  // The kind of image comes from the file itself, whatever it is called
  const first = await upload(admin, PNG, "really-a-png.svg", "image/svg+xml");
  expect(first.json).toMatchObject({ result: true, response: { type: "image/png", size: PNG.length } });
  const logo: string = first.json.response.path;
  expect(logo).toMatch(UPLOADED);
  const svg: string = (await upload(admin, SVG, "logo.svg", "image/svg+xml")).json.response.path;
  expect(svg).toMatch(UPLOADED);

  // Anyone can fetch an uploaded image, with no session, and it can be kept for good; nothing in it can run
  const served = await visitor.request.get(logo);
  expect(served.status()).toBe(200);
  expect(Buffer.compare(await served.body(), PNG), "the same bytes come back").toBe(0);
  expect(served.headers()).toMatchObject({ "content-type": "image/png", "x-content-type-options": "nosniff", "cache-control": "public, max-age=31536000, immutable" });
  const servedSvg = await visitor.request.get(svg);
  expect(servedSvg.headers()["content-type"]).toBe("image/svg+xml");
  expect(servedSvg.headers()["content-security-policy"]).toContain("sandbox");
  expect(servedSvg.headers()["content-security-policy"]).toContain("default-src 'none'");
  expect((await visitor.request.get(logo, { headers: { "If-None-Match": served.headers()["etag"] } })).status()).toBe(304);
  for (const unknown of ["0".repeat(32), "nope", `${logo.split("=")[1]}' OR '1'='1`]) expect((await visitor.request.get("/api/branding/image.php", { params: { i: unknown } })).status(), unknown).toBe(404);

  // Saved in a setting, it is what the login page shows; the upload that wasn't saved is released
  expect((await save(admin, { BRANDING_LOGIN_LOGO: logo })).status()).toBe(302);
  expect((await visitor.page("/login/")).body).toContain(`<img src="${BASE_URL}${logo}" alt="AnthroRMS" style="max-height:5em;`);
  expect(images().map((image) => [image.deleted, image.kept])).toEqual([[0, 1], [1, 0]]);
  expect((await visitor.request.get(svg)).status(), "the unsaved upload is gone").toBe(404);
  const again = await save(admin, { BRANDING_ICON: svg });
  expect(again.status(), "a released image can't be saved").toBe(200);
  expect(await again.text()).toContain("That uploaded image is no longer stored. Upload it again.");
  expect(stored("BRANDING_ICON")).toBeUndefined();
  expect((await visitor.request.get(logo)).status(), "a refused save releases nothing").toBe(200);

  // Replacing it releases the old one: its record stays, the file goes
  const replacement: string = (await upload(admin, PNG)).json.response.path;
  expect((await save(admin, { BRANDING_LOGIN_LOGO: replacement, BRANDING_FAVICON: replacement })).status()).toBe(302);
  expect((await visitor.request.get(logo)).status()).toBe(404);
  expect((await visitor.request.get(replacement)).status()).toBe(200);
  // ...and clearing the last setting that uses one releases it too
  expect((await save(admin, { BRANDING_LOGIN_LOGO: "" })).status()).toBe(302);
  expect((await visitor.request.get(replacement)).status(), "the favicon still uses it").toBe(200);
  expect((await save(admin, { BRANDING_FAVICON: "" })).status()).toBe(302);
  expect((await visitor.request.get(replacement)).status()).toBe(404);
  expect(images().map((image) => [image.deleted, image.kept])).toEqual([[1, 0], [1, 0], [1, 0]]);
});

test.describe("login page layouts", () => {
  const layouts: [string, string][] = [
    ["Box in the centre", "centre"], ["Box on the left", "left"], ["Box on the right", "right"], ["Panel on the left", "panel-left"], ["Panel on the right", "panel-right"],
  ];
  test("a layout is saved from the branding page, and only the ones on offer", async () => {
    const page = await admin.page("/server/branding.php");
    for (const [option] of layouts) expect(page.body, option).toContain(`>${option}</option>`);
    expect((await save(admin, { BRANDING_LOGIN_LAYOUT: "Panel on the right" })).status()).toBe(302);
    expect((await visitor.page("/login/")).body).toContain('<body class="loginLayout-panel-right">');
    expect((await save(admin, { BRANDING_LOGIN_LAYOUT: `"><script>alert(1)</script>` })).status(), "not a layout").toBe(200);
    expect(stored("BRANDING_LOGIN_LAYOUT")).toBe("Panel on the right");
    // A value that reached the database another way is the centred box, and never part of the page
    setConfig({ BRANDING_LOGIN_LAYOUT: `x" onload="alert(1)` });
    const fallback = await visitor.page("/login/");
    expect(fallback.body).toContain("\t<body>\n");
    expect(fallback.body).not.toContain("loginLayout");
  });

  test("each puts the login box where it says on a computer, and in the centre on a phone", async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    await cacheCdn(context);
    const page = await context.newPage();
    const box = async () => (await page.locator("#masterBox").boundingBox())!;
    let halfWay = 0; // Where the middle of the centred box is, down the page
    for (const [option, layout] of layouts) {
      setConfig({ BRANDING_LOGIN_LAYOUT: option });
      await page.goto("/login/");
      const { x, y, width, height } = await box();
      const middle = x + width / 2;
      if (layout === "centre") {
        expect(Math.abs(middle - 640), option).toBeLessThan(2);
        halfWay = y + height / 2;
      }
      else if (layout.endsWith("left")) expect(x + width, option).toBeLessThan(640);
      else expect(x, option).toBeGreaterThan(640);
      await expect(page.locator("#passwordInput"), option).toBeVisible();
      if (layout.startsWith("panel")) {
        // The panel is the whole height of the page and flush with its side; the links sit at its foot
        const panel = (await page.locator("#masterRow > div").boundingBox())!;
        expect([Math.round(panel.y), Math.round(panel.height)], option).toEqual([0, 800]);
        expect(Math.round(layout.endsWith("left") ? panel.x : panel.x + panel.width), option).toBe(layout.endsWith("left") ? 0 : 1280);
        const footer = (await page.locator(".footer").boundingBox())!;
        expect([Math.round(footer.x), Math.round(footer.width)], option).toEqual([Math.round(panel.x), Math.round(panel.width)]);
      } else expect(Math.abs(y + height / 2 - halfWay), `${option} is as far down as the centred box`).toBeLessThan(2);
    }
    // On a phone every layout is the box in the centre (the last layout, a panel, is still set)
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto("/login/");
    const phone = await box();
    expect(Math.abs(phone.x + phone.width / 2 - 195)).toBeLessThan(2);
    expect(phone.width).toBeGreaterThan(300);
    await context.close();
  });
});

test("the branding page previews each image as it is typed, on light and dark backgrounds", async ({ browser }) => {
  const state = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  const context = await browser.newContext();
  await cacheCdn(context);
  await context.addCookies(state.cookies);
  const page = await context.newPage();
  await page.goto("/server/branding.php");
  const preview = (key: string) => page.locator(`.brandingField[data-key="${key}"] .brandingPreview img`);
  await expect(preview("BRANDING_ICON")).toHaveAttribute("src", `${BASE_URL}/static-assets/img/logoicon.png`);
  await expect(preview("BRANDING_ICON_DARK")).toHaveAttribute("src", `${BASE_URL}/static-assets/img/logoicon-white.png`);
  await expect(page.locator('.brandingField[data-key="BRANDING_LOGIN_BACKGROUND"] .brandingPreviewNone')).toBeVisible();
  // The dark icon follows the light one until it has its own; a path on this site is shown from it
  await page.locator("#config-BRANDING_ICON").fill("/static-assets/img/logosmall.png");
  await expect(preview("BRANDING_ICON_DARK")).toHaveAttribute("src", `${BASE_URL}/static-assets/img/logosmall.png`);
  await expect(preview("BRANDING_ICON_DARK")).toBeVisible();
  // An image that can't be loaded says so
  await page.locator("#config-BRANDING_LABEL_LOGO").fill("/static-assets/img/e2e-no-such-image.png");
  await expect(page.locator('.brandingField[data-key="BRANDING_LABEL_LOGO"] .brandingPreviewError')).toBeVisible();
  await page.locator("#config-BRANDING_LABEL_LOGO").fill("");
  await expect(preview("BRANDING_LABEL_LOGO")).toHaveAttribute("src", `${BASE_URL}/static-assets/img/logosmall.png`);
  await expect(page.locator('.brandingField[data-key="BRANDING_LABEL_LOGO"] .brandingPreviewError')).toBeHidden();
  // Uploading stores the image and puts its path in the box, with its preview; a refusal is said beside the box
  const label = page.locator('.brandingField[data-key="BRANDING_LABEL_LOGO"]');
  await label.locator("input[type=file]").setInputFiles({ name: "label.png", mimeType: "image/png", buffer: PNG });
  await expect(label.locator(".brandingUploadStatus")).toHaveText("Uploaded. Save to start using it.");
  const uploaded = await page.locator("#config-BRANDING_LABEL_LOGO").inputValue();
  expect(uploaded).toMatch(UPLOADED);
  await expect(preview("BRANDING_LABEL_LOGO")).toHaveAttribute("src", BASE_URL + uploaded);
  await expect(preview("BRANDING_LABEL_LOGO")).toBeVisible();
  const favicon = page.locator('.brandingField[data-key="BRANDING_FAVICON"]');
  await favicon.locator("input[type=file]").setInputFiles({ name: "favicon.png", mimeType: "image/png", buffer: Buffer.from("not an image") });
  await expect(favicon.locator(".brandingUploadStatus")).toHaveText("Choose a PNG, JPEG, GIF, WebP, ICO or SVG image");
  await expect(page.locator("#config-BRANDING_FAVICON")).toHaveValue("");
  // The cross empties a box, back to the built-in image
  await page.locator('.brandingField[data-key="BRANDING_ICON"] .brandingClear').click();
  await expect(page.locator("#config-BRANDING_ICON")).toHaveValue("");
  await expect(preview("BRANDING_ICON")).toHaveAttribute("src", `${BASE_URL}/static-assets/img/logoicon.png`);
  await page.locator("#config-BRANDING_ICON").fill("/static-assets/img/logosmall.png");
  // The sketch of the login page follows the layout chosen
  const sketch = page.locator("#brandingLayoutSketch > div");
  await expect(sketch).toHaveCSS("border-radius", "3px");
  await page.locator("#config-BRANDING_LOGIN_LAYOUT").selectOption("Panel on the right");
  await expect(sketch).toHaveCSS("top", "0px");
  await expect(sketch).toHaveCSS("border-radius", "0px");
  // Saving stores what was typed, and comes back saying so
  await Promise.all([page.waitForNavigation(), page.locator("#brandingForm input[type='submit']").click()]);
  await expect(page.getByText("Saved. Branding is shown")).toBeVisible();
  expect(stored("BRANDING_ICON")).toBe("/static-assets/img/logosmall.png");
  expect(stored("BRANDING_LABEL_LOGO")).toBe(uploaded);
  expect(stored("BRANDING_LOGIN_LAYOUT")).toBe("Panel on the right");
  await context.close();
});
