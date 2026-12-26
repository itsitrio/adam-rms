/**
 * Environment shared by the PHP server Playwright starts and the DB setup script.
 * Defaults match .devcontainer/docker-compose.yml and the CI MySQL service; override
 * any of them by setting the variable before running the tests.
 */
/** Must match production (PHP 8.3). PHP 8.4 is untested: Twig 3.7 produced invalid PHP on it, before the upgrade to 3.31. */
export const PHP_BINARY = process.env.PHP_BINARY ?? "php";

export const PORT = process.env.E2E_PORT ?? "8080";
export const BASE_URL = `http://127.0.0.1:${PORT}`;

/** A stand-in S3 bucket (e2e/setup/fakeS3.php), for tests of files going through AdamRMS */
export const FAKE_S3_PORT = process.env.E2E_FAKE_S3_PORT ?? "9100";
export const FAKE_S3_URL = `http://127.0.0.1:${FAKE_S3_PORT}`;

/** A stand-in WebDAV server (e2e/setup/fakeWebdav.php) and a stand-in for Azure Blob Storage (e2e/setup/fakeAzure.php), with what each lets in */
export const FAKE_WEBDAV_PORT = process.env.E2E_FAKE_WEBDAV_PORT ?? "9102";
export const FAKE_WEBDAV_URL = `http://127.0.0.1:${FAKE_WEBDAV_PORT}`;
export const FAKE_WEBDAV_ENV = { FAKE_WEBDAV_USER: "e2e dav", FAKE_WEBDAV_PASSWORD: " e2eNeverShown dav+/pässword " };
export const FAKE_AZURE_PORT = process.env.E2E_FAKE_AZURE_PORT ?? "9103";
export const FAKE_AZURE_URL = `http://127.0.0.1:${FAKE_AZURE_PORT}`;
export const FAKE_AZURE_ENV = { FAKE_AZURE_ACCOUNT: "e2eaccount", FAKE_AZURE_KEY: Buffer.from("e2eNeverShown azure key, as long as a real one is: 64 bytes ....").toString("base64") };

/** A stand-in for Google's side of "Login with Google" (e2e/setup/fakeOAuth.php) */
export const FAKE_OAUTH_PORT = process.env.E2E_FAKE_OAUTH_PORT ?? "9101";
export const FAKE_OAUTH_URL = `http://127.0.0.1:${FAKE_OAUTH_PORT}`;

export const APP_ENV: Record<string, string> = {
  DB_HOSTNAME: process.env.DB_HOSTNAME ?? "127.0.0.1",
  DB_DATABASE: process.env.DB_DATABASE ?? "db",
  DB_USERNAME: process.env.DB_USERNAME ?? "user",
  DB_PASSWORD: process.env.DB_PASSWORD ?? "pass",
  DB_PORT: process.env.DB_PORT ?? "3306",
  DEV_MODE: "true",
  CONFIG_ROOTURL: BASE_URL,
  E2E_FAKE_OAUTH_URL: FAKE_OAUTH_URL,
};

/** Seeded by db/seeds/DefaultUserSeeder.php */
export const TEST_USER = { email: "test@example.com", password: "password!" };
