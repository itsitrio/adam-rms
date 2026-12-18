import fs from "fs";
import path from "path";

/**
 * CI runs the suite as several jobs at once, each with its own database. `E2E_SHARD=2/4` picks the second of four
 * parts. Playwright's own --shard splits by number of tests, but ours take from a quarter of a second (one HTTP
 * call) to several seconds (a browser opening a page), so that leaves one part far longer than the rest. Instead,
 * whole spec files are shared out so each part takes about as long, using how long each spec took in a recent run
 * (spec-times.json; a spec not listed there counts as SECONDS_IF_UNKNOWN). Every spec file runs in exactly one part.
 *
 * To refresh spec-times.json after a full run: node ci/specTimes.js playwright-report/results.json > ci/spec-times.json
 */
const SECONDS_IF_UNKNOWN = 10;
const SPEC_DIRS = ["static", "public", "authenticated"];

/** Spec files (relative to e2e/, with forward slashes) in the other parts, for testIgnore; undefined when not sharded */
export function specsInOtherShards(): RegExp | undefined {
  const shard = process.env.E2E_SHARD;
  if (!shard) return undefined;
  const match = shard.match(/^(\d+)\/(\d+)$/);
  const [current, total] = match ? [Number(match[1]), Number(match[2])] : [0, 0];
  if (current < 1 || current > total) throw new Error(`E2E_SHARD should be like 2/4, not "${shard}"`);

  const root = path.join(__dirname, "..");
  const times: Record<string, number> = JSON.parse(fs.readFileSync(path.join(__dirname, "spec-times.json"), "utf8"));
  const seconds = (spec: string) => times[spec] ?? SECONDS_IF_UNKNOWN;
  const specs = SPEC_DIRS.flatMap((dir) =>
    fs.readdirSync(path.join(root, dir), { recursive: true, encoding: "utf8" })
      .filter((file) => file.endsWith(".spec.ts"))
      .map((file) => `${dir}/${file.split(path.sep).join("/")}`),
  );

  // Longest first, each to the part with the least so far
  const load = new Array(total).fill(0);
  const others: string[] = [];
  for (const spec of specs.sort((a, b) => seconds(b) - seconds(a) || a.localeCompare(b))) {
    const part = load.indexOf(Math.min(...load));
    load[part] += seconds(spec);
    if (part !== current - 1) others.push(spec);
  }
  const escaped = others.map((spec) => spec.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"));
  // Matches nothing if this part has every spec (E2E_SHARD=1/1)
  return new RegExp(escaped.length ? `/(${escaped.join("|")})$` : "^$");
}
