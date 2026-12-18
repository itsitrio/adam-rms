import { defineConfig } from "@playwright/test";

/**
 * Merges the blob reports of the CI jobs that each ran part of the suite (see ci/shard.ts) into the same HTML
 * report and results.json a single run makes. Used by .github/workflows/e2e-tests.yml:
 *   npx playwright merge-reports --config merge.config.ts all-blob-reports
 */
export default defineConfig({
  testDir: ".",
  reporter: [
    ["html", { outputFolder: "playwright-report", open: "never" }],
    ["json", { outputFile: "playwright-report/results.json" }],
  ],
});
