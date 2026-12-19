import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { dbQuery, expect, newSession, test } from "../tenants";
import { THEME_CHOICES } from "../themes";

/**
 * Every colour has a light and a dark version, and a "match my device" choice that shows one or the other. The
 * corner button moves within the colour shown (Light, Dark and Black take turns), and the mobile app's `dark`
 * switch (account/theme.php) moves within the colour too. The picker itself is in theme-picker.spec.ts.
 */

type Stored = { users_theme: string | null; users_dark_mode: number };
function stored(userId: number): Stored {
  const [row] = dbQuery<Stored>("SELECT users_theme, users_dark_mode FROM users WHERE users_userid = ?", [userId]);
  return { users_theme: row.users_theme, users_dark_mode: Number(row.users_dark_mode) };
}
function store(userId: number, theme: string | null, darkMode: number) {
  dbQuery("UPDATE users SET users_theme = ?, users_dark_mode = ? WHERE users_userid = ?", [theme, darkMode, userId]);
}
/** Back to Light, as before themes */
const reset = (userId: number) => store(userId, null, 0);

async function shown(page: Page) {
  return page.evaluate(() => ({
    theme: document.documentElement.getAttribute("data-theme"),
    choice: document.documentElement.getAttribute("data-theme-choice"),
    darkMode: document.body.classList.contains("dark-mode"),
  }));
}

/** The theme a page showed when <body> started, before anything in it was drawn */
async function recordFirstTheme(page: Page) {
  await page.addInitScript(() => {
    new MutationObserver((_, observer) => {
      if (!document.body) return;
      (window as any).__firstTheme = document.documentElement.getAttribute("data-theme");
      observer.disconnect();
    }).observe(document, { childList: true, subtree: true });
  });
}

/** Presses the corner button and waits until the page shows the theme, and it's saved */
async function press(page: Page, userId: number, theme: string, dark: boolean) {
  await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
  await page.locator("#toggle-theme").click();
  await expect(page.locator("html")).toHaveAttribute("data-theme", theme);
  await expect(page.locator("html")).toHaveAttribute("data-theme-choice", theme);
  await expect.poll(() => stored(userId)).toEqual({ users_theme: theme, users_dark_mode: dark ? 1 : 0 });
  // And the next page opens in it
  await page.reload();
  expect(await shown(page)).toEqual({ theme, choice: theme, darkMode: dark });
}

test("with Forest chosen, the corner button switches to Forest's light version and back", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  store(a.users.full.id, "forest", 1);
  try {
    await login(page, a.users.full.email, password);
    await page.goto("/");
    expect(await shown(page)).toEqual({ theme: "forest", choice: "forest", darkMode: true });
    await expect(page.locator("#toggle-theme")).toHaveAttribute("title", /Forest \(light\)/);
    await press(page, a.users.full.id, "forest-light", false);
    await expect(page.locator("#theme-icon")).toHaveClass(/\bfa-moon\b/);
    await expect(page.locator("#toggle-theme")).toHaveAttribute("title", /Forest \(dark\)/);
    await press(page, a.users.full.id, "forest", true);
    await expect(page.locator("#theme-icon")).toHaveClass(/\bfa-sun\b/);

    // A light colour: Sepia to its dark version
    store(a.users.full.id, "sepia", 0);
    await page.goto("/");
    await press(page, a.users.full.id, "sepia-dark", true);
  } finally {
    reset(a.users.full.id);
  }
});

test("the corner button takes Light, Dark and Black in turn, and says what the next press gives", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  store(a.users.full.id, "light", 0);
  try {
    await login(page, a.users.full.email, password);
    await page.goto("/");
    const button = page.locator("#toggle-theme");
    const icon = page.locator("#theme-icon");
    await expect(button).toHaveAttribute("title", /Switch to Dark\b/);
    await expect(icon).toHaveClass(/\bfa-moon\b/);
    await press(page, a.users.full.id, "dark", true);
    await expect(button).toHaveAttribute("title", /Switch to Black\b/);
    await expect(icon).toHaveClass(/\bfa-circle\b/);
    await press(page, a.users.full.id, "black", true);
    await expect(button).toHaveAttribute("title", /Switch to Light\b/);
    await expect(icon).toHaveClass(/\bfa-sun\b/);
    await press(page, a.users.full.id, "light", false);
    await expect(button).toHaveAttribute("title", /Switch to Dark\b/);
  } finally {
    reset(a.users.full.id);
  }
});

