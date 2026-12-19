import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { dbQuery, expect, newSession, test } from "../tenants";
import { THEME_CHOICES, THEME_COLOURS, THEMES } from "../themes";

/**
 * The account page's theme picker, the theme API (account/theme.php) and what a stored theme does to a page.
 * Whether each theme's pages are readable is authenticated/theme-audit.spec.ts's job.
 */

type Stored = { users_theme: string | null; users_dark_mode: number };
function stored(userId: number): Stored {
  const [row] = dbQuery<Stored>("SELECT users_theme, users_dark_mode FROM users WHERE users_userid = ?", [userId]);
  return { users_theme: row.users_theme, users_dark_mode: Number(row.users_dark_mode) };
}

/** Back to Light, as before themes: users_theme NULL, users_dark_mode 0 */
function reset(userId: number) {
  dbQuery("UPDATE users SET users_theme = NULL, users_dark_mode = 0 WHERE users_userid = ?", [userId]);
}

/** What a page showed as it opened: the theme when <body> started, before anything in it was drawn */
async function recordFirstTheme(page: Page) {
  await page.addInitScript(() => {
    new MutationObserver((_, observer) => {
      if (!document.body) return;
      (window as any).__firstTheme = document.documentElement.getAttribute("data-theme");
      observer.disconnect();
    }).observe(document, { childList: true, subtree: true });
  });
}

async function shown(page: Page) {
  return page.evaluate(() => ({
    theme: document.documentElement.getAttribute("data-theme"),
    choice: document.documentElement.getAttribute("data-theme-choice"),
    darkMode: document.body.classList.contains("dark-mode"),
    themed: document.body.classList.contains("themed"),
    navbarDark: document.querySelector(".main-header")!.classList.contains("navbar-dark"),
  }));
}

async function openPicker(page: Page) {
  await page.goto("/user.php");
  await page.locator('a.nav-link[href="#theme"]').click();
  await expect(page.locator("#theme-picker")).toBeVisible();
}

const swatch = (page: Page, choice: string) => page.locator(`#theme-picker .theme-swatch[data-theme-choice="${choice}"]`);

test("the picker offers each colour once, with its versions together, and Match my device first", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  reset(a.users.full.id);
  await login(page, a.users.full.email, password);
  await openPicker(page);
  const offered = await page.locator("#theme-picker .theme-colour").evaluateAll((colours) => colours.map((c) => [
    c.getAttribute("data-theme-colour"),
    c.querySelector(".theme-colour-name")!.textContent!.trim(),
    [...c.querySelectorAll(".theme-swatch")].map((s) => [s.getAttribute("data-theme-choice"), s.querySelector(".theme-swatch-name")!.textContent!.trim(), s.getAttribute("aria-label")]),
  ]));
  expect(offered.map(([colour]) => colour)).toEqual(["standard", "ash", "midnight", "forest", "dusk", "crimson", "sepia", "mint", "rose"]);
  expect(offered).toEqual(Object.entries(THEME_COLOURS).map(([colour, name]) => [colour, name,
    Object.entries(THEME_CHOICES).filter(([, choice]) => choice.colour === colour).map(([key, choice]) => [key, choice.label, choice.name])]));
  // Every choice once, Match my device first, and each colour has its Match my device, a light and a dark version
  expect(offered.flatMap(([, , choices]) => (choices as string[][]).map(([key]) => key))).toEqual(Object.keys(THEME_CHOICES));
  expect((offered[0][2] as string[][]).map(([key]) => key)).toEqual(["device", "light", "dark", "black"]);
  for (const [colour, , choices] of offered.slice(1)) {
    expect((choices as string[][]).map(([, label]) => label), colour as string).toEqual(["Match my device", "Light", "Dark"]);
  }
  // A user who never chose has Light, as before
  await expect(swatch(page, "light")).toHaveAttribute("aria-pressed", "true");
  await expect(page.locator('#theme-picker .theme-swatch[aria-pressed="true"]')).toHaveCount(1);
});

