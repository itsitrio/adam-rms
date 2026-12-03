import type { APIRequestContext, PlaywrightWorkerArgs } from "@playwright/test";
import { test, expect, dbQuery, seedTenants, succeeded, Session } from "../tenants";
import { BASE_URL, FAKE_OAUTH_URL } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { totp, wrongCode } from "../mfa";

/**
 * Two-step verification (multi-factor authentication) for password logins: an authenticator app, recovery codes,
 * and the second step of the login (api/login/mfa.php). Uses business A's limited user, whose MFA settings
 * setup/tenants.php clears again after each test.
 */

test.afterEach(() => {
  seedTenants();
});

const contexts: APIRequestContext[] = [];
test.afterEach(async () => {
  for (const context of contexts.splice(0)) await context.dispose();
});
async function context(playwright: PlaywrightWorkerArgs["playwright"]) {
  const created = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(created);
  return created;
}

/** Logs in with a password: the session is only usable once `loggedIn` is true */
async function passwordLogin(playwright: PlaywrightWorkerArgs["playwright"], email: string, password: string) {
  const request = await context(playwright);
  const response = await request.post("/api/login/login.php", { form: { formInput: email, password } });
  const json = await response.json();
  return { session: new Session(request), json };
}

/** Whether the session can open the user's own account page */
async function loggedIn(session: Session) {
  return (await session.page("/user.php")).body.includes('id="passwordsocial"');
}

/** Turns on an authenticator app for the user through the account settings endpoints */
async function enableMfa(playwright: PlaywrightWorkerArgs["playwright"], email: string, password: string) {
  const { session } = await passwordLogin(playwright, email, password);
  const setup = await session.api("/api/account/mfa/totpSetup.php", { password });
  expect(setup.json).toMatchObject({ result: true });
  const secret = setup.json.response.secret as string;
  const confirm = await session.api("/api/account/mfa/totpConfirm.php", { code: totp(secret) });
  expect(confirm.json).toMatchObject({ result: true });
  return { secret, recoveryCodes: confirm.json.response.recoveryCodes as string[], session };
}

/** Lets the next code be accepted again, as if 30 seconds had passed since the last one was used */
function forgetLastCode(userId: number) {
  dbQuery("UPDATE usersMfaTotp SET usersMfaTotp_lastStep = NULL WHERE users_userid = ?", [userId]);
}

test("setting up an authenticator app needs the current password and a code from the app", async ({ playwright, tenants: { a, password } }) => {
  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await session.api("/api/account/mfa/totpSetup.php", { password: "wrong password" })).json).toMatchObject({ result: false, error: { code: "PASSWORD-INCORRECT" } });

  const setup = await session.api("/api/account/mfa/totpSetup.php", { password });
  const uri = new URL(setup.json.response.uri);
  expect(uri.protocol).toBe("otpauth:");
  expect(decodeURIComponent(uri.pathname)).toContain(a.users.limited.email);
  expect(uri.searchParams.get("secret")).toBe(setup.json.response.secret);
  expect(uri.searchParams.get("issuer")).toBeTruthy();
  expect(setup.json.response.qr).toMatch(/^data:image\/svg\+xml;base64,/);
  const secret = setup.json.response.secret;

  // Not turned on until a code from the app is entered, so a half-finished setup doesn't change how they log in
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBeUndefined();
  expect((await session.api("/api/account/mfa/totpConfirm.php", { code: wrongCode(secret) })).json).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });

  const confirm = await session.api("/api/account/mfa/totpConfirm.php", { code: totp(secret) });
  expect(confirm.json.result).toBe(true);
  const codes: string[] = confirm.json.response.recoveryCodes;
  expect(codes).toHaveLength(10);
  expect(new Set(codes).size).toBe(10);
  for (const code of codes) expect(code).toMatch(/^[a-z0-9]{5}-[a-z0-9]{5}$/);
  // Stored hashed
  const stored = dbQuery<{ usersMfaRecoveryCodes_hash: string }>("SELECT usersMfaRecoveryCodes_hash FROM usersMfaRecoveryCodes WHERE users_userid = ? AND usersMfaRecoveryCodes_deleted = 0", [a.users.limited.id]);
  expect(stored).toHaveLength(10);
  for (const { usersMfaRecoveryCodes_hash } of stored) for (const code of codes) expect(usersMfaRecoveryCodes_hash).not.toContain(code.replace("-", ""));

  // A second app can't be added over the first
  expect(succeeded(await session.api("/api/account/mfa/totpSetup.php", { password }))).toBe(false);
});

