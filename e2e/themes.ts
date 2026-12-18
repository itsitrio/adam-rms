import { execFileSync } from "child_process";
import fs from "fs";
import path from "path";
import { PHP_BINARY } from "./env";

/**
 * The themes users can choose, read from the one list the app uses (src/common/libs/Themes/themes.php), and the
 * values each one sets in src/static-assets/css/themes.css.
 */
const repoRoot = path.join(__dirname, "..");

/**
 * A choice on the account page. A theme has a scheme and the theme the top bar's button moves to (next); a "Match
 * my device" choice has no scheme, but the light and dark themes it shows. Each belongs to a colour.
 */
export type ThemeChoice = { name: string; label: string; colour: string; scheme: "light" | "dark" | null; next?: string; light?: string; dark?: string };

const list: { choices: Record<string, ThemeChoice>; colours: Record<string, string> } = JSON.parse(
  execFileSync(PHP_BINARY, ["-r", 'require "src/common/libs/Themes/themes.php"; echo json_encode(["choices" => themeChoices(), "colours" => THEME_COLOURS]);'], { cwd: repoRoot, encoding: "utf8" }),
);

/** Every choice on the account page, keyed by the value saved, in the order offered: "device" first */
export const THEME_CHOICES = list.choices;

/** The colours, in the order offered: key => name */
export const THEME_COLOURS = list.colours;

/** The themes themselves (every choice but the "Match my device" ones) */
export const THEMES = Object.fromEntries(Object.entries(THEME_CHOICES).filter(([, choice]) => choice.scheme !== null)) as Record<
  string,
  ThemeChoice & { scheme: "light" | "dark" }
>;

/** The variables each [data-theme="..."] block in themes.css sets */
export function themeBlocks(): Record<string, Record<string, string>> {
  const css = fs.readFileSync(path.join(repoRoot, "src", "static-assets", "css", "themes.css"), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
  const blocks: Record<string, Record<string, string>> = {};
  for (const match of css.matchAll(/((?:[^{}]*?\[data-theme="[a-z-]+"\][^{},]*,?\s*)+)\{([^{}]*)\}/g)) {
    const values: Record<string, string> = {};
    for (const declaration of match[2].matchAll(/(--theme-[a-z-]+|color-scheme)\s*:\s*([^;]+);/g)) values[declaration[1]] = declaration[2].trim();
    if (Object.keys(values).length === 0) continue;
    for (const name of match[1].matchAll(/\[data-theme="([a-z-]+)"\]/g)) blocks[name[1]] = values;
  }
  return blocks;
}

type Rgba = [number, number, number, number];

/** A colour as themes.css writes one: #rgb, #rrggbb, rgb() or rgba() */
export function parseColour(value: string): Rgba {
  let m = value.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
  if (m) {
    const hex = m[1].length === 3 ? [...m[1]].map((c) => c + c).join("") : m[1];
    return [parseInt(hex.slice(0, 2), 16), parseInt(hex.slice(2, 4), 16), parseInt(hex.slice(4, 6), 16), 1];
  }
  m = value.match(/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/);
  if (m) return [Number(m[1]), Number(m[2]), Number(m[3]), m[4] === undefined ? 1 : Number(m[4])];
  throw new Error(`Not a colour: ${value}`);
}

/** A colour drawn over another (which must be opaque) */
export function over(top: Rgba, under: Rgba): Rgba {
  const a = top[3];
  return [top[0] * a + under[0] * (1 - a), top[1] * a + under[1] * (1 - a), top[2] * a + under[2] * (1 - a), 1];
}

function luminance([r, g, b]: Rgba): number {
  const channel = (c: number) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

/** WCAG contrast ratio between two opaque colours */
export function contrast(a: Rgba, b: Rgba): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}
