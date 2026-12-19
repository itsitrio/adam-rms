import { test, expect, mentions, newSession, type Session } from "../tenants";
import { BASE_URL, TEST_USER } from "../env";
import { loggedInState } from "../fixtures";

/**
 * The in-app help (src/help/, common/libs/Help/Help.php): the documentation's pages shown inside the app, the "?"
 * link to the help for the page being shown, and the server administration pages, which only server admins see.
 * A's full-access user has no server permission but USE-DEV, which every user has on a development server.
 */

let admin: Session;
test.beforeAll(async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  admin = await newSession(request, TEST_USER.email, TEST_USER.password);
  // A super admin's first page, before a business is chosen, sends them to server/instances.php once and picks one
  await admin.page("/");
});

const NOT_FOUND = "Oops! Page not found.";

test("a help page shows its text, with its menu, for a business user", async ({ asA }) => {
  const response = await asA.page("/help/?page=user-guide/assets/maintenance");
  expect(response.status).toBe(200);
  expect(response.body).toContain('data-help-page="user-guide/assets/maintenance"');
  expect(response.body).toMatch(/<h1 id="maintenance">Maintenance<\/h1>/);
  // A Docusaurus admonition is drawn as a callout, with its title
  expect(response.body).toMatch(/<div class="callout callout-info help-admonition help-admonition-note"><p class="help-admonition-title"><strong>Permissions Required<\/strong>/);
  // Links to other pages open them in the help; pictures come from help/file.php
  expect(response.body).toContain('href="' + BASE_URL + '/help/?page=user-guide/assets/assets"');
  expect(response.body).toContain('src="' + BASE_URL + "/help/file.php?path=static/img/tutorial/assets/maintenance-new.png");
  // The menu, with this page marked
  expect(response.body).toMatch(/<a href="[^"]*\/help\/\?page=user-guide\/assets\/maintenance" class="active" aria-current="page">Maintenance<\/a>/);
});

test("pictures say their size, so a link to a heading below them lands on it", async ({ asA }) => {
  const response = await asA.page("/help/?page=user-guide/account");
  expect(response.status).toBe(200);
  const images = response.body.match(/<img [^>]*help-image[^>]*>/g) ?? [];
  expect(images.length).toBeGreaterThan(0);
  for (const image of images) expect(image).toMatch(/ width="\d+" height="\d+"/);
});

test("help/ with no page opens the introduction", async ({ asA }) => {
  const response = await asA.page("/help/");
  expect(response.status).toBe(200);
  expect(response.body).toContain('data-help-page="user-guide/intro"');
});

test("the server administration pages are only for users with a server permission", async ({ asA }) => {
  const forBusinessUser = await asA.page("/help/?page=hosting/intro");
  expect(forBusinessUser.status).toBe(404);
  expect(mentions(forBusinessUser, NOT_FOUND)).toBe(true);
  expect((await asA.page("/help/")).body).not.toContain("Server administration");

  const forAdmin = await admin.page("/help/?page=hosting/intro");
  expect(forAdmin.status, "control: the super admin can").toBe(200);
  expect(forAdmin.body).toContain('data-help-page="hosting/intro"');
  expect(forAdmin.body).toContain("Server administration");
  // MDX import lines are the website's, not text
  expect(forAdmin.body).not.toContain("import Tabs from");
});

test("a link from a user guide page to a server administration page is plain text for a business user", async ({ asA }) => {
  // intro.md links to hosting/configuration-reference
  expect((await asA.page("/help/?page=user-guide/intro")).body).not.toContain("/help/?page=hosting/");
  expect((await admin.page("/help/?page=user-guide/intro")).body, "control: a link for the super admin").toContain("/help/?page=hosting/configuration-reference");
});

test("a page that doesn't exist, or a path out of the documentation, is not found", async ({ asA }) => {
  for (const page of ["user-guide/not-a-page", "../../composer", "user-guide/../../../composer", "contributor/intro", "/etc/passwd"]) {
    const response = await asA.page("/help/?page=" + encodeURIComponent(page));
    expect(response.status, page).toBe(404);
  }
});

test("?for= sends the app page's help, or the introduction when it has none", async ({ asA }) => {
  for (const [appPage, helpPage] of [
    ["maintenance/job.php", "user-guide/assets/maintenance"],
    ["maintenance/", "user-guide/assets/maintenance"],
    ["index.php", "user-guide/dashboard"],
    ["not/a/page.php", "user-guide/intro"],
  ]) {
    const response = await asA.request.get("/help/?for=" + appPage, { maxRedirects: 0 });
    expect(response.status(), appPage).toBe(302);
    expect(response.headers()["location"], appPage).toBe(BASE_URL + "/help/?page=" + helpPage);
  }
});

test("help/file.php serves the documentation's pictures and nothing else", async ({ asA, playwright }) => {
  const picture = await asA.request.get("/help/file.php?path=static/img/tutorial/assets/maintenance-new.png");
  expect(picture.status()).toBe(200);
  expect(picture.headers()["content-type"]).toBe("image/png");
  for (const path of [
    "static/../../composer.json",
    "docs/user-guide/intro.md",
    "static/img/../../../src/common/head.php",
    "/etc/passwd",
    "static/img/not-there.png",
    "../website/static/img/logo.svg",
  ]) {
    expect((await asA.request.get("/help/file.php?path=" + encodeURIComponent(path))).status(), path).toBe(404);
  }
  // Only for people who are logged in
  const anonymous = await playwright.request.newContext({ baseURL: BASE_URL });
  expect((await anonymous.get("/help/file.php?path=static/img/tutorial/assets/maintenance-new.png")).status()).toBe(403);
  await anonymous.dispose();
});

test.describe("in the browser", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser }) => {
    state = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  });

  test("the ? in the top bar opens the help for the page being shown", async ({ page }) => {
    await page.context().addCookies(state.cookies);
    await page.goto("/maintenance/", { waitUntil: "domcontentloaded" });
    await page.locator("#help-link").click();
    await page.waitForURL(/\/help\/\?page=user-guide\/assets\/maintenance$/, { waitUntil: "domcontentloaded" });
    await expect(page.locator("#help-content h1")).toHaveText("Maintenance");
    await expect(page.locator("#helpMenuLink")).toHaveClass(/active/);
    // Its pictures load
    const image = page.locator("#help-content img").first();
    await image.scrollIntoViewIfNeeded();
    await expect.poll(() => image.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBe(true);
  });

  test("a link to a heading on another help page scrolls to it", async ({ page }) => {
    await page.context().addCookies(state.cookies);
    await page.goto("/help/?page=user-guide/assets/maintenance", { waitUntil: "domcontentloaded" });
    await page.locator('#help-content a[href*="page=user-guide/account#notifications"]').click();
    await page.waitForURL(/page=user-guide\/account#notifications$/, { waitUntil: "domcontentloaded" });
    await expect(page.locator("#notifications")).toBeInViewport();
  });
});