test("a theme chosen on the account page shows at once, is saved, and follows the user to another business but not to other users", async ({ page, browser, tenants: { a, b, sharedUser, password } }) => {
  await cacheCdn(page.context());
  reset(sharedUser.id);
  reset(a.users.full.id);
  try {
    await login(page, sharedUser.email, password);
    expect(await (await page.request.post("/api/instances/switch.php", { form: { instances_id: String(a.instanceId) } })).json()).toMatchObject({ result: true });
    await openPicker(page);

    await swatch(page, "midnight").click();
    // Shown straight away, without reloading
    await expect(page.locator("html")).toHaveAttribute("data-theme", "midnight");
    await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
    await expect(swatch(page, "midnight")).toHaveAttribute("aria-pressed", "true");
    await expect(swatch(page, "light")).toHaveAttribute("aria-pressed", "false");
    await expect.poll(() => stored(sharedUser.id)).toEqual({ users_theme: "midnight", users_dark_mode: 1 });

    await page.reload();
    expect(await shown(page)).toEqual({ theme: "midnight", choice: "midnight", darkMode: true, themed: true, navbarDark: true });
    await page.locator('a.nav-link[href="#theme"]').click();
    await expect(swatch(page, "midnight")).toHaveAttribute("aria-pressed", "true");

    // A light colour theme: not AdminLTE's dark mode, but still themed
    await swatch(page, "sepia").click();
    await expect(page.locator("html")).toHaveAttribute("data-theme", "sepia");
    await expect(page.locator("body")).not.toHaveClass(/\bdark-mode\b/);
    await expect(page.locator("body")).toHaveClass(/\bthemed\b/);
    await expect(page.locator(".main-header")).toHaveClass(/\bnavbar-white\b/);
    await expect.poll(() => stored(sharedUser.id)).toEqual({ users_theme: "sepia", users_dark_mode: 0 });

    // It's the user's, not the business's: the same in business B
    expect(await (await page.request.post("/api/instances/switch.php", { form: { instances_id: String(b.instanceId) } })).json()).toMatchObject({ result: true });
    await page.goto("/");
    expect((await shown(page)).theme).toBe("sepia");

    // Business A's other user still has Light
    const other = await browser.newContext({ baseURL: BASE_URL });
    const otherPage = await other.newPage();
    await cacheCdn(other);
    await login(otherPage, a.users.full.email, password);
    await otherPage.goto("/");
    expect(await shown(otherPage)).toEqual({ theme: "light", choice: "light", darkMode: false, themed: false, navbarDark: false });
    await other.close();
    expect(stored(a.users.full.id)).toEqual({ users_theme: null, users_dark_mode: 0 });
  } finally {
    reset(sharedUser.id);
  }
});

