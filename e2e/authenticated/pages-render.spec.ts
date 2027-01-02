import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import type { Browser } from "@playwright/test";
import { BASE_URL, TEST_USER } from "../env";
import { businessPages, knownOverflow, overflowingPages, PHONE, placeholders, prepared, serverPages } from "../pages";
import { expect, test } from "../tenants";

/**
 * Opens every page at a phone's width and checks which scroll sideways, against the known list in ../pages.ts
 * (knownOverflow).
 *
 * That each page renders without errors, and its modals can be used, is checked at a desktop's width by
 * theme-audit.spec.ts, which opens every page anyway. The pages are listed in ../pages.ts.
 */
test.describe("as business A's full user", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser, seeded: { a, password } }) => {
    state = await loggedInState(browser, a.users.full.email, password);
  });
  test("no page scrolls sideways on a phone, except the known ones", async ({ browser, tenants: { a } }) => {
    const pages = businessPages.filter((c) => !c.fixme);
    const cases = pages.map((c) => ({ title: c.url(placeholders), url: c.url(a) }));
    test.setTimeout(300_000);
    const overflowing = await phoneOverflow(browser, state, cases.filter((_, i) => !pages[i].before));
    for (const [i, c] of pages.entries()) if (c.before) overflowing.push(...await prepared(c, a, () => phoneOverflow(browser, state, [cases[i]])));
    expect(overflowing.sort()).toEqual(knownOverflow.filter((t) => cases.some((c) => c.title === t)).sort());
  });
});

test.describe("as the super admin", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser }) => {
    state = await loggedInState(browser, TEST_USER.email, TEST_USER.password);
  });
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
