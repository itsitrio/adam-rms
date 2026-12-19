import { defineConfig, devices } from "@playwright/test";
import baseConfig from "../playwright.config";
import { BASE_URL, PHP_BINARY, PORT } from "../env";
import { SCREENSHOTS_ENV } from "./env";

/**
 * Screenshots for the docs (see README.md). Not part of the e2e suite or CI: run it with `npm run screenshots`.
 * It starts its own PHP server on the e2e port, against its own database, so stop any e2e server first.
 */
const browser = baseConfig.projects?.find((project) => project.name === "authenticated")?.use?.launchOptions;
const httpsProxy = process.env.HTTPS_PROXY ?? process.env.https_proxy;

export default defineConfig({
  testDir: ".",
  testMatch: /\.shots\.ts$/,
  globalSetup: "./globalSetup.ts",
  workers: 1,
  timeout: httpsProxy ? 120_000 : 60_000,
  expect: { timeout: httpsProxy ? 30_000 : 10_000 },
  reporter: [["list"]],
  outputDir: "./.output/test-results",
  use: {
    ...devices["Desktop Chrome"],
    baseURL: BASE_URL,
    ignoreHTTPSErrors: !!httpsProxy,
    // Chrome draws date fields and the like in its own language, not the page's: US English, to match the demo
    // business in Chicago. Headless Chrome takes that from the environment's LANG, not --lang, so set both
    launchOptions: {
      ...browser,
      args: [...(browser?.args ?? []), "--lang=en-US"],
      env: { ...process.env, LANG: "en_US.UTF-8", LANGUAGE: "en_US" },
    },
    viewport: { width: 1440, height: 900 },
    deviceScaleFactor: 2,
    colorScheme: "light",
    locale: "en-US",
    // The business's time zone (the TIMEZONE seed.php sets)
    timezoneId: "America/Chicago",
    trace: "retain-on-failure",
  },
  webServer: {
    command: `${PHP_BINARY} -d upload_max_filesize=64M -d post_max_size=64M -S 127.0.0.1:${PORT} -t ../../src`,
    url: `${BASE_URL}/login/`,
    env: SCREENSHOTS_ENV,
    // Never reuse a server already on the port: it would be the e2e suite's, on the e2e database
    reuseExistingServer: false,
    // It logs every request; a page with a PHP error fails its shot (capture.shots.ts) instead
    stdout: "ignore",
    stderr: "ignore",
  },
});
