import type { APIRequestContext, PlaywrightWorkerArgs } from "@playwright/test";
import { test, expect, dbQuery, seedTenants, succeeded, Session } from "../tenants";
import { BASE_URL } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { totp } from "../mfa";
import { SoftwarePasskey, usePasskeyInBrowser } from "../passkeys";

/**
 * Passkeys as the second step of a password login (alongside authenticator apps - see mfa.spec.ts), using a
 * software passkey (e2e/passkeys.ts). Uses business A's and B's limited users, reset by setup/tenants.php.
 */

test.afterEach(() => {
  seedTenants();
});

const contexts: APIRequestContext[] = [];
test.afterEach(async () => {
  for (const context of contexts.splice(0)) await context.dispose();
});

async function passwordLogin(playwright: PlaywrightWorkerArgs["playwright"], email: string, password: string) {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(request);
  const response = await request.post("/api/login/login.php", { form: { formInput: email, password } });
  return { session: new Session(request), json: await response.json() };
}

async function loggedIn(session: Session) {
  return (await session.page("/user.php")).body.includes('id="passwordsocial"');
}

async function addPasskey(session: Session, password: string, passkey: SoftwarePasskey, name = "E2E passkey") {
  const options = await session.api("/api/account/mfa/passkeyOptions.php", { password });
  expect(options.json).toMatchObject({ result: true });
  const added = await session.api("/api/account/mfa/passkeyAdd.php", { name, ...passkey.create(options.json.response.publicKey) });
  expect(added.json).toMatchObject({ result: true });
  return added.json.response as { usersPasskeys_id: number; recoveryCodes: string[] };
}

/** Logs in with the password, then answers the passkey challenge with `answer` */
async function passkeyLogin(playwright: PlaywrightWorkerArgs["playwright"], email: string, password: string, answer: (options: any) => Record<string, string>) {
  const { session, json } = await passwordLogin(playwright, email, password);
  expect(json.response.mfaRequired).toBe(true);
  const options = await session.api("/api/login/passkeyOptions.php");
  expect(options.json).toMatchObject({ result: true });
  const result = await session.api("/api/login/passkey.php", answer(options.json.response.publicKey));
  return { session, options: options.json.response.publicKey, result: result.json };
}

test("adding a passkey needs the password and a response for this site and challenge", async ({ playwright, tenants: { a, password } }) => {
  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await session.api("/api/account/mfa/passkeyOptions.php", { password: "wrong password" })).json).toMatchObject({ result: false, error: { code: "PASSWORD-INCORRECT" } });
  // Without a challenge from passkeyOptions.php
  expect(succeeded(await session.api("/api/account/mfa/passkeyAdd.php", new SoftwarePasskey().create({ challenge: "AAAA" })))).toBe(false);

  const options = (await session.api("/api/account/mfa/passkeyOptions.php", { password })).json.response.publicKey;
  expect(options).toMatchObject({ rp: { id: "127.0.0.1" }, user: { id: Buffer.from(String(a.users.limited.id)).toString("base64url") }, attestation: "none" });
  expect(options.excludeCredentials ?? []).toEqual([]);
  expect(options.pubKeyCredParams.map((p: any) => p.alg)).toEqual([-7, -257]);

  for (const tamper of [{ origin: "https://attacker.example" }, { rpId: "attacker.example" }, { challenge: "AAAA" }]) {
    const fresh = (await session.api("/api/account/mfa/passkeyOptions.php", { password })).json.response.publicKey;
    expect((await session.api("/api/account/mfa/passkeyAdd.php", new SoftwarePasskey().create(fresh, tamper))).json, JSON.stringify(tamper)).toMatchObject({ result: false, error: { code: "PASSKEY-INVALID" } });
  }
  // Each challenge is answered once (the refused attempts above used theirs), so an old one is refused
  const passkey = new SoftwarePasskey();
  const response = passkey.create(options);
  expect(succeeded(await session.api("/api/account/mfa/passkeyAdd.php", response))).toBe(false);
  expect(dbQuery("SELECT COUNT(*) n FROM usersPasskeys WHERE users_userid = ? AND usersPasskeys_deleted = 0", [a.users.limited.id])[0]).toEqual({ n: 0 });

  // The first passkey comes with recovery codes; the second doesn't replace them
  const first = await addPasskey(session, password, passkey, "Phone");
  expect(first.recoveryCodes).toHaveLength(10);
  const second = await addPasskey(session, password, new SoftwarePasskey("RS256"), "Security key");
  expect(second.recoveryCodes).toEqual([]);
  // Only the public key is kept, in the library's credential record
  const stored = dbQuery<Record<string, any>>("SELECT * FROM usersPasskeys WHERE users_userid = ? AND usersPasskeys_deleted = 0 ORDER BY usersPasskeys_id", [a.users.limited.id]);
  expect(stored.map((row) => row.usersPasskeys_name)).toEqual(["Phone", "Security key"]);
  expect(JSON.parse(stored[0].usersPasskeys_record)).toMatchObject({ credentialPublicKey: expect.any(String), counter: 0 });
  expect(stored[0].usersPasskeys_record).not.toMatch(/private/i);

  // The same passkey can't be added twice
  const again = (await session.api("/api/account/mfa/passkeyOptions.php", { password })).json.response.publicKey;
  expect(again.excludeCredentials.map((c: any) => c.id)).toHaveLength(2);
  expect(again.excludeCredentials.map((c: any) => c.id)).toContain(passkey.id);
  expect((await session.api("/api/account/mfa/passkeyAdd.php", passkey.create(again))).json).toMatchObject({ result: false, error: { code: "PASSKEY-EXISTS" } });
});

