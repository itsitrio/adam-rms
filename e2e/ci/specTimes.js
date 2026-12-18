// Prints how many seconds each spec file took, from Playwright's JSON reporter output, for ci/spec-times.json
// (see ci/shard.ts). Usage, from e2e/: node ci/specTimes.js playwright-report/results.json > ci/spec-times.json
const fs = require("fs");

const results = JSON.parse(fs.readFileSync(process.argv[2], "utf8"));
const seconds = {};
function add(suite) {
  for (const spec of suite.specs ?? []) {
    for (const test of spec.tests) {
      // The first attempt only, so a retried failure doesn't count twice
      seconds[spec.file] = (seconds[spec.file] ?? 0) + (test.results[0]?.duration ?? 0) / 1000;
    }
  }
  for (const child of suite.suites ?? []) add(child);
}
results.suites.forEach(add);
const sorted = Object.fromEntries(Object.keys(seconds).sort().map((file) => [file, Math.max(1, Math.round(seconds[file]))]));
console.log(JSON.stringify(sorted, null, 2));
