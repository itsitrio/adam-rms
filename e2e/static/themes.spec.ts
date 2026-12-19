import fs from "fs";
import path from "path";
import { expect, test } from "@playwright/test";
import { THEME_CHOICES, THEME_COLOURS, THEMES, contrast, over, parseColour, themeBlocks } from "../themes";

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
  { what: "white on a primary button", text: WHITE, on: "--theme-primary", min: 3 },
  { what: "white on a hovered primary button", text: WHITE, on: "--theme-primary-hover", min: 3 },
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

test("every colour has a light and a dark version and a Match my device, and the corner button moves within the colour", () => {
  const problems: string[] = [];
  for (const [key, choice] of Object.entries(THEME_CHOICES)) {
    // users_theme is a VARCHAR(32), and the key goes in a data-theme="..." attribute
    if (!/^[a-z-]{1,32}$/.test(key)) problems.push(`${key}: not a key users_theme can hold`);
    if (!THEME_COLOURS[choice.colour]) problems.push(`${key}: no colour ${choice.colour}`);
  }
  for (const colour of Object.keys(THEME_COLOURS)) {
    const themes = Object.entries(THEMES).filter(([, theme]) => theme.colour === colour);
    const devices = Object.entries(THEME_CHOICES).filter(([, choice]) => choice.colour === colour && choice.scheme === null);
    const light = themes.filter(([, theme]) => theme.scheme === "light");
    if (light.length !== 1 || themes.length - light.length < 1) problems.push(`${colour}: has ${light.length} light and ${themes.length - light.length} dark versions`);
    if (devices.length !== 1) { problems.push(`${colour}: has ${devices.length} Match my device choices`); continue; }
    const [deviceKey, device] = devices[0];
    for (const scheme of ["light", "dark"] as const) {
      const shown = THEMES[device[scheme]!];
      if (!shown || shown.colour !== colour || shown.scheme !== scheme) problems.push(`${deviceKey}: its ${scheme} version ${device[scheme]} isn't ${colour}'s ${scheme} version`);
    }
    // The button goes from a colour's light version to its dark one and back; Light, Dark and Black take turns
    for (const [key, theme] of themes) {
      const next = THEMES[theme.next!];
      if (!next || next.colour !== colour) problems.push(`${key}: the button goes to ${theme.next}, not a version of ${colour}`);
    }
    if (colour !== "standard") {
      for (const [key, theme] of themes) if (THEMES[theme.next!]?.scheme === theme.scheme) problems.push(`${key}: the button doesn't change light to dark or back`);
    }
  }
  expect(problems).toEqual([]);
  expect(["light", "dark", "black", "light"].map((key, i, keys) => i === 0 || THEMES[keys[i - 1]].next === key)).toEqual([true, true, true, true]);
  expect(THEME_CHOICES.device).toMatchObject({ light: "light", dark: "dark" });
  // Keys saved before colours had two versions keep their meaning
  for (const [key, scheme] of Object.entries({ light: "light", ash: "dark", dark: "dark", black: "dark", midnight: "dark", forest: "dark", dusk: "dark", crimson: "dark", sepia: "light", mint: "light", rose: "light" })) {
    expect(THEMES[key]?.scheme, key).toBe(scheme);
  }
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

test("Light, Dark and Black wear AnthroRMS's purple and orange, not upstream AdamRMS's pink", () => {
  // Upstream's pinks: Bootstrap's pink (its code colour and the sidebar's highlight), its paler version, and the
  // website's. The colour themes choose their own colours (Rose is meant to be pink)
  const pinks = ["#e83e8c", "#f998b1", "#f39fc6", "#f77e9d"];
  for (const key of ["light", "dark", "black"]) {
    const block = blocks[key];
    expect(Object.entries(block).filter(([, value]) => pinks.includes(value.toLowerCase())), key).toEqual([]);
    expect(block["--theme-sidebar-highlight"], key).toBe("#ff9000");
  }
  expect(blocks.light["--theme-primary"]).toBe("#2b007c");
  const template = fs.readFileSync(path.join(__dirname, "..", "..", "src", "assets", "template.twig"), "utf8");
  expect(template).not.toMatch(/sidebar-(dark|light)-pink/);
});
