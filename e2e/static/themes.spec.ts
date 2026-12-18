import { expect, test } from "@playwright/test";
import { THEME_CHOICES, THEMES, contrast, over, parseColour, themeBlocks } from "../themes";

/**
 * Every theme users can choose (src/common/libs/Themes/themes.php) has a complete block of values in
 * src/static-assets/css/themes.css, says the same about being light or dark, and pairs its colours readably. The
 * pages themselves are checked in a browser by authenticated/theme-audit.spec.ts.
 */
const blocks = themeBlocks();

// The values every theme sets: Light's, as Light is the default every other theme falls back on
const VARIABLES = Object.keys(blocks.light ?? {});

// AdminLTE's colour for the sidebar's links, which the themes don't change
const SIDEBAR_TEXT = "#c2c7d0";
const WHITE = "#fff";

// Light is Bootstrap's and AdminLTE's colours as they are: its pink sidebar highlight under white text is theirs
const LIGHT_AS_IT_WAS = ["sidebar highlight"];

type Pair = { what: string; text: string; on: string; under?: string; min: number; scheme?: "light" | "dark" };
const PAIRS: Pair[] = [
  { what: "text on the page", text: "--theme-text", on: "--theme-page-bg", min: 4.5 },
  { what: "text on a card", text: "--theme-text", on: "--theme-surface", min: 4.5 },
  { what: "text on a raised panel", text: "--theme-text", on: "--theme-surface-raised", min: 4.5 },
  { what: "text on a hovered row", text: "--theme-text", on: "--theme-hover", under: "--theme-surface", min: 4.5 },
  { what: "text on a striped row", text: "--theme-text", on: "--theme-stripe", under: "--theme-surface", min: 4.5 },
  { what: "muted text on a card", text: "--theme-text-muted", on: "--theme-surface", min: 4.5 },
  { what: "muted text on a raised panel", text: "--theme-text-muted", on: "--theme-surface-raised", min: 3 },
  { what: "muted text on the page", text: "--theme-text-muted", on: "--theme-page-bg", min: 3 },
  { what: "links on a card", text: "--theme-link", on: "--theme-surface", min: 3 },
  { what: "links on a raised panel", text: "--theme-link", on: "--theme-surface-raised", min: 3 },
  { what: "links on the page", text: "--theme-link", on: "--theme-page-bg", min: 3 },
  { what: "hovered links on a card", text: "--theme-link-hover", on: "--theme-surface", min: 3 },
  { what: "code on a card", text: "--theme-code", on: "--theme-surface", min: 3 },
  { what: "an input's text", text: "--theme-input-text", on: "--theme-input-bg", min: 4.5 },
  { what: "an input's placeholder", text: "--theme-placeholder", on: "--theme-input-bg", min: 3 },
  { what: "the label beside an input", text: "--theme-input-text", on: "--theme-input-addon-bg", min: 4.5 },
  { what: "text on a plain button", text: "--theme-text", on: "--theme-button", min: 4.5 },
  { what: "text on a hovered plain button", text: "--theme-text", on: "--theme-button-hover", min: 4.5 },
  { what: "the selected thing", text: "--theme-accent-text", on: "--theme-accent", min: 3 },
  { what: "white on green", text: WHITE, on: "--theme-success", min: 3 },
  { what: "red text on a card", text: "--theme-danger-text", on: "--theme-surface", min: 4.5 },
  { what: "red text on a raised panel", text: "--theme-danger-text", on: "--theme-surface-raised", min: 3 },
  { what: "red text on a striped row", text: "--theme-danger-text", on: "--theme-stripe", under: "--theme-surface", min: 3 },
  // A light theme's green text (a dark theme keeps AdminLTE's)
  { what: "green text on a card", text: "--theme-success", on: "--theme-surface", min: 3, scheme: "light" },
  { what: "sidebar links", text: SIDEBAR_TEXT, on: "--theme-sidebar-bg", min: 4.5 },
  { what: "sidebar highlight", text: "--theme-sidebar-highlight-text", on: "--theme-sidebar-highlight", min: 3 },
  { what: "sidebar sub-page highlight", text: "--theme-sidebar-child-active-text", on: "--theme-sidebar-child-active-bg", under: "--theme-sidebar-bg", min: 3 },
];

test("the theme list has Light, Dark and Black, and Match my device first", () => {
  expect(Object.keys(THEME_CHOICES)[0]).toBe("device");
  expect(Object.keys(THEMES)).toEqual(expect.arrayContaining(["light", "dark", "black"]));
  expect(VARIABLES.length).toBeGreaterThan(20);
});

for (const [key, theme] of Object.entries(THEMES)) {
  test(`${theme.name} (${key}) has a complete block of values in themes.css, with the right scheme`, () => {
    const block = blocks[key];
    expect(block, `themes.css has no [data-theme="${key}"] block`).toBeDefined();
    expect(Object.keys(block).sort()).toEqual([...VARIABLES].sort());
    expect(block["--theme-scheme"]).toBe(theme.scheme);
    expect(block["color-scheme"]).toBe(theme.scheme);
  });

  test(`${theme.name} (${key}) pairs its colours readably`, () => {
    const block = blocks[key];
    const value = (name: string) => parseColour(name.startsWith("--") ? block[name] : name);
    const problems: string[] = [];
    for (const pair of PAIRS) {
      if (key === "light" && LIGHT_AS_IT_WAS.includes(pair.what)) continue;
      if (pair.scheme && pair.scheme !== theme.scheme) continue;
      const under = pair.under ? value(pair.under) : undefined;
      const background = under ? over(value(pair.on), under) : value(pair.on);
      if (background[3] !== 1) throw new Error(`${pair.on} in ${key} needs something under it`);
      const ratio = contrast(value(pair.text), background);
      if (ratio < pair.min) problems.push(`${pair.what}: ${ratio.toFixed(2)}:1, under ${pair.min}:1`);
    }
    // A dark theme is dark and a light one light, so AdminLTE's dark mode and the logo suit it
    const surface = value("--theme-surface");
    const text = value("--theme-text");
    const darkSurface = contrast(surface, [0, 0, 0, 1]) < contrast(surface, [255, 255, 255, 1]);
    if (darkSurface !== (theme.scheme === "dark")) problems.push(`its cards are ${darkSurface ? "dark" : "light"} but it says it is ${theme.scheme}`);
    const lightText = contrast(text, [0, 0, 0, 1]) > contrast(text, [255, 255, 255, 1]);
    if (lightText !== (theme.scheme === "dark")) problems.push(`its text is ${lightText ? "light" : "dark"} but it says it is ${theme.scheme}`);
    expect(problems).toEqual([]);
  });
}
