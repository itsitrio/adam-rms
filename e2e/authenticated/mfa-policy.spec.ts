import type { APIRequestContext, PlaywrightWorkerArgs } from "@playwright/test";
import { test, expect, dbQuery, seedTenants, succeeded, Session } from "../tenants";
import { BASE_URL, FAKE_OAUTH_URL } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { totp } from "../mfa";

/**
 * A business requiring two-step verification (instances_mfaRequired): its users who log in with a password and
 * haven't set it up are sent to set it up (common/headSecure.php). setup/tenants.php turns the policy off again.
 * Permission and tenant isolation cases for api/instances/editInstanceMfaPolicy.php are in permissions.spec.ts
 * and tenant-isolation.spec.ts.
 */

test.afterEach(() => {
  seedTenants();
  dbQuery("DELETE FROM config WHERE config_key IN ('AUTH_PROVIDERS_GOOGLE_KEYS_ID', 'AUTH_PROVIDERS_GOOGLE_KEYS_SECRET')");
});

const contexts: APIRequestContext[] = [];
test.afterEach(async () => {
  for (const context of contexts.splice(0)) await context.dispose();
});

async function passwordLogin(playwright: PlaywrightWorkerArgs["playwright"], email: string, password: string) {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(request);
  const response = await request.post("/api/login/login.php", { form: { formInput: email, password } });
  expect(await response.json()).toMatchObject({ result: true });
  return new Session(request);
}

const SETUP_PAGE = "Set up two-step verification";
const required = (instanceId: number) => dbQuery<{ r: number }>("SELECT instances_mfaRequired r FROM instances WHERE instances_id = ?", [instanceId])[0].r;

test("a business admin turns the requirement on and off for their own business", async ({ asA, tenants: { a, b, password } }) => {
  expect(required(a.instanceId)).toBe(0);
  expect(succeeded(await asA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRequired: "yes" }))).toBe(false);
  expect(succeeded(await asA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRequired: 1 }))).toBe(true);
  expect(required(a.instanceId)).toBe(1);
  expect(required(b.instanceId)).toBe(0);

  // It applies to the admin too, until they set it up
  expect((await asA.page("/instances/settings.php")).body).toContain(SETUP_PAGE);
  const setup = await asA.api("/api/account/mfa/totpSetup.php", { password });
  expect(succeeded(await asA.api("/api/account/mfa/totpConfirm.php", { code: totp(setup.json.response.secret) }))).toBe(true);

  // The Security settings page shows it, with how many users still need to set it up
  const settings = await asA.page("/instances/security.php");
  expect(settings.body).toMatch(/id="instances_mfaRequired"\s+checked/);
  expect(settings.body).toMatch(/\d+ users haven't set it up yet/);

  expect(succeeded(await asA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRequired: 0 }))).toBe(true);
  expect(required(a.instanceId)).toBe(0);
});

test("a user without the permission can see the setting but not change it", async ({ asLimitedA, tenants: { a } }) => {
  dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',BUSINESS:BUSINESS_SETTINGS:VIEW') WHERE instancePositions_id = ?", [a.positions.limited]);
  const settings = await asLimitedA.page("/instances/security.php");
  expect(settings.body).toMatch(/id="instances_mfaRequired"\s+disabled/);
  expect(settings.body).not.toContain("editInstanceMfaPolicy.php");
  expect((await asLimitedA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRequired: 1 })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect(required(a.instanceId)).toBe(0);
});

