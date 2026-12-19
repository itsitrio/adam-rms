import path from "path";
import { APP_ENV, BASE_URL } from "../env";

/**
 * The screenshots' server and database: the e2e suite's settings (../env.ts), but with their own database, which
 * globalSetup.ts drops and fills with the demo business each run, and not in development mode, so the pages look
 * as they do on a real installation (no "development mode" banner).
 */
export const DATABASE = process.env.SCREENSHOTS_DB_DATABASE ?? "adamrms_screenshots";

const { DEV_MODE: _devMode, E2E_FAKE_OAUTH_URL: _fakeOAuth, ...shared } = APP_ENV;
export const SCREENSHOTS_ENV: Record<string, string> = {
  ...shared,
  DB_DATABASE: DATABASE,
  CONFIG_ROOTURL: BASE_URL,
  // Where the Local file storage driver keeps uploads for this database
  SCREENSHOTS_FILES_PATH: path.join(__dirname, ".output", "files"),
};

/** Where the PNGs go: the website's static images, which the docs (on the website and in the app) use */
export const OUTPUT_DIR = path.resolve(__dirname, "..", "..", "website", "static", "img", "screenshots");
/** What seed.php printed: the IDs of the demo records, for the shots' URLs */
export const SEED_FILE = path.join(__dirname, ".output", "seed.json");
