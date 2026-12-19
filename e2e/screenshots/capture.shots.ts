import fs from "fs";
import path from "path";
import { test, expect, type BrowserContext, type Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { OUTPUT_DIR, SEED_FILE } from "./env";
import { shots, type Seed } from "./shots";

/**
 * Opens each page in shots.ts as the demo business's owner (Rachel Thornbury, who also runs the server) and saves
 * a picture of it. Fails, rather than saving a picture, if the page shows a PHP error or the "page not found" page.
 * Run with `npm run screenshots` (see README.md).
 */
const OWNER = { email: "rachel@wrenfoldstagehire.co.uk", password: "password!" };

// Things that would change a picture although the page hasn't: the version number, the page-load progress bar,
// the blinking caret, and animations
const STEADY_CSS = `
  #versionLink, .pace, .pace-progress { visibility: hidden !important; }
  *, *::before, *::after { transition: none !important; animation-duration: 0s !important; animation-delay: 0s !important; caret-color: transparent !important; }
`;

let seed: Seed;
let state: Awaited<ReturnType<typeof loggedInState>>;
test.beforeAll(async ({ browser }) => {
  seed = JSON.parse(fs.readFileSync(SEED_FILE, "utf8"));
  state = await loggedInState(browser, OWNER.email, OWNER.password);
  fs.mkdirSync(OUTPUT_DIR, { recursive: true });
});

async function open(page: Page, url: string) {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  const response = await page.goto(url, { waitUntil: "load" });
  // Let the scripts that fill the page after it loads (tables, calendars, charts) finish
  await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => {});
  await page.addStyleTag({ content: STEADY_CSS });
  const html = await page.content();
  expect(response?.status() ?? 0, url).toBeLessThan(400);
  for (const text of ["Fatal error", "Uncaught ", "Parse error", "Warning: ", "Oops! Page not found."]) expect(html, `${url} shows "${text}"`).not.toContain(text);
  expect(errors, `${url} had JavaScript errors`).toEqual([]);
  // Fonts and images (e.g. the branding) finish loading after "load" when they are added by script
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(300);
}

for (const shot of shots) {
  test(shot.name, async ({ page }) => {
    const context: BrowserContext = page.context();
    await cacheCdn(context);
    if (!shot.loggedOut) await context.addCookies(state.cookies);
    await open(page, shot.url(seed));
    if (shot.before) await shot.before(page);
    const file = path.join(OUTPUT_DIR, `${shot.name}.png`);
    const options = { path: file, animations: "disabled" as const, caret: "hide" as const };
    if (shot.clip) await page.locator(shot.clip).first().screenshot(options);
    else await page.screenshot({ ...options, fullPage: !!shot.fullPage });
  });
}