test("a user without two-step verification logs in with just their password", async ({ playwright, tenants: { a, password } }) => {
  const { session, json } = await passwordLogin(playwright, a.users.limited.email, password);
  expect(json.result).toBe(true);
  expect(json.response.mfaRequired).toBeUndefined();
  expect(await loggedIn(session)).toBe(true);
});

test("with two-step verification, a password login waits for a right code", async ({ playwright, tenants: { a, password } }) => {
  const { secret } = await enableMfa(playwright, a.users.limited.email, password);
  forgetLastCode(a.users.limited.id);

  const { session, json } = await passwordLogin(playwright, a.users.limited.email, password);
  expect(json).toMatchObject({ result: true, response: { mfaRequired: true, redirect: `${BASE_URL}/login/?mfa` } });
  expect(await loggedIn(session)).toBe(false);

  // A wrong code is refused and doesn't log them in
  expect((await session.api("/api/login/mfa.php", { code: wrongCode(secret) })).json).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect((await session.api("/api/login/mfa.php", { code: "" })).json.result).toBe(false);
  expect(await loggedIn(session)).toBe(false);

  const code = totp(secret);
  expect((await session.api("/api/login/mfa.php", { code })).json).toMatchObject({ result: true, response: { redirect: expect.any(String) } });
  expect(await loggedIn(session)).toBe(true);

  // The same code can't be used again, even straight away for another login
  const second = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await second.session.api("/api/login/mfa.php", { code })).json).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect(await loggedIn(second.session)).toBe(false);

  // A wrong password still never reaches the code step
  const wrongPassword = await passwordLogin(playwright, a.users.limited.email, "wrong password");
  expect(wrongPassword.json.result).toBe(false);
  expect((await wrongPassword.session.api("/api/login/mfa.php", { code: totp(secret, 1) })).json).toMatchObject({ result: false, error: { code: "MFA-EXPIRED" } });
});

test("the code step can't be used without the password step, or after it has expired", async ({ playwright, tenants: { a, password } }) => {
  const { secret } = await enableMfa(playwright, a.users.limited.email, password);
  forgetLastCode(a.users.limited.id);
  const request = await context(playwright);
  const fresh = new Session(request);
  expect((await fresh.api("/api/login/mfa.php", { code: totp(secret) })).json).toMatchObject({ result: false, error: { code: "MFA-EXPIRED" } });
  expect(await loggedIn(fresh)).toBe(false);
  // The code page shows the normal login form without a password step waiting
  expect((await fresh.page("/login/?mfa")).body).toContain('id="loginForm"');

  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await session.page("/login/?mfa")).body).toContain('id="mfaForm"');
});

test("a recovery code logs in once, and new codes replace the old ones", async ({ playwright, tenants: { a, password } }) => {
  const { recoveryCodes, session: settings } = await enableMfa(playwright, a.users.limited.email, password);

  const first = await passwordLogin(playwright, a.users.limited.email, password);
  // Typed in capitals, without the dash
  expect((await first.session.api("/api/login/mfa.php", { code: recoveryCodes[0].replace("-", "").toUpperCase() })).json.result).toBe(true);
  expect(await loggedIn(first.session)).toBe(true);

  const again = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await again.session.api("/api/login/mfa.php", { code: recoveryCodes[0] })).json).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect(await loggedIn(again.session)).toBe(false);
  expect(dbQuery("SELECT COUNT(*) n FROM usersMfaRecoveryCodes WHERE users_userid = ? AND usersMfaRecoveryCodes_deleted = 0 AND usersMfaRecoveryCodes_used IS NULL", [a.users.limited.id])[0]).toEqual({ n: 9 });

  expect(succeeded(await settings.api("/api/account/mfa/recoveryCodes.php", { password: "wrong password" }))).toBe(false);
  const regenerated = await settings.api("/api/account/mfa/recoveryCodes.php", { password });
  expect(regenerated.json.response.recoveryCodes).toHaveLength(10);

  const old = await passwordLogin(playwright, a.users.limited.email, password);
  expect(succeeded(await old.session.api("/api/login/mfa.php", { code: recoveryCodes[1] }))).toBe(false);
  expect(succeeded(await old.session.api("/api/login/mfa.php", { code: regenerated.json.response.recoveryCodes[0] }))).toBe(true);
});

