import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { TEST_USER } from "../env";
import { businessPages, modalProblems, placeholders, problemsOpening, serverPages } from "../pages";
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
});
