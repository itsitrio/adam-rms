import fs from "fs";
import path from "path";

/**
 * CI runs the suite as several jobs at once, each with its own database. `E2E_SHARD=2/4` picks the second of four
 * parts. Playwright's own --shard splits by number of tests, but ours take from a quarter of a second (one HTTP
 * call) to several seconds (a browser opening a page), so that leaves one part far longer than the rest. Instead,
 * whole spec files are shared out so each part takes about as long, using how long each spec took in a recent run
 * (spec-times.json; a spec not listed there counts as SECONDS_IF_UNKNOWN). Every spec file runs in exactly one part,
 * which static/shards.spec.ts checks. Without E2E_SHARD every spec runs, as before.
 *
 * To refresh spec-times.json after a full run: node ci/specTimes.js playwright-report/results.json > ci/spec-times.json
 */
export const SECONDS_IF_UNKNOWN = 10;
const SPEC_DIRS = ["static", "public", "authenticated"];
const root = path.join(__dirname, "..");

/** Every spec file the projects in playwright.config.ts run, relative to e2e/ with forward slashes */
export function allSpecs() {
  return SPEC_DIRS.flatMap((dir) =>
    fs.readdirSync(path.join(root, dir), { recursive: true, encoding: "utf8" })
      .filter((file) => file.endsWith(".spec.ts"))
      .map((file) => `${dir}/${file.split(path.sep).join("/")}`),
  ).sort();
}

export function specTimes(): Record<string, number> {
  return JSON.parse(fs.readFileSync(path.join(__dirname, "spec-times.json"), "utf8"));
}

/** Shares `specs` out into `total` parts of about equal time: longest first, each to the part with the least so far */
export function splitSpecs(specs: string[], times: Record<string, number>, total: number) {
  const seconds = (spec: string) => times[spec] ?? SECONDS_IF_UNKNOWN;
  const parts = Array.from({ length: total }, () => ({ specs: [] as string[], seconds: 0 }));
  for (const spec of [...specs].sort((a, b) => seconds(b) - seconds(a) || a.localeCompare(b))) {
    const part = parts.reduce((least, p) => (p.seconds < least.seconds ? p : least));
    part.specs.push(spec);
    part.seconds += seconds(spec);
  }
  return parts;
}

/** Matches the spec files in the other parts, for testIgnore; undefined when E2E_SHARD isn't set */
export function specsInOtherShards(): RegExp | undefined {
  const shard = process.env.E2E_SHARD;
  if (!shard) return undefined;
  const match = shard.match(/^(\d+)\/(\d+)$/);
  const [current, total] = match ? [Number(match[1]), Number(match[2])] : [0, 0];
  if (current < 1 || current > total) throw new Error(`E2E_SHARD should be like 2/4, not "${shard}"`);

  const others = splitSpecs(allSpecs(), specTimes(), total).flatMap((part, i) => (i === current - 1 ? [] : part.specs));
  const escaped = others.map((spec) => spec.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"));
  // Matches nothing if this part has every spec (E2E_SHARD=1/1)
  return new RegExp(escaped.length ? `/(${escaped.join("|")})$` : "^$");
}
