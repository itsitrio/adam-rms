import type { Locator, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { expect, test } from "../tenants";

/**
 * The "more actions" menus in card footers (the small arrow beside a button group) must be drawn above the rest of the
 * page. They used to be nested inside their toggle button, which trapped them in the button's stacking context, so the
 * project page's duration "Save" button (raised by .input-group-append) was painted over "New Sub-Project" (issue 51).
 */

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
});

/** Opens the footer menu in `footer` and checks every item is the topmost thing at its middle and near both ends */
async function expectMenuOnTop(page: Page, footer: Locator) {
  await footer.locator(".dropdown-toggle").click();
  const menu = footer.locator(".dropdown-menu");
  await expect(menu).toBeVisible();
  const covered = await menu.evaluate((menu) => {
    const problems: string[] = [];
    for (const item of Array.from(menu.querySelectorAll<HTMLElement>(".dropdown-item"))) {
      const r = item.getBoundingClientRect();
      const y = r.top + r.height / 2;
      for (const x of [r.left + 4, r.left + r.width / 2, r.right - 4]) {
        const top = document.elementFromPoint(x, y);
        if (!top || !item.contains(top)) {
          problems.push(`"${item.textContent!.trim()}" at x=${Math.round(x)} is under ${top ? `${top.tagName.toLowerCase()}#${top.id}.${top.className}` : "nothing (off screen)"}`);
        }
      }
    }
    return problems;
  });
  expect(covered, "menu items covered by something else").toEqual([]);
  return menu;
}

test("the project info card's menu is drawn above the duration Save button", async ({ page, asA, tenants: { a } }) => {
  // A desktop width, where the info card is the left third of the page and its menu opens up over the Save button
  await page.setViewportSize({ width: 1920, height: 1080 });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-08-01 09:00:00", end: "2036-08-02 18:00:00" });
  await page.goto(`/project/?id=${project}`);
  await expect(page.locator("#financeDurationMathsSave")).toBeVisible();
  const footer = page.locator(".card-footer", { has: page.locator("#editProjectStatus") });
  await footer.scrollIntoViewIfNeeded();
  const menu = await expectMenuOnTop(page, footer);
  await expect(menu.locator("#newSubProject")).toBeVisible();

  // ...and its items still work
  await footer.locator("#editProjectName").click();
  await expect(page.locator(".bootbox", { hasText: "Change Project Name" })).toBeVisible();
});

test("the project Finance tab's payment menu opens and its items work", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-08-03 09:00:00", end: "2036-08-04 18:00:00" });
  await page.goto(`/project/?id=${project}`);
  await page.locator('a[href="#payments-view"]').click();
  const footer = page.locator("#payments-view .card-footer", { has: page.locator('button.newPayment[data-type="1"]') });
  const menu = await expectMenuOnTop(page, footer);
  await menu.locator('.newPayment[data-type="2"]').click();
  await expect(page.locator("#newPaymentModal")).toBeVisible();
  await expect(page.locator("#newPaymentModal-title")).toHaveText("Add Sales Item");
});

test("a maintenance job's menu opens and its items work", async ({ page, tenants: { a } }) => {
  await page.goto(`/maintenance/job.php?id=${a.maintenanceJobId}`);
  const footer = page.locator(".card-footer", { has: page.locator("#editJobStatus") });
  const menu = await expectMenuOnTop(page, footer);
  await menu.locator("#editJobName").click();
  await expect(page.locator(".bootbox", { hasText: "Change job Name" })).toBeVisible();
});