test.describe("the theme API", () => {
  // A colour theme moves to its other version instead (theme-pairs.spec.ts)
  test("dark alone still sets light or dark, as the mobile app sends it, and clears Match my device", async ({ playwright, tenants: { a, password } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const session = await newSession(request, a.users.full.email, password);
    try {
      dbQuery("UPDATE users SET users_theme = 'device', users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
      expect((await session.api("/api/account/theme.php", {})).json).toMatchObject({ result: true });
      expect(stored(a.users.full.id)).toEqual({ users_theme: null, users_dark_mode: 0 });
      expect((await session.page("/")).body).toMatch(/<html data-theme="light"/);

      expect((await session.api("/api/account/theme.php", { dark: 1 })).json).toMatchObject({ result: true });
      expect(stored(a.users.full.id)).toEqual({ users_theme: null, users_dark_mode: 1 });
      const html = (await session.page("/")).body;
      expect(html).toMatch(/<html data-theme="dark" data-theme-choice="dark">/);
      expect(html).toMatch(/<body class="[^"]*\bdark-mode\b/);
    } finally {
      reset(a.users.full.id);
      await request.dispose();
    }
  });

  test("theme takes any theme on the list, sets dark mode to match, and the page is drawn in it", async ({ playwright, tenants: { a, password } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const session = await newSession(request, a.users.full.email, password);
    try {
      for (const [key, theme] of Object.entries(THEMES)) {
        expect((await session.api("/api/account/theme.php", { theme: key })).json, key).toMatchObject({ result: true });
        expect(stored(a.users.full.id), key).toEqual({ users_theme: key, users_dark_mode: theme.scheme === "dark" ? 1 : 0 });
        const html = (await session.page("/")).body;
        expect(html, key).toContain(`<html data-theme="${key}" data-theme-choice="${key}">`);
        const bodyClass = html.match(/<body class="([^"]*)"/)![1].split(/\s+/);
        expect(bodyClass.includes("dark-mode"), key).toBe(theme.scheme === "dark");
        expect(bodyClass.includes("themed"), key).toBe(key !== "light");
        expect(html.match(/<nav class="main-header[^"]*"/)![0].includes("navbar-dark"), key).toBe(theme.scheme === "dark");
      }
      // Match my device leaves dark mode (which the mobile app reads) as it was: as the last theme above set it
      const lastDark = Object.values(THEMES).at(-1)!.scheme === "dark" ? 1 : 0;
      expect((await session.api("/api/account/theme.php", { theme: "device" })).json).toMatchObject({ result: true });
      expect(stored(a.users.full.id)).toEqual({ users_theme: "device", users_dark_mode: lastDark });
    } finally {
      reset(a.users.full.id);
      await request.dispose();
    }
  });

  test("a theme that isn't on the list is refused, and nothing changes", async ({ playwright, tenants: { a, password } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const session = await newSession(request, a.users.full.email, password);
    try {
      dbQuery("UPDATE users SET users_theme = 'dusk', users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
      for (const theme of ["neon", "", "LIGHT", "light ", "<script>"]) {
        const response = await session.api("/api/account/theme.php", { theme });
        expect(response.json, JSON.stringify(theme)).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
      }
      const asArray = await session.api("/api/account/theme.php", { theme: ["light"] });
      expect(asArray.json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
      expect(stored(a.users.full.id)).toEqual({ users_theme: "dusk", users_dark_mode: 1 });
    } finally {
      reset(a.users.full.id);
      await request.dispose();
    }
  });
});

test.describe("Match my device", () => {
  test("follows the device's light or dark setting from the first moment, and when it changes", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    // dark mode last said light, so the server draws Light: the page's first script must correct it
    dbQuery("UPDATE users SET users_theme = 'device', users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    try {
      await login(page, a.users.full.email, password);
      await recordFirstTheme(page);
      await page.emulateMedia({ colorScheme: "dark" });
      await page.goto("/");
      expect(await page.evaluate(() => (window as any).__firstTheme)).toBe("dark");
      expect(await shown(page)).toEqual({ theme: "dark", choice: "device", darkMode: true, themed: true, navbarDark: true });

      // The device switches, the page follows without reloading
      await page.emulateMedia({ colorScheme: "light" });
      await expect(page.locator("html")).toHaveAttribute("data-theme", "light");
      expect(await shown(page)).toEqual({ theme: "light", choice: "device", darkMode: false, themed: false, navbarDark: false });

      // And the other way round: dark mode last said dark, the device is light
      dbQuery("UPDATE users SET users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
      await page.goto("/");
      expect(await page.evaluate(() => (window as any).__firstTheme)).toBe("light");
      expect(await shown(page)).toEqual({ theme: "light", choice: "device", darkMode: false, themed: false, navbarDark: false });

      // Chosen on the picker
      reset(a.users.full.id);
      await openPicker(page);
      await page.emulateMedia({ colorScheme: "dark" });
      await swatch(page, "device").click();
      await expect(page.locator("html")).toHaveAttribute("data-theme", "dark");
      await expect(swatch(page, "device")).toHaveAttribute("aria-pressed", "true");
      await expect.poll(() => stored(a.users.full.id)).toEqual({ users_theme: "device", users_dark_mode: 0 });
    } finally {
      reset(a.users.full.id);
    }
  });

  test("the file uploader starts in the look the page shows, not the one dark mode last said", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    // The uploader is given its light or dark look as it's made. The account page has one, for the profile picture.
    const uploaderLook = () => page.locator(".uppy-Dashboard").first().getAttribute("data-uppy-theme");
    dbQuery("UPDATE users SET users_theme = 'device', users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
    try {
      await login(page, a.users.full.email, password);
      await page.emulateMedia({ colorScheme: "light" });
      await page.goto("/user.php");
      await expect(page.locator("html")).toHaveAttribute("data-theme", "light");
      expect(await uploaderLook()).toBe("light");

      dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
      await page.emulateMedia({ colorScheme: "dark" });
      await page.goto("/user.php");
      await expect(page.locator("html")).toHaveAttribute("data-theme", "dark");
      expect(await uploaderLook()).toBe("dark");
    } finally {
      reset(a.users.full.id);
    }
  });
});

test("the moon button switches a colour theme to its other version", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  try {
    await login(page, a.users.full.email, password);
    // A dark colour theme: to its light version
    dbQuery("UPDATE users SET users_theme = 'crimson', users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
    await page.goto("/");
    await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
    await page.locator("#toggle-theme").click();
    await expect(page.locator("html")).toHaveAttribute("data-theme", "crimson-light");
    await expect.poll(() => stored(a.users.full.id)).toEqual({ users_theme: "crimson-light", users_dark_mode: 0 });
    // A light colour theme: to its dark version
    dbQuery("UPDATE users SET users_theme = 'rose', users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    await page.goto("/");
    await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
    await page.locator("#toggle-theme").click();
    await expect(page.locator("html")).toHaveAttribute("data-theme", "rose-dark");
    await expect.poll(() => stored(a.users.full.id)).toEqual({ users_theme: "rose-dark", users_dark_mode: 1 });
  } finally {
    reset(a.users.full.id);
  }
});

test("printing and documents stay white in a colour theme", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  dbQuery("UPDATE users SET users_theme = 'crimson', users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
  try {
    await login(page, a.users.full.email, password);
    await page.goto(`/project/?id=${a.projectId}`);
    await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; }" });
    expect((await shown(page)).theme).toBe("crimson");
    // Printing the page prints it in Light...
    await page.evaluate(() => window.dispatchEvent(new Event("beforeprint")));
    await page.emulateMedia({ media: "print" });
    expect(await shown(page)).toMatchObject({ theme: "light", darkMode: false, themed: false });
    const background = (selector: string) => page.evaluate((s) => getComputedStyle(document.querySelector(s)!).backgroundColor, selector);
    expect(await background(".content-wrapper")).toBe("rgb(244, 246, 249)");
    expect(await background(".card")).toBe("rgb(255, 255, 255)");
    // ...and goes back to the theme afterwards
    await page.emulateMedia({ media: "screen" });
    await page.evaluate(() => window.dispatchEvent(new Event("afterprint")));
    expect(await shown(page)).toMatchObject({ theme: "crimson", darkMode: true, themed: true });

    // A generated document has no theme at all
    for (const url of [`/project/projectInvoice.php?id=${a.projectId}`, "/reports/report.php?report=profit-and-loss&format=print"]) {
      await page.goto(url);
      const colour = await page.evaluate(() => [document.body, document.documentElement].map((e) => getComputedStyle(e).backgroundColor)
        .find((c) => !/rgba\(.*, 0\)$/.test(c)) ?? "rgb(255, 255, 255)");
      expect(Math.min(...colour.match(/\d+/g)!.slice(0, 3).map(Number)), `${url} is ${colour}`).toBeGreaterThanOrEqual(200);
    }
  } finally {
    reset(a.users.full.id);
  }
});
