import { test, expect, dbQuery, newSession, type Result, type Session } from "../tenants";
import { BASE_URL, TEST_USER } from "../env";

/**
 * Secrets on the server configuration page (API keys, client secrets, private keys) are write-only: once saved, the
 * page never sends one back to the browser. Its box is empty, says a value is saved, and an empty box keeps it; a
 * new value replaces it, and "remove it" deletes it.
 */
const SECRETS: Record<string, string> = {
  EMAILS_PROVIDERS_APIKEY: "e2e-email-provider-api-key",
  EMAILS_SMTP_PASSWORD: "e2e-smtp-password",
  AUTH_PROVIDERS_GOOGLE_KEYS_SECRET: "e2e-google-client-secret",
  AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET: "e2e-microsoft-client-secret",
  AWS_S3_SECRET: "e2eS3SecretAccessKey",
  AWS_CLOUDFRONT_PRIVATEKEY: "e2e-cloudfront-private-key",
};
const keys = Object.keys(SECRETS);
const stored = () => Object.fromEntries(
  dbQuery<{ config_key: string; config_value: string }>(`SELECT config_key, config_value FROM config WHERE config_key IN (${keys.map(() => "?").join(",")})`, keys)
    .map((row) => [row.config_key, row.config_value]),
);

let admin: Session;
let before: Record<string, string>;
test.beforeAll(async ({ playwright }) => {
  admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  // The first page after logging in may pick a business for the super admin and send them elsewhere
  await admin.page("/");
  before = stored();
});
test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${keys.map(() => "?").join(",")})`, keys);
  for (const [key, value] of Object.entries(before)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
});

const decode = (value: string) => value
  .replace(/&#x([0-9A-Fa-f]+);/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)))
  .replace(/&quot;/g, '"').replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&amp;/g, "&");
/** Every field the configuration form would send, as the page filled them in */
function formFields(page: Result) {
  const fields: Record<string, string> = {};
  for (const input of page.body.matchAll(/<input type="(?!checkbox)[^>]*name="([^"]+)" value="([^"]*)"/g)) fields[decode(input[1])] = decode(input[2]);
  for (const select of page.body.matchAll(/<select name="([^"]+)"[^>]*>([\s\S]*?)<\/select>/g)) {
    const chosen = select[2].match(/<option value="([^"]*)"\s*selected/);
    if (chosen) fields[select[1]] = decode(chosen[1]);
  }
  return fields;
}
async function save(changes: Record<string, string | string[]>) {
  const fields = { ...formFields(await admin.page("/server/config.php")), ...changes } as Record<string, any>;
  const form: Record<string, string> = {};
  for (const [name, value] of Object.entries(fields)) {
    if (Array.isArray(value)) value.forEach((item, index) => { form[`${name}[${index}]`] = item; });
    else form[name] = value;
  }
  const response = await admin.request.post("/server/config.php", { form, maxRedirects: 0 });
  expect(response.status(), "the page redirects after a save that worked").toBe(302);
}

test("saved secrets are never sent back to the browser, and can be kept, replaced or removed", async () => {
  for (const [key, value] of Object.entries(SECRETS)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);

  const page = await admin.page("/server/config.php");
  expect(page.status).toBe(200);
  for (const [key, value] of Object.entries(SECRETS)) {
    expect(page.body, `${key}'s value is not on the page`).not.toContain(value);
    expect(page.body, `${key} is a password box`).toMatch(new RegExp(`<input type="password" autocomplete="new-password"[^>]*name="${key}" value=""`));
    expect(page.body, `${key} offers to remove it`).toContain(`name="clearSecrets[]" value="${key}"`);
  }
  expect(page.body.match(/configSecretSaved/g)?.length, "each saved secret says it is saved").toBeGreaterThanOrEqual(keys.length);

  // Saving the form as the page filled it in (every secret's box empty) keeps every secret
  await save({});
  expect(stored()).toEqual(SECRETS);

  // A new value replaces one, and "remove it" deletes another, leaving the rest
  await save({ EMAILS_PROVIDERS_APIKEY: "e2e-replaced", clearSecrets: ["EMAILS_SMTP_PASSWORD"] });
  expect(stored()).toEqual({ ...SECRETS, EMAILS_PROVIDERS_APIKEY: "e2e-replaced", EMAILS_SMTP_PASSWORD: undefined });
  const after = await admin.page("/server/config.php");
  expect(after.body).not.toContain("sk_test_e2eReplaced");
  expect(after.body, "a removed secret's box is empty and offers nothing to remove").not.toContain(`name="clearSecrets[]" value="EMAILS_SMTP_PASSWORD"`);

  // A required secret can be replaced but not removed
  expect(after.body).not.toContain(`name="clearSecrets[]" value="AUTH_JWTKey"`);
  const jwt = dbQuery<{ config_value: string }>("SELECT config_value FROM config WHERE config_key = 'AUTH_JWTKey'")[0]?.config_value;
  await save({ clearSecrets: ["AUTH_JWTKey"] });
  expect(dbQuery<{ config_value: string }>("SELECT config_value FROM config WHERE config_key = 'AUTH_JWTKey'")[0]?.config_value).toBe(jwt);
});