test("with a passkey, a password login waits for it", async ({ playwright, tenants: { a, password } }) => {
  const { session: settings } = await passwordLogin(playwright, a.users.limited.email, password);
  const passkey = new SoftwarePasskey();
  await addPasskey(settings, password, passkey);
  const rsa = new SoftwarePasskey("RS256");
  await addPasskey(settings, password, rsa);

  // Signed with a key that isn't the passkey's
  const forged = await passkeyLogin(playwright, a.users.limited.email, password, (options) => passkey.get(options, { signWith: new SoftwarePasskey() }));
  expect(forged.options.allowCredentials.map((c: any) => c.id).sort()).toEqual([passkey.id, rsa.id].sort());
  expect(forged.result).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect(await loggedIn(forged.session)).toBe(false);

  const ok = await passkeyLogin(playwright, a.users.limited.email, password, (options) => passkey.get(options));
  expect(ok.result).toMatchObject({ result: true });
  expect(await loggedIn(ok.session)).toBe(true);
  expect(dbQuery<{ lastUsed: string }>("SELECT usersPasskeys_lastUsed lastUsed FROM usersPasskeys WHERE usersPasskeys_credentialId = ?", [passkey.id])[0].lastUsed).not.toBeNull();

  // An answer can't be replayed: its challenge was used up
  const { session, json } = await passwordLogin(playwright, a.users.limited.email, password);
  expect(json.response.mfaRequired).toBe(true);
  const options = (await session.api("/api/login/passkeyOptions.php")).json.response.publicKey;
  const answer = passkey.get(options);
  expect(succeeded(await session.api("/api/login/passkey.php", answer))).toBe(true);
  const replay = await passwordLogin(playwright, a.users.limited.email, password);
  expect((await replay.session.api("/api/login/passkey.php", answer)).json).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect(await loggedIn(replay.session)).toBe(false);

  const rsaLogin = await passkeyLogin(playwright, a.users.limited.email, password, (o) => rsa.get(o));
  expect(rsaLogin.result).toMatchObject({ result: true });
});

test("a passkey whose counter goes backwards is refused", async ({ playwright, tenants: { a, password } }) => {
  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  const passkey = new SoftwarePasskey("ES256", undefined, undefined, 5);
  await addPasskey(session, password, passkey);
  expect((await passkeyLogin(playwright, a.users.limited.email, password, (o) => passkey.get(o))).result.result).toBe(true);
  // A copy of the passkey still on the old count
  expect((await passkeyLogin(playwright, a.users.limited.email, password, (o) => passkey.get(o, { bumpCounter: false }))).result).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
});

test("another user's passkey can't finish a login, or be removed", async ({ playwright, tenants: { a, b, password } }) => {
  const asB = (await passwordLogin(playwright, b.users.limited.email, password)).session;
  const bPasskey = new SoftwarePasskey();
  const { usersPasskeys_id: bPasskeyId } = await addPasskey(asB, password, bPasskey);
  const asA = (await passwordLogin(playwright, a.users.limited.email, password)).session;
  await addPasskey(asA, password, new SoftwarePasskey());

  const stolen = await passkeyLogin(playwright, a.users.limited.email, password, (options) => bPasskey.get(options));
  expect(stolen.result).toMatchObject({ result: false, error: { code: "MFA-WRONG" } });
  expect(await loggedIn(stolen.session)).toBe(false);

  expect(succeeded(await asA.api("/api/account/mfa/passkeyDelete.php", { password, usersPasskeys_id: bPasskeyId }))).toBe(false);
  expect(dbQuery("SELECT usersPasskeys_deleted d FROM usersPasskeys WHERE usersPasskeys_id = ?", [bPasskeyId])[0]).toEqual({ d: 0 });
});

