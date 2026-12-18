import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { TEST_USER } from "../env";
import { businessPages, placeholders, serverPages } from "../pages";
import { expect, test } from "../tenants";
import { THEMES } from "../themes";

/**
 * Opens every page in every theme and fails on anything that doesn't fit the theme:
 *   - in a dark theme, a light background (a white card, input, table row, dropdown, picker...) showing
 *   - in any theme, text that doesn't stand out from what's behind it
 * Printed pages and generated documents have no theme: they must stay white (or a pale print preview), whatever
 * the user chose.
 *
 * Each theme is the user's stored choice (account/theme.php), as the account page's picker saves it.
 *
 * Light, Dark and Black open every page. The other themes are the same rules with other values (and
 * static/themes.spec.ts checks those values pair readably), so they open a representative few: the dashboard, a
 * project, the assets list, an asset, a settings form, a report and the calendar, and the widgets.
 *
 * Slow: every page three times. While working on it, narrow it down with environment variables:
 *   THEME_AUDIT_PAGES=project   only URLs matching this regular expression
 *   THEME_AUDIT_THEMES=dark     only these themes (comma separated)
 */
type Theme = string;
const EVERY_PAGE: Theme[] = ["light", "dark", "black"];
const REPRESENTATIVE_PAGES = [
  "/",
  "/project/?id={projectId}",
  "/assets.php",
  "/asset.php?id={assetTypeId}&asset={assetId}",
  "/instances/settings.php",
  "/reports/report.php?report=profit-and-loss",
  "/instances/calendar.php",
  "/user.php",
];
const themes = Object.keys(THEMES).filter((t) => !process.env.THEME_AUDIT_THEMES || process.env.THEME_AUDIT_THEMES.split(",").includes(t));
const wanted = (url: string) => !process.env.THEME_AUDIT_PAGES || new RegExp(process.env.THEME_AUDIT_PAGES).test(url);
const isDark = (theme: Theme) => THEMES[theme].scheme === "dark";

/**
 * Text against its background must reach at least this contrast ratio. 3:1 is WCAG's minimum for large text
 * and controls, and what Bootstrap's own coloured buttons reach: it catches text that can't be read without
 * failing the stock palette the Light theme keeps.
 */
const MIN_CONTRAST = 3;

/**
 * Things that are meant to keep their own colours, whatever the theme. Keep this short, and say why.
 */
const ALLOW: { selector: string; themes?: Theme[]; why: string }[] = [
  // A business picks its project statuses' colours itself (Settings, Project Statuses): they're shown as chosen
  {
    selector: "[data-user-colour]",
    why: "marked in the template: a badge or panel in the colours a business chose for its project status",
  },
  { selector: ".theme-swatch-preview", why: "the account page's theme picker shows each theme in its own colours" },
  { selector: ".fc-event", why: "calendar events are drawn in the colours a business chose for their project status" },
  {
    selector: ".daterangepicker td.off",
    why: "days outside the month shown, faded on purpose like a switched-off control",
  },
  // Light is kept exactly as it was before themes. These fall short of 3:1 in it, and changing them would
  // change how Light looks, which is a separate decision; the dark themes get readable colours for them.
  { selector: ".nav-sidebar .nav-link.active", themes: ["light"], why: "the sidebar's pink highlight under white text" },
  { selector: ".btn-tool", themes: ["light"], why: "AdminLTE's pale grey card tool buttons" },
  { selector: ".select2-selection__choice__remove", themes: ["light"], why: "Select2's pale 'x' on a chosen item" },
  { selector: ".timeline-item > .time", themes: ["light"], why: "the pale grey time on a comment" },
];

type Options = { lightBackgrounds: boolean; minContrast: number; allow: string[] };

