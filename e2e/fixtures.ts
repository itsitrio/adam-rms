import { test as base, expect, type Browser, type Page } from "@playwright/test";
import { cacheCdn } from "./cdn";
import { BASE_URL, TEST_USER } from "./env";

export async function login(page: Page, email = TEST_USER.email, password = TEST_USER.password) {
  await page.goto("/login/", { waitUntil: "domcontentloaded" });
  await page.locator("#emailInput").fill(email);
  await page.locator("#passwordInput").fill(password);
  await page.getByRole("button", { name: "Login" }).click();
  await page.waitForURL((url) => !url.pathname.startsWith("/login"), {
    waitUntil: "domcontentloaded",
  });
}

/**
 * Logs in once through the login form and returns the browser's cookies and storage, for a describe whose tests
 * only open pages: `await page.context().addCookies(state.cookies)` then starts a test logged in, without two page
 * loads to log in first. Capture it in that describe's beforeAll, not once for the whole run, as
 * other specs reseed the users. Don't use it where a test logs out, logs in again, switches business or changes the
 * account: those tests would share one server-side session and depend on each other.
 */
export async function loggedInState(browser: Browser, email: string, password: string) {
  // As playwright.config.ts sets for the tests' own contexts
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy) });
  await cacheCdn(context);
  await login(await context.newPage(), email, password);
  const state = await context.storageState();
  await context.close();
  return state;
}

/** A test whose `page` is already logged in as the seeded super admin. */
export const test = base.extend({
  page: async ({ page }, use) => {
    await cacheCdn(page.context());
    await login(page);
    await use(page);
  },
});

export { expect };