test("removing the last passkey turns two-step verification off; an authenticator app keeps it on", async ({ playwright, tenants: { a, password } }) => {
  const { session } = await passwordLogin(playwright, a.users.limited.email, password);
  const { usersPasskeys_id } = await addPasskey(session, password, new SoftwarePasskey());
  expect(succeeded(await session.api("/api/account/mfa/passkeyDelete.php", { password: "wrong password", usersPasskeys_id }))).toBe(false);
  expect(succeeded(await session.api("/api/account/mfa/passkeyDelete.php", { password, usersPasskeys_id }))).toBe(true);
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBeUndefined();
  expect(dbQuery("SELECT COUNT(*) n FROM usersMfaRecoveryCodes WHERE users_userid = ? AND usersMfaRecoveryCodes_deleted = 0", [a.users.limited.id])[0]).toEqual({ n: 0 });

  // With both, removing the app leaves the passkey and the recovery codes
  const passkey = new SoftwarePasskey();
  const { recoveryCodes } = await addPasskey(session, password, passkey);
  const secret = (await session.api("/api/account/mfa/totpSetup.php", { password })).json.response.secret;
  expect((await session.api("/api/account/mfa/totpConfirm.php", { code: totp(secret) })).json).toMatchObject({ result: true, response: { recoveryCodes: [] } });
  expect(succeeded(await session.api("/api/account/mfa/disable.php", { password, method: "totp" }))).toBe(true);
  const login = await passwordLogin(playwright, a.users.limited.email, password);
  expect(login.json.response.mfaRequired).toBe(true);
  expect(succeeded(await login.session.api("/api/login/mfa.php", { code: recoveryCodes[0] }))).toBe(true);

  // Turning it all off removes the passkey too
  expect(succeeded(await session.api("/api/account/mfa/disable.php", { password }))).toBe(true);
  expect((await passwordLogin(playwright, a.users.limited.email, password)).json.response.mfaRequired).toBeUndefined();
});

test("the passkey challenge needs the password step first", async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(request);
  const session = new Session(request);
  expect((await session.api("/api/login/passkeyOptions.php")).json).toMatchObject({ result: false, error: { code: "MFA-EXPIRED" } });
  expect((await session.api("/api/login/passkey.php", { credential: "{}" })).json).toMatchObject({ result: false, error: { code: "MFA-EXPIRED" } });
});

test("adding a passkey and logging in with it in the browser", async ({ page, tenants: { a, password } }) => {
  const passkey = new SoftwarePasskey();
  await usePasskeyInBrowser(page, passkey);
  await cacheCdn(page.context());
  await login(page, a.users.limited.email, password);
  await page.goto("/user.php");
  await page.getByRole("link", { name: "Password & Sign-in" }).click();
  await page.getByRole("button", { name: "Add a passkey" }).click();
  await page.locator(".bootbox-input-password").fill(password);
  await page.getByRole("button", { name: "OK" }).click();
  await page.locator(".bootbox-input-text").fill("My laptop");
  await page.getByRole("button", { name: "OK" }).click();
  await expect(page.locator("#mfaRecoveryCodes")).toContainText(/^[a-z0-9]{5}-[a-z0-9]{5}/);
  await page.getByRole("button", { name: "I've saved them" }).click();
  await page.getByRole("link", { name: "Password & Sign-in" }).click();
  await expect(page.locator("#mfaPasskeysTable")).toContainText("My laptop");

  await page.goto("/login/?logout");
  await page.goto("/login/");
  await page.locator("#emailInput").fill(a.users.limited.email);
  await page.locator("#passwordInput").fill(password);
  await page.getByRole("button", { name: "Login" }).click();
  await page.waitForURL(/\/login\/\?mfa/);
  await page.getByRole("button", { name: "Use a passkey" }).click();
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
  expect(await loggedIn(new Session(page.request))).toBe(true);
});
