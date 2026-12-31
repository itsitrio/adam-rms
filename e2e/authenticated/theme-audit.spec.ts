import type { BrowserContext, Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { BASE_URL, TEST_USER } from "../env";
import { businessPages, modalProblems, placeholders, prepared, problemsOpening, serverPages } from "../pages";
import { dbQuery, expect, formData, succeeded, test as base } from "../tenants";
import { THEMES } from "../themes";

/**
 * Opens every page at a desktop's width, once, and checks everything that needs it open.
 *
 * First, that it isn't broken: a PHP fatal error or uncaught exception (DEV_MODE prints them), a 5xx, the 404 page, or an
 * uncaught JavaScript error (see problemsOpening). Most pages are driven by inline jQuery that no other test runs, so
 * this is what notices a PR that breaks a script or a template on a page nobody clicked through. Its modals are then
 * opened, to check none is written inside an element that scrolls and each can be used (see modalProblems).
 *
 * Then it puts the page in every theme and fails on anything that doesn't fit the theme:
 *   - in a dark theme, a light background (a white card, input, table row, dropdown, picker...) showing
 *   - in any theme, text that doesn't stand out from what's behind it
 * Printed pages and generated documents have no theme: they must stay white (or a pale print preview), whatever
 * the user chose.
 *
 * Each theme is put on the open page in turn, as the account page's picker does (by changing
 * the root element's data-theme), and scanned, with each of its tabs shown. Light, Dark and Black are checked on
 * every page. The other themes are the same rules with other values (static/themes.spec.ts checks those values
 * pair readably), so they're checked on a representative few pages and the widgets. A failure names the theme
 * (the start of the line), the page (the test) and the element. "A saved theme" below checks the other way in:
 * that a theme the user saved is what the server draws first.
 *
 * The pages are listed in ../pages.ts. pages-render.spec.ts opens them again at a phone's width.
 *
 * While working on it, narrow it down with environment variables:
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
const allThemes = Object.keys(THEMES).filter((t) => !process.env.THEME_AUDIT_THEMES || process.env.THEME_AUDIT_THEMES.split(",").includes(t));
const themes = allThemes.filter((t) => EVERY_PAGE.includes(t));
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
  { selector: ".brandingPreview", why: "server/branding.php previews each image on the background it is shown on (the white login box, the dark email header)" },
  { selector: ".fc-event", why: "calendar events are drawn in the colours a business chose for their project status" },
  {
    selector: ".daterangepicker td.off",
    why: "days outside the month shown, faded on purpose like a switched-off control",
  },
  // Light keeps Bootstrap's and AdminLTE's greys. These fall short of 3:1 in it, and changing them would
  // change how Light looks, which is a separate decision; the dark themes get readable colours for them.
  { selector: ".btn-tool", themes: ["light"], why: "AdminLTE's pale grey card tool buttons" },
  { selector: ".select2-selection__choice__remove", themes: ["light"], why: "Select2's pale 'x' on a chosen item" },
  { selector: ".timeline-item > .time", themes: ["light"], why: "the pale grey time on a comment" },
];

type ThemeOptions = { theme: Theme; dark: boolean; allow: string[] };

/**
 * The faults on a loaded page in each of these themes: one line each (repeats of the same fault counted once),
 * starting with the theme. The page as it opened is scanned, then each of its tabs shown in turn; at each step
 * every theme is put on the page (as the picker does, by changing the root element's data-theme) and scanned.
 * It all runs in the page, in one call, which keeps a page with many tabs and themes quick.
 */
async function auditEach(page: Page, themes: Theme[]): Promise<string[]> {
  const options: ThemeOptions[] = themes.map((theme) => ({
    theme,
    dark: isDark(theme),
    allow: ALLOW.filter((a) => !a.themes || a.themes.includes(theme)).map((a) => a.selector),
  }));
  // Transitions would let a scan catch a colour half way through changing
  await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
  return page.evaluate(async ({ themes, minContrast }) => {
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
    const skip = new Set(["SCRIPT", "STYLE", "NOSCRIPT", "TEMPLATE", "OPTION", "OPTGROUP", "BR", "IMG", "CANVAS", "VIDEO", "IFRAME", "svg"]);
    const textInputs = new Set(["text", "search", "email", "number", "tel", "url", "password", "date", "datetime-local", "time", "month", "submit", "button", "reset"]);
    const isDocument = !document.querySelector(".main-header");
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

    /** Every visible element that doesn't fit the theme now on the page */
    function scan({ dark, allow }: { dark: boolean; allow: string[] }, report: (line: string) => void) {
      const lightBackgrounds = dark && !isDocument;
      // What's painted behind an element's content: its own background and its ancestors', down to the first
      // opaque one. null if a gradient is in the way and the colour can't be known.
      const canvas = parse(getComputedStyle(document.documentElement).backgroundColor);
      const base: Colour = canvas && canvas.a > 0 ? { ...canvas, a: 1 } : { r: 255, g: 255, b: 255, a: 1 };
      const backdrops = new Map<Element | null, Colour | null>();
      const backdrop = (el: Element | null): Colour | null => {
        if (!el) return base;
        if (backdrops.has(el)) return backdrops.get(el)!;
        const style = getComputedStyle(el);
        let result: Colour | null;
        if (style.backgroundImage.includes("gradient")) result = null;
        else {
          const own = parse(style.backgroundColor);
          if (own && own.a >= 1) result = { ...own, a: 1 };
          else {
            const behind = backdrop(el.parentElement);
            result = behind && own && own.a > 0 ? over(own, behind) : behind;
          }
        }
        backdrops.set(el, result);
        return result;
      };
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
    }

    const found = themes.map(() => new Map<string, number>());
    async function scanEveryTheme() {
      for (const [i, theme] of themes.entries()) {
        const report = (line: string) => found[i].set(line, (found[i].get(line) ?? 0) + 1);
        document.documentElement.setAttribute("data-theme", theme.theme);
        await settle(); // The template's observer switches AdminLTE's dark mode on or off
        if (isDocument) {
          // Printed and generated documents stay light, whatever the theme (a print preview may put its white page
          // on a pale grey desk, so this asks for light rather than exactly white)
          const colour = [document.body, document.documentElement].map((e) => getComputedStyle(e).backgroundColor)
            .find((c) => !/rgba\(.*, 0\)$/.test(c)) ?? "rgb(255, 255, 255)";
          if (Math.min(...colour.match(/\d+/g)!.slice(0, 3).map(Number)) < 200) report(`a document's background isn't light: ${colour}`);
        } else if (document.body.classList.contains("dark-mode") !== theme.dark) {
          report(`AdminLTE's dark mode is ${theme.dark ? "off" : "on"}`);
        }
        scan(theme, report);
      }
    }

    await scanEveryTheme();
    // Tabs in a tab bar's "More" menu count too, though the menu is closed
    const visibleTabs = () => [...document.querySelectorAll('[data-toggle="tab"], [data-toggle="pill"]')]
      .filter((t) => (t as HTMLElement).offsetParent || t.closest(".tab-bar-more"));
    const tabs = visibleTabs().length;
    for (let i = 0; i < tabs; i++) {
      const tab = visibleTabs()[i];
      if (!tab) continue;
      // @ts-expect-error jQuery is the page's
      window.jQuery(tab).tab("show");
      await new Promise((resolve) => setTimeout(resolve, 50));
      await scanEveryTheme();
    }
    return themes.flatMap((theme, i) => [...found[i]].map(([line, count]) => `${theme.theme}: ${count > 1 ? `${line} (x${count})` : line}`)).sort();
  }, { themes: options, minContrast: MIN_CONTRAST });
}

async function open(page: Page, url: string) {
  await page.goto(url, { waitUntil: "load" });
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
}

type StorageState = Awaited<ReturnType<BrowserContext["storageState"]>>;
type Who = "businessUser" | "superAdmin";

/**
 * The audit only reads pages, so each user logs in once per worker (through the API, not the form) and every test
 * reuses that session. Their stored theme is set to Light when they log in and the audit never saves one: it puts
 * each theme on the loaded page instead, so a test that fails half way can't leave the next one in another theme.
 */
const test = base.extend<{ who: Who }, { sessions: Record<Who, StorageState> }>({
  who: ["businessUser", { option: true }],
  sessions: [
    async ({ playwright, seeded }, use) => {
      const sessions = {} as Record<Who, StorageState>;
      const users: Record<Who, { email: string; password: string }> = {
        businessUser: { email: seeded.a.users.full.email, password: seeded.password },
        superAdmin: TEST_USER,
      };
      for (const [who, user] of Object.entries(users) as [Who, { email: string; password: string }][]) {
        const request = await playwright.request.newContext({ baseURL: BASE_URL });
        const login = await request.post("/api/login/login.php", { form: { formInput: user.email, password: user.password } });
        expect(await login.json(), `logging in as ${user.email}`).toMatchObject({ result: true });
        const light = await request.post("/api/account/theme.php", { form: { theme: "light" } });
        expect(await light.json()).toMatchObject({ result: true });
        sessions[who] = await request.storageState();
        await request.dispose();
      }
      await use(sessions);
    },
    { scope: "worker" },
  ],
  storageState: async ({ sessions, who }, use) => use(sessions[who]),
  page: async ({ page }, use) => {
    await cacheCdn(page.context());
    await use(page);
  },
});

/** The URL as the test titles show it, and whether the colour themes are checked on it too */
const themesFor = (url: string) => (REPRESENTATIVE_PAGES.includes(url) ? allThemes : themes);

test.describe("as business A's full user", () => {
  for (const c of businessPages.filter((c) => wanted(c.url(placeholders)))) {
    const url = c.url(placeholders);
    (c.fixme ? test.fixme : test)(`${url} renders without errors and fits ${REPRESENTATIVE_PAGES.includes(url) ? "every theme" : "Light, Dark and Black"}`, async ({ page, tenants: { a } }) => {
      await prepared(c, a, async () => {
        expect(await problemsOpening(page, c.url(a))).toEqual([]);
        expect(await modalProblems(page)).toEqual([]); // before the audit, which leaves another tab open: modals in hidden tabs are skipped
        expect(await auditEach(page, themesFor(url))).toEqual([]);
      });
    });
  }

  if (wanted("/project/list.php")) {
    test("/project/list.php with an archived project and its sub-project fits every theme", async ({ page, tenants: { a } }) => {
      // The muted "archived" and the shaded sub-project rows are only there with both, on the table that shows them together
      const [{ archived }] = dbQuery<{ archived: number }>("SELECT projects_archived archived FROM projects WHERE projects_id = ?", [a.projectId]);
      dbQuery("UPDATE projects SET projects_archived = 1 WHERE projects_id = ?", [a.projectId]);
      try {
        await open(page, `/project/list.php?view=table&archived=all&q=${encodeURIComponent(`${a.marker} project`)}`);
        await page.locator(".projectSubToggle").first().click();
        await expect(page.locator("tr.projectSubRow", { hasText: `${a.marker} sub-project` })).toBeVisible();
        await expect(page.locator("tr", { hasText: "· archived" }).first()).toBeVisible();
        expect(await auditEach(page, allThemes)).toEqual([]);
      } finally {
        dbQuery("UPDATE projects SET projects_archived = ? WHERE projects_id = ?", [archived, a.projectId]);
      }
    });
  }

  if (wanted("/project/?id=")) {
    test("a project's finance tab with suppliers on its sales and subrentals fits every theme", async ({ page, asA, tenants: { a } }) => {
      // A supplier's heading row is only there when a sales or subrental line names a supplier
      const added: number[] = [];
      try {
        for (const type of [2, 3]) {
          const response = await asA.api("/api/projects/newPayment.php", { formData: formData({
            projects_id: a.projectId, payments_type: type, payments_amount: "5.00", payments_quantity: 1, payments_date: "2030-01-02",
            payments_reference: "theme audit", payments_method: "", payments_supplier: "Theme audit supplier", payments_comment: "",
          }) });
          expect(succeeded(response), response.body.slice(0, 300)).toBe(true);
          added.push(dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [a.projectId])[0].id);
        }
        await open(page, `/project/?id=${a.projectId}`);
        await expect(page.locator("#payments-view td", { hasText: "Theme audit supplier" })).toHaveCount(2);
        expect(await auditEach(page, allThemes)).toEqual([]);
      } finally {
        for (const id of added) await asA.api("/api/projects/deletePayment.php", { payments_id: id });
      }
    });
  }

  if (wanted("icons")) {
    test("icons with a colour of their own and list rows fit every theme", async ({ page, tenants: { a } }) => {
      // The scan above reads text, and these are icons alone: the print, edit and download icons on a project's
      // notes and files, and the information icon by an asset on a maintenance job. The rows they sit on are
      // AdminLTE's "todo list", which has one grey for every dark theme: the scan doesn't mind a grey that isn't light
      const places = [
        { url: `/project/?id=${a.projectId}`, tab: "#file-view", icons: "#file-view .tools a" },
        { url: `/maintenance/job.php?id=${a.maintenanceJobId}`, tab: null, icons: ".tools i.fa-info-circle" },
      ];
      const problems: string[] = [];
      for (const place of places) {
        await open(page, place.url);
        if (place.tab) await page.locator(`a.nav-link[href="${place.tab}"]`).click();
        expect(await page.locator(place.icons).count(), place.icons).toBeGreaterThan(0);
        problems.push(...await page.evaluate(async ({ icons, themes, min }) => {
          const parse = (value: string) => (value.match(/[\d.]+/g) || []).map(Number);
          const luminance = ([r, g, b]: number[]) => {
            const f = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
            return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
          };
          const found: string[] = [];
          for (const theme of themes) {
            (window as any).changeTheme(theme);
            // The page takes the theme's light or dark look a moment after its colours
            await new Promise((done) => setTimeout(done, 0));
            for (const icon of document.querySelectorAll(icons)) {
              // What's behind the icon: the nearest thing with a solid background
              let behind = [255, 255, 255];
              for (let e: Element | null = icon; e; e = e.parentElement) {
                const colour = parse(getComputedStyle(e).backgroundColor);
                if (colour.length === 3 || colour[3] === 1) { behind = colour; break; }
              }
              const [l1, l2] = [luminance(parse(getComputedStyle(icon).color)), luminance(behind)];
              const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
              if (ratio < min) found.push(`${theme}: ${icons} has contrast ${ratio.toFixed(2)}`);
            }
            // A row is the theme's raised surface, as a callout or a table's heading is
            const raised = document.createElement("div");
            raised.style.backgroundColor = "var(--theme-surface-raised)";
            document.body.append(raised);
            const wanted = getComputedStyle(raised).backgroundColor;
            raised.remove();
            for (const row of document.querySelectorAll(".todo-list > li")) {
              const colour = getComputedStyle(row).backgroundColor;
              if (colour !== wanted) found.push(`${theme}: a list row is ${colour}, and the theme's raised surface is ${wanted}`);
            }
          }
          return [...new Set(found)];
        }, { icons: place.icons, themes: allThemes, min: MIN_CONTRAST }));
      }
      expect(problems).toEqual([]);
    });
  }

  if (wanted("widgets")) {
    test("widgets: Select2 and the date range picker", async ({ page }) => {
      await open(page, "/project/new.php");
      await page.locator("#manager + .select2 .select2-selection").click();
      await expect(page.locator(".select2-dropdown")).toBeVisible();
      const problems = await auditEach(page, allThemes);
      await page.keyboard.press("Escape");
      await page.locator("#datePickerInput").click();
      await expect(page.locator(".daterangepicker").first()).toBeVisible();
      problems.push(...await auditEach(page, allThemes));
      expect(problems).toEqual([]);
    });

    test("widgets: a modal with a date picker", async ({ page, tenants: { a } }) => {
      await open(page, `/project/?id=${a.projectId}`);
      await page.locator('a[href="#payments-view"]').click();
      await page.locator('button.newPayment[data-type="1"]').click();
      await expect(page.locator("#newPaymentModal")).toBeVisible();
      await page.locator("#newPaymentModal-form-date").click();
      expect(await auditEach(page, themes)).toEqual([]);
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
      expect(await auditEach(page, allThemes)).toEqual([]);
    });

    test("widgets: every dashboard widget, and the dashboard's edit mode", async ({ page }) => {
      const widgets = ["inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding", "myMaintenance", "myCalendar", "projectCalendar",
        "notice", "quickActions", "todayAgenda", "myProjects", "goingOut", "needsAttention", "moneyOwed", "purchaseOrdersToDo", "vendorBillsToDo", "myShifts"];
      const saved = await page.request.post("/api/account/widgetLayout.php", { form: { layout: JSON.stringify(widgets.map((widget) => ({ widget, width: "third" }))) } });
      expect(await saved.json()).toMatchObject({ result: true });
      try {
        await open(page, "/");
        const problems = await auditEach(page, allThemes);
        await page.getByRole("button", { name: "Edit dashboard" }).click();
        problems.push(...await auditEach(page, allThemes));
        await page.evaluate(() => (window as any).jQuery("#dashboardAddModal").one("shown.bs.modal", () => ((window as any).__addModalShown = true)));
        await page.getByRole("button", { name: "Add a widget" }).click();
        await page.waitForFunction(() => (window as any).__addModalShown === true);
        problems.push(...await auditEach(page, allThemes));
        expect(problems).toEqual([]);
      } finally {
        await page.request.post("/api/account/widgetLayout.php", { form: { reset: "1" } });
      }
    });

    test("widgets: Bootbox, SweetAlert2 and a dropdown menu", async ({ page }) => {
      await open(page, "/");
      await page.locator(".main-header .dropdown > .nav-link").first().click();
      const problems = await auditEach(page, themes);
      await page.keyboard.press("Escape");
      await page.evaluate(() => { (window as any).bootbox.prompt({ title: "A question", value: "An answer", callback: () => {} }); });
      await expect(page.locator(".bootbox")).toBeVisible();
      problems.push(...await auditEach(page, themes));
      await page.evaluate(() => { (window as any).bootbox.hideAll(); });
      await expect(page.locator(".bootbox")).toHaveCount(0);
      await page.evaluate(() => { (window as any).Swal.fire({ title: "A question", text: "Some detail", input: "text", inputValue: "An answer", showCancelButton: true }); });
      await expect(page.locator(".swal2-popup")).toBeVisible();
      problems.push(...await auditEach(page, themes));
      expect(problems).toEqual([]);
    });
  }
});