test("wrong codes count towards the login lockout", async ({ playwright, tenants: { a, password } }) => {
  const { secret } = await enableMfa(playwright, a.users.limited.email, password);
  forgetLastCode(a.users.limited.id);
  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  for (let i = 0; i < 7; i++) expect((await session.api("/api/login/mfa.php", { code: wrongCode(secret) })).json.error.code).toBe("MFA-WRONG");
  // Locked: even the right code is refused, and the half-finished login is thrown away
  expect((await session.api("/api/login/mfa.php", { code: totp(secret) })).json).toMatchObject({ result: false, error: { code: "MFA-LOCKED" } });
  expect(await loggedIn(session)).toBe(false);
  // The password step is locked too
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.result).toBe(false);
});

test("turning two-step verification off needs the password, and logins go back to just the password", async ({ playwright, tenants: { a, password } }) => {
  const { session } = await enableMfa(playwright, a.users.limited.email, password);
  expect(succeeded(await session.api("/api/account/mfa/disable.php", { password: "wrong password" }))).toBe(false);
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBe(true);

  expect(succeeded(await session.api("/api/account/mfa/disable.php", { password }))).toBe(true);
  const after = await passwordLogin(playwright, a.users.limited.email, password);
  expect(after.json.response.mfaRequired).toBeUndefined();
  expect(await loggedIn(after.session)).toBe(true);
});

test("the settings endpoints only change the caller's own two-step verification", async ({ playwright, asA, tenants: { a, b, password } }) => {
  await enableMfa(playwright, b.users.limited.email, password);
  // users_userid is ignored: these only ever act on the logged-in user
  expect(succeeded(await asA.api("/api/account/mfa/disable.php", { password, users_userid: b.users.limited.id }))).toBe(true);
  expect((await passwordLogin(playwright, b.users.limited.email, password)).json.response.mfaRequired).toBe(true);
});