test.describe("a colour's Match my device", () => {
  test("shows the colour's light or dark version as the device is set, from the first moment, and when it changes", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    const uploaderLook = () => page.locator(".uppy-Dashboard").first().getAttribute("data-uppy-theme");
    // Dark mode last said light, so the server draws Forest's light version: the page's first script must correct it
    store(a.users.full.id, "forest-device", 0);
    try {
      await login(page, a.users.full.email, password);
      await recordFirstTheme(page);
      await page.emulateMedia({ colorScheme: "dark" });
      await page.goto("/user.php");
      expect(await page.evaluate(() => (window as any).__firstTheme)).toBe("forest");
      expect(await shown(page)).toEqual({ theme: "forest", choice: "forest-device", darkMode: true });
      expect(await uploaderLook()).toBe("dark");

      // The device switches, the page follows without reloading
      await page.emulateMedia({ colorScheme: "light" });
      await expect(page.locator("html")).toHaveAttribute("data-theme", "forest-light");
      expect(await shown(page)).toEqual({ theme: "forest-light", choice: "forest-device", darkMode: false });

      // And the other way round: dark mode last said dark, the device is light
      store(a.users.full.id, "forest-device", 1);
      await page.goto("/user.php");
      expect(await page.evaluate(() => (window as any).__firstTheme)).toBe("forest-light");
      expect(await shown(page)).toEqual({ theme: "forest-light", choice: "forest-device", darkMode: false });
      expect(await uploaderLook()).toBe("light");

      // Chosen on the picker: shown at once, saved (dark mode left as it was), and still chosen after a reload
      reset(a.users.full.id);
      await page.emulateMedia({ colorScheme: "dark" });
      await page.goto("/user.php");
      await page.locator('a.nav-link[href="#theme"]').click();
      const swatch = page.locator('#theme-picker .theme-swatch[data-theme-choice="sepia-device"]');
      await swatch.click();
      await expect(page.locator("html")).toHaveAttribute("data-theme", "sepia-dark");
      await expect(swatch).toHaveAttribute("aria-pressed", "true");
      await expect.poll(() => stored(a.users.full.id)).toEqual({ users_theme: "sepia-device", users_dark_mode: 0 });
      await page.reload();
      expect(await shown(page)).toEqual({ theme: "sepia-dark", choice: "sepia-device", darkMode: true });
      await page.emulateMedia({ colorScheme: "light" });
      await expect(page.locator("html")).toHaveAttribute("data-theme", "sepia");
    } finally {
      reset(a.users.full.id);
    }
  });

  test("the corner button goes to the colour's other version, whichever the device shows", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    store(a.users.full.id, "forest-device", 0);
    try {
      await login(page, a.users.full.email, password);
      await page.emulateMedia({ colorScheme: "dark" });
      await page.goto("/");
      await expect(page.locator("#toggle-theme")).toHaveAttribute("title", /Forest \(light\)/);
      await press(page, a.users.full.id, "forest-light", false);

      store(a.users.full.id, "forest-device", 1);
      await page.emulateMedia({ colorScheme: "light" });
      await page.goto("/");
      await expect(page.locator("#toggle-theme")).toHaveAttribute("title", /Forest \(dark\)/);
      await press(page, a.users.full.id, "forest", true);
    } finally {
      reset(a.users.full.id);
    }
  });
});

test.describe("the theme API", () => {
  test("dark moves within the colour chosen, as the mobile app sends it", async ({ playwright, tenants: { a, password } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const session = await newSession(request, a.users.full.email, password);
    const id = a.users.full.id;
    // [stored theme, dark mode, dark sent, the theme after, dark mode after]
    const cases: [string | null, number, boolean, string | null, number][] = [
      // A colour theme: to its other version, or left as it is
      ["forest", 1, false, "forest-light", 0],
      ["forest-light", 0, true, "forest", 1],
      ["forest", 1, true, "forest", 1],
      ["sepia", 0, true, "sepia-dark", 1],
      ["sepia-dark", 1, false, "sepia", 0],
      ["sepia", 0, false, "sepia", 0],
      // Light, Dark and Black
      ["light", 0, true, "dark", 1],
      ["dark", 1, true, "dark", 1],
      ["black", 1, true, "black", 1],
      ["dark", 1, false, "light", 0],
      ["black", 1, false, "light", 0],
      // A colour's Match my device: the colour's version the app asked for
      ["forest-device", 0, true, "forest", 1],
      ["forest-device", 1, false, "forest-light", 0],
      // Never chosen, or the plain Match my device: as before, the choice is cleared
      [null, 0, true, null, 1],
      [null, 1, false, null, 0],
      ["device", 0, true, null, 1],
      ["device", 1, false, null, 0],
    ];
    try {
      for (const [theme, darkMode, dark, after, darkAfter] of cases) {
        const name = `${theme} ${dark ? "with" : "without"} dark`;
        store(id, theme, darkMode);
        expect((await session.api("/api/account/theme.php", dark ? { dark: 1 } : {})).json, name).toEqual({ result: true, error: { code: null, message: null } });
        expect(stored(id), name).toEqual({ users_theme: after, users_dark_mode: darkAfter });
        // With dark the page is dark, without it light
        const html = (await session.page("/")).body;
        expect(/<body class="[^"]*\bdark-mode\b/.test(html), name).toBe(dark);
      }
    } finally {
      reset(id);
      await request.dispose();
    }
  });

  test("theme takes every colour's Match my device, leaves dark mode alone, and the page starts in the version dark mode last said", async ({ playwright, tenants: { a, password } }) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const session = await newSession(request, a.users.full.email, password);
    const devices = Object.entries(THEME_CHOICES).filter(([, choice]) => choice.scheme === null);
    expect(devices.length).toBe(9);
    try {
      for (const [key, choice] of devices) {
        for (const darkMode of [0, 1]) {
          store(a.users.full.id, null, darkMode);
          expect((await session.api("/api/account/theme.php", { theme: key })).json, key).toMatchObject({ result: true });
          expect(stored(a.users.full.id), key).toEqual({ users_theme: key, users_dark_mode: darkMode });
          const html = (await session.page("/")).body;
          const version = (choice as any)[darkMode ? "dark" : "light"];
          expect(html, key).toContain(`<html data-theme="${version}" data-theme-choice="${key}">`);
        }
      }
    } finally {
      reset(a.users.full.id);
      await request.dispose();
    }
  });
});