/** Every visible element that breaks the rules above, as one line each (repeats of the same fault counted once) */
function scan(page: Page, options: Options): Promise<string[]> {
  return page.evaluate(({ lightBackgrounds, minContrast, allow }) => {
    type Colour = { r: number; g: number; b: number; a: number };
    const parse = (value: string): Colour | null => {
      const m = value.match(/rgba?\(([^)]+)\)/);
      if (!m) return null;
      const p = m[1].split(/[\s,/]+/).filter(Boolean).map(Number);
      return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
    };
    const over = (top: Colour, bottom: Colour): Colour => {
      const a = top.a + bottom.a * (1 - top.a);
      if (a === 0) return { r: 0, g: 0, b: 0, a: 0 };
      const mix = (t: number, b: number) => (t * top.a + b * bottom.a * (1 - top.a)) / a;
      return { r: mix(top.r, bottom.r), g: mix(top.g, bottom.g), b: mix(top.b, bottom.b), a };
    };
    const luminance = (c: Colour) => {
      const f = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
      return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
    };
    const contrast = (x: Colour, y: Colour) => {
      const [l1, l2] = [luminance(x), luminance(y)];
      return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
    };
    // Light means near-white (any hue: white, cream, pastel), or a bright grey. A saturated colour such as
    // a yellow warning button isn't a light background: it's a status colour, kept in every theme.
    const isLight = (c: Colour) => {
      const [r, g, b] = [c.r / 255, c.g / 255, c.b / 255];
      const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2;
      const s = max === min ? 0 : l > 0.5 ? (max - min) / (2 - max - min) : (max - min) / (max + min);
      return l >= 0.85 || (luminance(c) >= 0.5 && s < 0.25);
    };
    const hex = (c: Colour) => "#" + [c.r, c.g, c.b].map((v) => Math.round(v).toString(16).padStart(2, "0")).join("");
    const describe = (el: Element) => {
      const parts: string[] = [];
      for (let e: Element | null = el; e && e !== document.body && parts.length < 4; e = e.parentElement) {
        let s = e.tagName.toLowerCase();
        if (e.id && !/\d{2,}/.test(e.id)) {
          parts.unshift(`${s}#${e.id}`);
          break;
        }
        const classes = [...e.classList].filter((c) => !/\d{2,}/.test(c)).slice(0, 3);
        if (classes.length) s += "." + classes.join(".");
        parts.unshift(s);
      }
      return parts.join(" > ");
    };
    // What's painted behind an element's content: its own background and its ancestors', down to the first
    // opaque one. null if a gradient is in the way and the colour can't be known.
    const canvas = parse(getComputedStyle(document.documentElement).backgroundColor);
    const backdrop = (el: Element | null): Colour | null => {
      const layers: Colour[] = [];
      for (let e = el; e; e = e.parentElement) {
        const style = getComputedStyle(e);
        if (style.backgroundImage.includes("gradient")) return null;
        const c = parse(style.backgroundColor);
        if (c && c.a > 0) {
          layers.push(c);
          if (c.a >= 1) break;
        }
      }
      let result: Colour = canvas && canvas.a > 0 ? { ...canvas, a: 1 } : { r: 255, g: 255, b: 255, a: 1 };
      for (const layer of layers.reverse()) result = over(layer, result);
      return result;
    };
    const skip = new Set(["SCRIPT", "STYLE", "NOSCRIPT", "TEMPLATE", "OPTION", "OPTGROUP", "BR", "IMG", "CANVAS", "VIDEO", "IFRAME", "svg"]);
    const textInputs = new Set(["text", "search", "email", "number", "tel", "url", "password", "date", "datetime-local", "time", "month", "submit", "button", "reset"]);
    const found = new Map<string, number>();
    const report = (line: string) => found.set(line, (found.get(line) ?? 0) + 1);

    for (const el of document.body.querySelectorAll("*")) {
      if (skip.has(el.tagName) || el.closest("svg")) continue;
      if (!el.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
      const rect = el.getBoundingClientRect();
      if (rect.width < 4 || rect.height < 4) continue;
      if (allow.some((selector) => el.closest(selector))) continue;
      const style = getComputedStyle(el);

      if (lightBackgrounds) {
        const own = parse(style.backgroundColor);
        if (own && own.a >= 0.5 && !style.backgroundImage.includes("gradient")) {
          const behind = backdrop(el.parentElement);
          const shown = behind ? over(own, behind) : own;
          // Report the outermost light element only, not everything inside it
          if (isLight(shown) && !(behind && isLight(behind))) report(`light background: ${describe(el)} is ${hex(shown)}`);
        }
      }

      const value = el instanceof HTMLInputElement ? (textInputs.has(el.type) ? el.value : "")
        : el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement ? el.value : "";
      const text = value.trim() || [...el.childNodes].filter((n) => n.nodeType === Node.TEXT_NODE).map((n) => n.textContent).join("").trim();
      if (!text) continue;
      // WCAG leaves out controls that are switched off
      if ((el as HTMLInputElement).disabled || el.closest(".disabled, :disabled") || (el.closest("label")?.control as HTMLInputElement | null)?.disabled) continue;
      const fg = parse(style.color);
      const bg = backdrop(el);
      if (!fg || fg.a === 0 || !bg) continue;
      const shown = over(fg, bg);
      const ratio = contrast(shown, bg);
      if (ratio < minContrast) report(`low contrast ${ratio.toFixed(2)}: ${describe(el)} "${text.replace(/\s+/g, " ").slice(0, 30)}" is ${hex(shown)} on ${hex(bg)}`);
    }
    return [...found].map(([line, count]) => (count > 1 ? `${line} (x${count})` : line)).sort();
  }, options);
}