test("a user who logs in with a password is sent to set it up, and carries on once they have", async ({ playwright, tenants: { a, b, password } }) => {
  dbQuery("UPDATE instances SET instances_mfaRequired = 1 WHERE instances_id = ?", [a.instanceId]);
  const session = await passwordLogin(playwright, a.users.limited.email, password);
  for (const url of ["/", "/projects/", `/project/?id=${a.projectId}`]) {
    const page = await session.page(url);
    expect(page.body, url).toContain(SETUP_PAGE);
    expect(page.body, url).toContain(`${a.marker} Ltd require`);
    expect(page.body, url).not.toContain(`${a.marker} project`);
  }

  // Set up through the endpoints the page uses
  const setup = await session.api("/api/account/mfa/totpSetup.php", { password });
  expect(succeeded(await session.api("/api/account/mfa/totpConfirm.php", { code: totp(setup.json.response.secret) }))).toBe(true);
  expect((await session.page("/")).body).not.toContain(SETUP_PAGE);

  // A business that doesn't require it doesn't affect its users
  const other = await passwordLogin(playwright, b.users.limited.email, password);
  expect((await other.page("/")).body).not.toContain(SETUP_PAGE);
});

test("a user in two businesses is sent to set it up if either requires it", async ({ playwright, tenants: { b, sharedUser, password } }) => {
  dbQuery("UPDATE instances SET instances_mfaRequired = 1 WHERE instances_id = ?", [b.instanceId]);
  const session = await passwordLogin(playwright, sharedUser.email, password);
  expect((await session.page("/")).body).toContain(SETUP_PAGE);
});

test("a user who logs in with Google isn't sent to set it up", async ({ playwright, page, tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_mfaRequired = 1 WHERE instances_id = ?", [a.instanceId]);
  dbQuery("INSERT INTO config (config_key, config_value) VALUES ('AUTH_PROVIDERS_GOOGLE_KEYS_ID', 'e2e-client'), ('AUTH_PROVIDERS_GOOGLE_KEYS_SECRET', 'e2e-secret')");
  dbQuery("UPDATE users SET users_oauth_googleid = 'e2e-google-user' WHERE users_userid = ?", [a.users.limited.id]);
  const fake = await playwright.request.newContext();
  await fake.post(`${FAKE_OAUTH_URL}/_profile`, { data: { sub: "e2e-google-user", email: a.users.limited.email, email_verified: true, given_name: "E2E", family_name: "Google" } });
  await fake.dispose();

  await cacheCdn(page.context());
  await page.goto("/login/oauth/google.php");
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
  const home = await new Session(page.request).page("/");
  expect(home.body).not.toContain(SETUP_PAGE);
  expect(home.body).toContain(`${a.marker} project`);
});

test("an administrator viewing the site as the user isn't sent to set it up", async ({ playwright, tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_mfaRequired = 1 WHERE instances_id = ?", [a.instanceId]);
  const admin = await passwordLogin(playwright, "test@example.com", "password!");
  await admin.api("/api/account/viewSiteAs.php", { userid: a.users.limited.id });
  const home = await admin.page("/");
  expect(home.body).toContain(`${a.marker} project`);
  expect(home.body).not.toContain(SETUP_PAGE);
});

test("setting it up from the page in the browser", async ({ page, tenants: { a, password } }) => {
  dbQuery("UPDATE instances SET instances_mfaRequired = 1 WHERE instances_id = ?", [a.instanceId]);
  await cacheCdn(page.context());
  await login(page, a.users.limited.email, password);
  await expect(page.getByRole("heading", { name: SETUP_PAGE })).toBeVisible();
  await page.getByRole("button", { name: "Set up an authenticator app" }).click();
  await page.locator(".bootbox-input-password").fill(password);
  await page.getByRole("button", { name: "OK" }).click();
  await expect(page.locator("#mfaQr")).toHaveAttribute("src", /^data:image\/svg\+xml/);
  const secret = (await page.locator("#mfaSecret").textContent())!;
  await page.getByLabel("Code from your app").fill(totp(secret));
  await page.getByRole("button", { name: "Turn on" }).click();
  await expect(page.locator("#mfaRecoveryCodes")).toContainText(/^[a-z0-9]{5}-[a-z0-9]{5}/);
  await page.getByRole("button", { name: "I've saved them" }).click();
  await expect(page.getByRole("heading", { name: SETUP_PAGE })).toHaveCount(0);
  await expect(page.getByRole("link", { name: "Dashboard" })).toBeVisible();
});