test.describe("as the super admin", () => {
  test.use({ who: "superAdmin" });
  for (const url of serverPages.filter(wanted)) {
    // server/brandingPreview.php is the login page, which has its own look and no themes
    const themed = url !== "/server/brandingPreview.php";
    test(`${url} renders without errors${themed ? " and fits Light, Dark and Black" : ""}`, async ({ page }) => {
      expect(await problemsOpening(page, url)).toEqual([]);
      expect(await modalProblems(page)).toEqual([]);
      if (themed) expect(await auditEach(page, themes)).toEqual([]);
    });
  }
});

/*
 * The audit puts themes on loaded pages. These check the other way in: a theme the user saved is what the server
 * draws, from the first moment, and printed documents stay white whatever is saved. They use business A's limited
 * user, so the audit's user is never left with a saved theme.
 */
test.describe("a saved theme", () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  async function loginAs(page: Page, email: string, password: string) {
    const login = await page.request.post("/api/login/login.php", { form: { formInput: email, password } });
    expect(await login.json()).toMatchObject({ result: true });
  }
  async function save(page: Page, theme: Theme) {
    const saved = await page.request.post("/api/account/theme.php", { form: { theme } });
    expect(await saved.json()).toMatchObject({ result: true });
  }

  test("is what the server draws first, with no flash of another theme", async ({ page, tenants: { a, password } }) => {
    await loginAs(page, a.users.limited.email, password);
    // The theme, dark mode and top bar as the page's <body> starts, before anything in it is drawn
    await page.addInitScript(() => {
      new MutationObserver((_, observer) => {
        const header = document.querySelector(".main-header");
        if (!header) return;
        (window as any).__first = {
          theme: document.documentElement.getAttribute("data-theme"),
          darkMode: document.body.classList.contains("dark-mode"),
          themed: document.body.classList.contains("themed"),
          navbarDark: header.classList.contains("navbar-dark"),
        };
        observer.disconnect();
      }).observe(document, { childList: true, subtree: true });
    });
    try {
      for (const theme of ["dark", "black", "crimson", "sepia", "light"]) {
        await save(page, theme);
        await page.goto("/");
        const dark = isDark(theme);
        expect(await page.evaluate(() => (window as any).__first), theme).toEqual({ theme, darkMode: dark, themed: theme !== "light", navbarDark: dark });
        // The corner button shows what pressing it gives: a sun for a light theme, a filled circle for Black, a moon for a dark one
        const next = THEMES[theme].next!;
        expect(await page.locator("#theme-icon").getAttribute("class"), theme).toContain(THEMES[next].scheme === "light" ? "fa-sun" : next === "black" ? "fa-circle" : "fa-moon");
        // A printed document has no theme
        if (theme !== "light") {
          await page.goto(`/project/projectInvoice.php?id=${a.projectId}`);
          const colour = await page.evaluate(() => [document.body, document.documentElement].map((e) => getComputedStyle(e).backgroundColor)
            .find((c) => !/rgba\(.*, 0\)$/.test(c)) ?? "rgb(255, 255, 255)");
          expect(Math.min(...colour.match(/\d+/g)!.slice(0, 3).map(Number)), `the invoice in ${theme} is ${colour}`).toBeGreaterThanOrEqual(200);
        }
      }
    } finally {
      await save(page, "light");
    }
  });

  test("the moon button takes Light, Dark and Black in turn, saves it, and the next page opens in it", async ({ page, tenants: { a, password } }) => {
    await loginAs(page, a.users.limited.email, password);
    await save(page, "light");
    try {
      await open(page, "/");
      const root = page.locator("html");
      await expect(root).toHaveAttribute("data-theme", "light");
      await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
      await page.locator("#toggle-theme").click();
      await expect(root).toHaveAttribute("data-theme", "dark");
      await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
      await expect(page.locator(".main-header")).toHaveClass(/\bnavbar-dark\b/);
      await expect(page.locator("#theme-icon")).toHaveClass(/\bfa-circle\b/);

      await open(page, "/");
      await expect(root).toHaveAttribute("data-theme", "dark");
      await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
      await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
      await page.locator("#toggle-theme").click();
      await expect(root).toHaveAttribute("data-theme", "black");
      await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
      await expect(page.locator("#theme-icon")).toHaveClass(/\bfa-sun\b/);

      await open(page, "/");
      await expect(root).toHaveAttribute("data-theme", "black");
      await page.locator("#account-menu-button").click(); // The light/dark button is in the account menu
      await page.locator("#toggle-theme").click();
      await expect(root).toHaveAttribute("data-theme", "light");
      await expect(page.locator("body")).not.toHaveClass(/\bdark-mode\b/);
      await expect(page.locator(".main-header")).toHaveClass(/\bnavbar-white\b/);
      await open(page, "/");
      await expect(root).toHaveAttribute("data-theme", "light");
    } finally {
      await save(page, "light");
    }
  });

  test("Black is true black behind the page and its cards", async ({ page, tenants: { a, password } }) => {
    await loginAs(page, a.users.limited.email, password);
    await save(page, "black");
    try {
      await open(page, "/");
      await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; }" });
      await expect(page.locator("body")).toHaveClass(/\bdark-mode\b/);
      const surfaces = ["body", ".content-wrapper", ".main-header", ".main-footer", ".main-sidebar", ".card"];
      const colours = await page.evaluate((surfaces) => surfaces.map(
        (s) => `${s} ${getComputedStyle(document.querySelector(s)!).backgroundColor}`), surfaces);
      expect(colours).toEqual(surfaces.map((s) => `${s} rgb(0, 0, 0)`));
    } finally {
      await save(page, "light");
    }
  });
});