test("only a server administrator can reset another user's two-step verification", async ({ playwright, asA, tenants: { a, password } }) => {
  await enableMfa(playwright, a.users.limited.email, password);
  // Business A's full user can manage A's users, but this is a server permission (USERS:EDIT)
  expect((await asA.api("/api/account/mfa/adminReset.php", { users_userid: a.users.limited.id })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBe(true);

  const admin = await passwordLogin(playwright, "test@example.com", "password!");
  expect(succeeded(await admin.session.api("/api/account/mfa/adminReset.php", { users_userid: a.users.limited.id }))).toBe(true);
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBeUndefined();
});

test("a password reset link still asks for a code before logging in", async ({ playwright, tenants: { a, password } }) => {
  const { secret } = await enableMfa(playwright, a.users.limited.email, password);
  forgetLastCode(a.users.limited.id);
  const code = `e2e-reset-${Date.now()}`;
  dbQuery("INSERT INTO passwordResetCodes (passwordResetCodes_code, passwordResetCodes_used, passwordResetCodes_timestamp, passwordResetCodes_valid, users_userid) VALUES (?, 0, NOW(), 1, ?)", [code, a.users.limited.id]);

  const request = await context(playwright);
  const session = new Session(request);
  const reset = await request.post("/api/account/passwordReset.php", { form: { code }, maxRedirects: 0 });
  expect(reset.headers()["location"]).toBe(`${BASE_URL}/login/?mfa`);
  expect(await loggedIn(session)).toBe(false);

  expect(succeeded(await session.api("/api/login/mfa.php", { code: totp(secret) }))).toBe(true);
  // Then they choose a new password, as after any reset
  expect((await session.page("/user.php")).body).toContain("Change Password");
  expect(dbQuery("SELECT users_changepass c FROM users WHERE users_userid = ?", [a.users.limited.id])[0]).toEqual({ c: 1 });
});

// The mobile app's login (login/?app-oauth) gives the app a token straight from the password, as before
test("the mobile app's login isn't affected", async ({ playwright, tenants: { a, password } }) => {
  await enableMfa(playwright, a.users.limited.email, password);
  const request = await context(playwright);
  await request.get("/login/?app-oauth");
  const response = await request.post("/api/login/login.php", { form: { formInput: a.users.limited.email, password } });
  expect((await response.json()).response.redirect).toMatch(/^com\.bstudios\.adamrms:\/\/oauth_callback\?token=/);
});

test.describe("Login with Google", () => {
  test.afterEach(() => {
    dbQuery("DELETE FROM config WHERE config_key IN ('AUTH_PROVIDERS_GOOGLE_KEYS_ID', 'AUTH_PROVIDERS_GOOGLE_KEYS_SECRET')");
  });

  test("doesn't ask for a code", async ({ playwright, page, tenants: { a, password } }) => {
    await enableMfa(playwright, a.users.limited.email, password);
    dbQuery("DELETE FROM config WHERE config_key IN ('AUTH_PROVIDERS_GOOGLE_KEYS_ID', 'AUTH_PROVIDERS_GOOGLE_KEYS_SECRET')");
    dbQuery("INSERT INTO config (config_key, config_value) VALUES ('AUTH_PROVIDERS_GOOGLE_KEYS_ID', 'e2e-client'), ('AUTH_PROVIDERS_GOOGLE_KEYS_SECRET', 'e2e-secret')");
    dbQuery("UPDATE users SET users_oauth_googleid = 'e2e-google-user' WHERE users_userid = ?", [a.users.limited.id]);
    const profile = { sub: "e2e-google-user", email: a.users.limited.email, email_verified: true, given_name: "E2E", family_name: "Google" };
    const setProfile = await playwright.request.newContext();
    await setProfile.post(`${FAKE_OAUTH_URL}/_profile`, { data: profile });
    await setProfile.dispose();

    await cacheCdn(page.context());
    await page.goto("/login/oauth/google.php");
    await page.waitForURL((url) => !url.pathname.startsWith("/login"));
    expect(page.url()).not.toContain("mfa");
    expect(await loggedIn(new Session(page.request))).toBe(true);
  });
});

test("setting up an authenticator app and logging in with it in the browser", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.limited.email, password);
  await page.goto(`/user.php`);
  await page.getByRole("link", { name: "Password & Sign-in" }).click();
  await page.getByRole("button", { name: "Set up an authenticator app" }).click();
  await page.locator(".bootbox-input-password").fill(password);
  await page.getByRole("button", { name: "OK" }).click();
  await expect(page.locator("#mfaQr")).toHaveAttribute("src", /^data:image\/svg\+xml/);
  const secret = (await page.locator("#mfaSecret").textContent())!;
  expect(secret).toMatch(/^[A-Z2-7]{32}$/);
  await page.getByLabel("Code from your app").fill(totp(secret));
  await page.getByRole("button", { name: "Turn on" }).click();
  await expect(page.locator("#mfaRecoveryCodes")).toContainText(/^[a-z0-9]{5}-[a-z0-9]{5}/);
  await page.getByRole("button", { name: "I've saved them" }).click();
  await page.getByRole("link", { name: "Password & Sign-in" }).click();
  await expect(page.getByText("Your account is protected by an authenticator app")).toBeVisible();

  forgetLastCode(a.users.limited.id);
  await page.goto("/login/?logout");
  await page.goto("/login/");
  await page.locator("#emailInput").fill(a.users.limited.email);
  await page.locator("#passwordInput").fill(password);
  await page.getByRole("button", { name: "Login" }).click();
  await page.waitForURL(/\/login\/\?mfa/);

  await page.getByLabel("Verification code").fill(wrongCode(secret));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page.locator("#errorMessageBox")).toContainText("That code isn't right");

  await page.getByLabel("Verification code").fill(totp(secret));
  await page.getByRole("button", { name: "Verify" }).click();
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
  expect(await loggedIn(new Session(page.request))).toBe(true);
});
