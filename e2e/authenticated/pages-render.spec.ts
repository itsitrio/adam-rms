import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import type { Browser } from "@playwright/test";
import { BASE_URL, TEST_USER } from "../env";
import { businessPages, knownOverflow, modalProblems, overflowingPages, PHONE, placeholders, problemsOpening, serverPages } from "../pages";
import { expect, test } from "../tenants";

/**
 * Opens every page in a real browser and fails on anything that shows the page is broken: a PHP fatal
 * error or uncaught exception (DEV_MODE prints them), a 5xx, the 404 page, or an uncaught JavaScript
 * error. Most pages are driven by inline jQuery that no other test runs, so this is what notices a PR
 * that breaks a script or a template on a page nobody clicked through.
 *
 * Each page's modals are then opened, to check none is written inside an element that scrolls and each can be used
 * (see modalProblems).
 *
 * Then one test per describe opens every page again at a phone's width and checks which scroll sideways, against the
 * known list in ../pages.ts (knownOverflow).
 *
 * The pages are listed in ../pages.ts. Opening a page changes nothing, so each describe logs in once and every
 * test starts from that session rather than logging in through the form again.
 */
test.describe("as business A's full user", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser, seeded: { a, password } }) => {
    state = await loggedInState(browser, a.users.full.email, password);
  });
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
  });
  for (const c of businessPages) {
    (c.fixme ? test.fixme : test)(`${c.url(placeholders)} renders without errors`, async ({ page, tenants: { a } }) => {
      expect(await problemsOpening(page, c.url(a))).toEqual([]);
      expect(await modalProblems(page)).toEqual([]);
    });
  }
  test("no page scrolls sideways on a phone, except the known ones", async ({ browser, tenants: { a } }) => {
    const cases = businessPages.filter((c) => !c.fixme).map((c) => ({ title: c.url(placeholders), url: c.url(a) }));
    test.setTimeout(300_000);
    expect((await phoneOverflow(browser, state, cases)).sort()).toEqual(knownOverflow.filter((t) => cases.some((c) => c.title === t)).sort());
  });
});

test.describe("as the super admin", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser }) => {
    state = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  });
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
  });
  for (const url of serverPages) {
    test(`${url} renders without errors`, async ({ page }) => {
      expect(await problemsOpening(page, url)).toEqual([]);
      expect(await modalProblems(page)).toEqual([]);
    });
  }
  test("no page scrolls sideways on a phone, except the known ones", async ({ browser }) => {
    const cases = serverPages.map((url) => ({ title: url, url }));
    test.setTimeout(300_000);
    expect((await phoneOverflow(browser, state, cases)).sort()).toEqual(knownOverflow.filter((t) => cases.some((c) => c.title === t)).sort());
  });
});

/** Opens the pages in a phone-sized touch-screen browser logged in with `state` and returns those that scroll sideways */
async function phoneOverflow(browser: Browser, state: Awaited<ReturnType<typeof loggedInState>>, cases: { title: string; url: string }[]) {
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: !!(process.env.HTTPS_PROXY ?? process.env.https_proxy), viewport: PHONE, hasTouch: true, storageState: state });
  await cacheCdn(context);
  try {
    return await overflowingPages(await context.newPage(), cases);
  } finally {
    await context.close();
  }
}
