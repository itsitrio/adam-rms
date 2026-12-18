import path from "path";
import { expect, test } from "@playwright/test";
import { allSpecs, specsInOtherShards, specTimes, splitSpecs } from "../ci/shard";

/**
 * CI runs the suite in parts (E2E_SHARD=i/N, see ci/shard.ts). Each part leaves out the other parts' spec files, so
 * a mistake there would quietly stop a spec running anywhere, or run it twice.
 */
const root = path.join(__dirname, "..");

test("every spec file runs in exactly one part, however many parts there are", () => {
  const specs = allSpecs();
  expect(specs).toContain("static/shards.spec.ts");
  const saved = process.env.E2E_SHARD;
  try {
    for (let total = 1; total <= 6; total++) {
      const runs = new Map<string, number>(specs.map((spec) => [spec, 0]));
      for (let current = 1; current <= total; current++) {
        process.env.E2E_SHARD = `${current}/${total}`;
        const ignored = specsInOtherShards()!;
        for (const spec of specs) if (!ignored.test(path.join(root, spec))) runs.set(spec, runs.get(spec)! + 1);
      }
      const wrong = [...runs].filter(([, count]) => count !== 1);
      expect(wrong, `specs not run exactly once in ${total} parts`).toEqual([]);
    }
  } finally {
    if (saved === undefined) delete process.env.E2E_SHARD;
    else process.env.E2E_SHARD = saved;
  }
});

test("a spec missing from spec-times.json still gets a part", () => {
  const parts = splitSpecs([...allSpecs(), "authenticated/not-timed-yet.spec.ts"], specTimes(), 4);
  expect(parts.flatMap((part) => part.specs)).toContain("authenticated/not-timed-yet.spec.ts");
});

test("without E2E_SHARD nothing is left out", () => {
  const saved = process.env.E2E_SHARD;
  delete process.env.E2E_SHARD;
  try {
    expect(specsInOtherShards()).toBeUndefined();
  } finally {
    if (saved !== undefined) process.env.E2E_SHARD = saved;
  }
});
