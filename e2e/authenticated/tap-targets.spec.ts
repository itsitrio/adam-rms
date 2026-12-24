import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { expect, test, type Tenant } from "../tenants";

/**
 * On a touch screen (`pointer: coarse`) every tab, link on a line of its own and tappable icon in a page's content is
 * at least 44px tall, and an icon-only one at least 44px wide, so a finger can hit it without catching its neighbour
 * (the "Tap targets" section of responsive.css). Buttons keep the size they have with a mouse.
 *
 * One test per device opens several pages in turn, rather than a test per page, to keep the suite short.
 */
const pages = (t: Tenant) => [
  `/project/?id=${t.projectId}`,
  `/asset.php?id=${t.assetTypeId}&asset=${t.assetId}`,
  "/clients.php",
  `/maintenance/job.php?id=${t.maintenanceJobId}`,
  "/instances/projectStatuses.php",
  "/newAsset.php",
  "/assets.php",
  "/",
  "/purchaseOrders.php",
  `/purchaseOrder.php?template=${t.purchaseOrderTemplateId}`,
  "/reports/report.php?report=budget-vs-actual&status=all",
  "/reports/report.php?report=1099-candidates&year=2024&threshold=0.01",
  "/reports/accounting.php",
];
/** Pages a wide table still pushes sideways on a phone, so not checked for that (none since the Holds table stacks on phones) */
const scrollsSideways: string[] = [];

/** Targets in the page's content that a finger would tap, with their sizes */
const targets = (page: Page) =>
  page.evaluate(() => {
    const selector = [
      ".nav-tabs .nav-link",
      ".nav-pills .nav-link",
      ".card-tools a:not(.btn)",
      ".form-text a",
      ".d-flex > p > a",
      "i.fa-trash",
      "i[data-toggle]",
    ].join(", ");
    return [...document.querySelectorAll<HTMLElement>(`.content-wrapper :is(${selector})`)]
      .filter((e) => {
        const box = e.getBoundingClientRect();
        // Shown, not in a closed modal, and not an icon inside a button (the button is the target)
        if (e.tagName === "I" && e.parentElement?.closest("a, button, .btn")) return false;
        return box.width > 0 && box.height > 0 && getComputedStyle(e).visibility !== "hidden" && !e.closest(".modal");
      })
      .map((e) => {
        // A target inside a line of text keeps its size and has a larger tap area, its ::after
        const after = getComputedStyle(e, "::after");
        const area = after.position === "absolute" && after.content !== "none";
        const box = e.getBoundingClientRect();
        const name = `${e.tagName.toLowerCase()}.${e.className.trim().split(/\s+/).join(".")}`;
        return {
          name: `${name} "${(e.textContent ?? "").trim().slice(0, 30) || e.title}"`,
          height: Math.round(Math.max(box.height, area ? parseFloat(after.height) : 0)),
          width: Math.round(Math.max(box.width, area ? parseFloat(after.width) : 0)),
          iconOnly: (e.textContent ?? "").trim() === "" || e.tagName === "I",
        };
      });
  });

const sidewaysScroll = (page: Page) =>
  page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe("tap targets", () => {
  let state: Awaited<ReturnType<typeof loggedInState>>;
  test.beforeAll(async ({ browser, seeded: { a, password } }) => {
    state = await loggedInState(browser, a.users.full.email, password);
  });
  test.beforeEach(async ({ page }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
  });

  test.describe("on a phone", () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test("tabs, links and icons are at least 44px, and no page scrolls sideways", async ({ page, tenants: { a } }) => {
      expect(await page.evaluate(() => matchMedia("(pointer: coarse)").matches)).toBe(true);
      const problems: string[] = [];
      for (const url of pages(a)) {
        await page.goto(url, { waitUntil: "load" });
        const found = await targets(page);
        for (const t of found) {
          if (t.height < 44 || (t.iconOnly && t.width < 44)) problems.push(`${url}: ${t.name} is ${t.width}x${t.height}`);
        }
        const sideways = await sidewaysScroll(page);
        if (sideways > 0 && !scrollsSideways.some((s) => url.startsWith(s))) problems.push(`${url} scrolls ${sideways}px sideways`);
      }

      // A menu's items, and the choices in a Select2 list
      await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "load" });
      await page.locator(".content-wrapper .dropdown-toggle:visible", { hasText: "More" }).first().click();
      const items = page.locator(".dropdown-menu.show .dropdown-item");
      await expect(items.first()).toBeVisible();
      for (const box of await items.evaluateAll((es) => es.map((e) => e.getBoundingClientRect().height))) {
        if (box < 44) problems.push(`a menu item is ${box}px tall`);
      }
      await page.keyboard.press("Escape");
      await page.locator("#editProjectClient + .select2").click();
      const options = page.locator(".select2-results__option[aria-selected]");
      await expect(options.first()).toBeVisible();
      for (const box of await options.evaluateAll((es) => es.map((e) => e.getBoundingClientRect().height))) {
        if (box < 44) problems.push(`a Select2 choice is ${box}px tall`);
      }
      expect(problems).toEqual([]);

      // Buttons look as they do with a mouse: a small button stays small
      await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "load" });
      const small = await page.evaluate(() => {
        const e = [...document.querySelectorAll<HTMLElement>(".content-wrapper .btn-sm")].find((b) => b.getBoundingClientRect().height > 0);
        return e ? Math.round(e.getBoundingClientRect().height) : 0;
      });
      expect(small).toBeGreaterThan(0);
      expect(small).toBeLessThan(36);
    });
  });

  test.describe("with a mouse", () => {
    test.use({ viewport: { width: 1280, height: 800 }, hasTouch: false });

    test("small buttons keep their size", async ({ page, tenants: { a } }) => {
      expect(await page.evaluate(() => matchMedia("(pointer: coarse)").matches)).toBe(false);
      await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "load" });
      const heights = await page.evaluate(() =>
        [".content-wrapper .btn-sm", ".content-wrapper .btn-tool"].map((s) => {
          const e = [...document.querySelectorAll<HTMLElement>(s)].find((b) => b.getBoundingClientRect().height > 0);
          return e ? Math.round(e.getBoundingClientRect().height) : 0;
        }),
      );
      const [btnSm, btnTool] = heights;
      expect(btnSm).toBeGreaterThan(0);
      expect(btnSm).toBeLessThan(36);
      expect(btnTool).toBeGreaterThan(0);
      expect(btnTool).toBeLessThan(36);
    });
  });
});