/** The faults on the page as it opened, then with each of its tabs shown in turn */
async function audit(page: Page, theme: Theme) {
  // Transitions would let a scan catch a colour half way through changing
  await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
  const isDocument = await page.locator(".main-header").count() === 0;
  if (isDocument && theme !== "light") {
    // Printed and generated documents stay light, whatever the theme (a print preview may put its white page on
    // a pale grey desk, so this asks for light rather than exactly white)
    const background = await page.evaluate(() => {
      const colour = [document.body, document.documentElement].map((e) => getComputedStyle(e).backgroundColor)
        .find((c) => !/rgba\(.*, 0\)$/.test(c)) ?? "rgb(255, 255, 255)";
      return colour.match(/\d+/g)!.slice(0, 3).map(Number);
    });
    expect.soft(Math.min(...background), `a document's background stays light, not rgb(${background})`).toBeGreaterThanOrEqual(200);
  }
  const options = {
    lightBackgrounds: isDark(theme) && !isDocument,
    minContrast: MIN_CONTRAST,
    allow: ALLOW.filter((a) => !a.themes || a.themes.includes(theme)).map((a) => a.selector),
  };
  const problems = new Set(await scan(page, options));
  const tabs = await page.locator('[data-toggle="tab"]:visible, [data-toggle="pill"]:visible').count();
  for (let i = 0; i < tabs; i++) {
    await page.evaluate((i) => {
      const tab = [...document.querySelectorAll('[data-toggle="tab"], [data-toggle="pill"]')].filter((t) => (t as HTMLElement).offsetParent)[i];
      // @ts-expect-error jQuery is the page's
      if (tab) window.jQuery(tab).tab("show");
    }, i);
    await page.waitForTimeout(150);
    for (const p of await scan(page, options)) problems.add(p);
  }
  return [...problems].sort();
}

async function useTheme(page: Page, theme: Theme) {
  // Light the way the mobile app sets it, which also clears any theme chosen on the account page
  const saved = await page.request.post("/api/account/theme.php", { form: theme === "light" ? {} : { theme } });
  expect(await saved.json()).toMatchObject({ result: true });
}

async function open(page: Page, url: string) {
  await page.goto(url, { waitUntil: "load" });
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
}

for (const theme of themes) {
  test.describe(`${theme} theme`, () => {
    test.afterEach(async ({ page }) => {
      await useTheme(page, "light").catch(() => {});
    });

    test.describe("as business A's full user", () => {
      test.beforeEach(async ({ page, tenants: { a, password } }) => {
        await cacheCdn(page.context());
        await login(page, a.users.full.email, password);
        await useTheme(page, theme);
      });
      const pages = businessPages.filter((c) => EVERY_PAGE.includes(theme) || REPRESENTATIVE_PAGES.includes(c.url(placeholders)));
      for (const c of pages.filter((c) => wanted(c.url(placeholders)))) {
        (c.fixme ? test.fixme : test)(`${c.url(placeholders)} fits the theme`, async ({ page, tenants: { a } }) => {
          await open(page, c.url(a));
          expect(await audit(page, theme)).toEqual([]);
        });
      }

      if (wanted("widgets")) {
        test("widgets: Select2 and the date range picker", async ({ page }) => {
          await open(page, "/project/new.php");
          await page.locator("#manager + .select2 .select2-selection").click();
          await expect(page.locator(".select2-dropdown")).toBeVisible();
          const problems = await audit(page, theme);
          await page.keyboard.press("Escape");
          await page.locator("#datePickerInput").click();
          await expect(page.locator(".daterangepicker").first()).toBeVisible();
          problems.push(...await audit(page, theme));
          expect(problems).toEqual([]);
        });

        if (EVERY_PAGE.includes(theme)) test("widgets: a modal with a date picker", async ({ page, tenants: { a } }) => {
          await open(page, `/project/?id=${a.projectId}`);
          await page.locator('a[href="#payments-view"]').click();
          await page.locator('button.newPayment[data-type="1"]').click();
          await expect(page.locator("#newPaymentModal")).toBeVisible();
          await page.locator("#newPaymentModal-form-date").click();
          expect(await audit(page, theme)).toEqual([]);
        });

        test("widgets: red text and outline buttons on a card, a striped table and a card inside a card", async ({ page }) => {
          // Pages only show these with the right records (an overdue invoice on Receivables, an asset on a
          // project's dispatch board), so the same markup is put on a page here
          await open(page, "/");
          await page.evaluate(() => {
            const sample = '<small class="text-danger">12 days overdue</small> <button class="btn btn-outline-secondary">Next</button> <button class="btn btn-outline-primary">Edit</button>';
            document.querySelector(".content-wrapper .content")!.insertAdjacentHTML("afterbegin", `<div class="card"><div class="card-body">${sample}
              <table class="table table-striped"><tbody><tr><td>${sample}</td></tr><tr><td>${sample}</td></tr></tbody></table>
              <div class="card"><div class="card-body">${sample}
                <table class="table table-striped"><tbody><tr><td>${sample}</td></tr><tr><td>${sample}</td></tr></tbody></table>
              </div></div>
            </div></div>`);
          });
          expect(await audit(page, theme)).toEqual([]);
        });

        test("widgets: every dashboard widget, and the dashboard's edit mode", async ({ page }) => {
          const widgets = ["inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding", "myMaintenance", "myCalendar", "projectCalendar",
            "notice", "quickActions", "todayAgenda", "myProjects", "goingOut", "needsAttention", "moneyOwed", "myShifts"];
          const saved = await page.request.post("/api/account/widgetLayout.php", { form: { layout: JSON.stringify(widgets.map((widget) => ({ widget, width: "third" }))) } });
          expect(await saved.json()).toMatchObject({ result: true });
          try {
            await open(page, "/");
            const problems = await audit(page, theme);
            await page.getByRole("button", { name: "Edit dashboard" }).click();
            problems.push(...await audit(page, theme));
            await page.evaluate(() => (window as any).jQuery("#dashboardAddModal").one("shown.bs.modal", () => ((window as any).__addModalShown = true)));
            await page.getByRole("button", { name: "Add a widget" }).click();
            await page.waitForFunction(() => (window as any).__addModalShown === true);
            problems.push(...await audit(page, theme));
            expect(problems).toEqual([]);
          } finally {
            await page.request.post("/api/account/widgetLayout.php", { form: { reset: "1" } });
          }
        });

        if (EVERY_PAGE.includes(theme)) test("widgets: Bootbox, SweetAlert2 and a dropdown menu", async ({ page }) => {
          await open(page, "/");
          await page.locator(".main-header .dropdown > .nav-link").first().click();
          const problems = await audit(page, theme);
          await page.keyboard.press("Escape");
          await page.evaluate(() => { (window as any).bootbox.prompt({ title: "A question", value: "An answer", callback: () => {} }); });
          await expect(page.locator(".bootbox")).toBeVisible();
          problems.push(...await audit(page, theme));
          await page.evaluate(() => { (window as any).bootbox.hideAll(); });
          await expect(page.locator(".bootbox")).toHaveCount(0);
          await page.evaluate(() => { (window as any).Swal.fire({ title: "A question", text: "Some detail", input: "text", inputValue: "An answer", showCancelButton: true }); });
          await expect(page.locator(".swal2-popup")).toBeVisible();
          problems.push(...await audit(page, theme));
          expect(problems).toEqual([]);
        });
      }
    });

    if (EVERY_PAGE.includes(theme)) test.describe("as the super admin", () => {
      test.beforeEach(async ({ page }) => {
        await cacheCdn(page.context());
        await login(page, TEST_USER.email, TEST_USER.password);
        await useTheme(page, theme);
      });
      for (const url of serverPages.filter(wanted)) {
        test(`${url} fits the theme`, async ({ page }) => {
          await open(page, url);
          expect(await audit(page, theme)).toEqual([]);
        });
      }
    });
  });
}

test("the moon button switches between Light and Dark, saves it, and the next page opens in it", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await useTheme(page, "light");
  try {
    await open(page, "/");
    const root = page.locator("html");
    await expect(root).toHaveAttribute("data-theme", "light");
    await page.locator("#toggle-theme").click();
    await expect(root).toHaveAttribute("data-theme", "dark");
    await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
    await expect(page.locator(".main-header")).toHaveClass(/\bnavbar-dark\b/);
    await expect(page.locator("#theme-icon")).toHaveClass(/\bfa-sun\b/);

    await open(page, "/");
    await expect(root).toHaveAttribute("data-theme", "dark");
    await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
    await page.locator("#toggle-theme").click();
    await expect(root).toHaveAttribute("data-theme", "light");
    await expect(page.locator("body")).not.toHaveClass(/\bdark-mode\b/);
    await expect(page.locator(".main-header")).toHaveClass(/\bnavbar-white\b/);
    await open(page, "/");
    await expect(root).toHaveAttribute("data-theme", "light");
  } finally {
    await useTheme(page, "light");
  }
});

test.describe("black theme", () => {
  test("is true black behind the page and its cards", async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
    await useTheme(page, "dark");
    try {
      await open(page, "/");
      await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; }" });
      await page.evaluate(() => document.documentElement.setAttribute("data-theme", "black"));
      // Setting the attribute is all it takes: Black is a dark theme, so AdminLTE's dark mode comes on with it
      await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
      const surfaces = ["body", ".content-wrapper", ".main-header", ".main-footer", ".main-sidebar", ".card"];
      const colours = await page.evaluate((surfaces) => surfaces.map(
        (s) => `${s} ${getComputedStyle(document.querySelector(s)!).backgroundColor}`), surfaces);
      expect(colours).toEqual(surfaces.map((s) => `${s} rgb(0, 0, 0)`));
    } finally {
      await useTheme(page, "light");
    }
  });
});
