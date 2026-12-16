import type { APIRequestContext, PlaywrightWorkerArgs } from "@playwright/test";
import { test, expect, dbQuery, seedTenants, succeeded, Session } from "../tenants";
import { BASE_URL } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { totp } from "../mfa";

/**
 * "Remember this device": after a code, a browser can skip the code for 30 days (usersMfaDevices), and each
 * business decides how long it accepts that (instances_mfaRememberDays). The business the session is in is
 * checked on every page and API call, so moving into a stricter one asks for a code there (a step-up).
 * Uses business A's and B's limited users and the user in both, reset by setup/tenants.php.
 */

type Playwright = PlaywrightWorkerArgs["playwright"];

test.afterEach(() => {
  seedTenants();
});

const contexts: APIRequestContext[] = [];
test.afterEach(async () => {
  for (const context of contexts.splice(0)) await context.dispose();
});

/** A browser: its cookies (the session, and any remembered device) last between logins */
async function browser(playwright: Playwright) {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(request);
  return new Session(request);
}

async function passwordLogin(session: Session, email: string, password: string) {
  await session.request.get("/login/?logout", { maxRedirects: 0 });
  return (await session.api("/api/login/login.php", { formInput: email, password })).json;
}

/** Whether the session can open the user's own account page, rather than being asked for a code */
async function loggedIn(session: Session) {
  return (await session.page("/user.php")).body.includes('id="passwordsocial"');
}

/** Turns on an authenticator app for the user; returns its secret */
async function enableMfa(session: Session, email: string, password: string) {
  await passwordLogin(session, email, password);
  const secret = (await session.api("/api/account/mfa/totpSetup.php", { password })).json.response.secret as string;
  expect(succeeded(await session.api("/api/account/mfa/totpConfirm.php", { code: totp(secret) }))).toBe(true);
  return secret;
}

/** Lets the next code be accepted, as if 30 seconds had passed since the last one was used */
function forgetLastCode(userId: number) {
  dbQuery("UPDATE usersMfaTotp SET usersMfaTotp_lastStep = NULL WHERE users_userid = ?", [userId]);
}

/** Logs in with the password and a code, ticking "Don't ask again on this device" if `remember` */
async function loginWithCode(session: Session, userId: number, email: string, password: string, secret: string, remember: boolean) {
  forgetLastCode(userId);
  expect((await passwordLogin(session, email, password)).response.mfaRequired).toBe(true);
  const result = await session.api("/api/login/mfa.php", { code: totp(secret), remember: remember ? 1 : 0 });
  expect(result.json).toMatchObject({ result: true });
}

/** The user's devices that are still remembered (earlier tests' are already forgotten) */
const devices = (userId: number) =>
  dbQuery<{ id: number }>("SELECT usersMfaDevices_id id FROM usersMfaDevices WHERE users_userid = ? AND usersMfaDevices_deleted = 0 ORDER BY usersMfaDevices_id", [userId]);

test("a remembered device skips the code at the next password login; others still ask", async ({ playwright, tenants: { a, password } }) => {
  const user = a.users.limited;
  const laptop = await browser(playwright);
  const secret = await enableMfa(laptop, user.email, password);

  // Without ticking the box, the next login asks again
  await loginWithCode(laptop, user.id, user.email, password, secret, false);
  expect(devices(user.id)).toHaveLength(0);
  expect((await passwordLogin(laptop, user.email, password)).response.mfaRequired).toBe(true);

  await loginWithCode(laptop, user.id, user.email, password, secret, true);
  expect(devices(user.id)).toHaveLength(1);
  // Only a hash of the token is stored
  const [{ hash }] = dbQuery<{ hash: string }>("SELECT usersMfaDevices_tokenHash hash FROM usersMfaDevices WHERE users_userid = ? AND usersMfaDevices_deleted = 0", [user.id]);
  const cookies = (await laptop.request.storageState()).cookies.filter((c) => c.name.startsWith("mfaDevice_"));
  expect(cookies).toHaveLength(1);
  expect(cookies[0]).toMatchObject({ httpOnly: true, sameSite: "Lax" });
  expect(cookies[0].value).not.toBe(hash);

  const next = await passwordLogin(laptop, user.email, password);
  expect(next.result).toBe(true);
  expect(next.response.mfaRequired).toBeUndefined();
  expect(await loggedIn(laptop)).toBe(true);

  // It still needs the password
  expect((await passwordLogin(laptop, user.email, "wrong password")).result).toBe(false);
  expect(await loggedIn(laptop)).toBe(false);

  // Another browser hasn't been remembered
  const phone = await browser(playwright);
  expect((await passwordLogin(phone, user.email, password)).response.mfaRequired).toBe(true);
  expect(await loggedIn(phone)).toBe(false);
});

test("a remembered device only works for the user who ticked the box, and only until it expires", async ({ playwright, tenants: { a, b, password } }) => {
  const laptopA = await browser(playwright);
  const secretA = await enableMfa(laptopA, a.users.limited.email, password);
  await loginWithCode(laptopA, a.users.limited.id, a.users.limited.email, password, secretA, true);
  const laptopB = await browser(playwright);
  const secretB = await enableMfa(laptopB, b.users.limited.email, password);
  await loginWithCode(laptopB, b.users.limited.id, b.users.limited.email, password, secretB, true);

  // A's token, put in the cookie B's device uses
  const cookieA = (await laptopA.request.storageState()).cookies.find((c) => c.name.startsWith("mfaDevice_"))!;
  const cookieB = (await laptopB.request.storageState()).cookies.find((c) => c.name.startsWith("mfaDevice_"))!;
  expect(cookieA.name).not.toBe(cookieB.name);
  const forged = await playwright.request.newContext({ baseURL: BASE_URL, storageState: { cookies: [{ ...cookieB, value: cookieA.value }], origins: [] } });
  contexts.push(forged);
  expect((await passwordLogin(new Session(forged), b.users.limited.email, password)).response.mfaRequired).toBe(true);

  // Expired
  dbQuery("UPDATE usersMfaDevices SET usersMfaDevices_expires = NOW() - INTERVAL 1 MINUTE WHERE users_userid = ?", [a.users.limited.id]);
  expect((await passwordLogin(laptopA, a.users.limited.email, password)).response.mfaRequired).toBe(true);
});

test("forgetting a device, changing the password, or turning MFA off asks for a code again", async ({ playwright, tenants: { a, b, password } }) => {
  const user = a.users.limited;
  const laptop = await browser(playwright);
  const secret = await enableMfa(laptop, user.email, password);
  await loginWithCode(laptop, user.id, user.email, password, secret, true);
  const [{ id }] = devices(user.id);

  // Another user can't forget it
  const other = await browser(playwright);
  await passwordLogin(other, b.users.limited.email, password);
  expect((await other.api("/api/account/mfa/forgetDevices.php", { usersMfaDevices_id: id })).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect(devices(user.id)).toEqual([{ id }]);

  // The account page lists it as this device
  const page = await laptop.page("/user.php");
  expect(page.body).toContain('id="mfaDevicesTable"');
  expect(page.body).toContain("This device");

  // Forgetting it also stops a session it started (rather than one that entered a code) from being used
  expect((await passwordLogin(laptop, user.email, password)).response.mfaRequired).toBeUndefined();
  expect(await loggedIn(laptop)).toBe(true);
  expect(succeeded(await laptop.api("/api/account/mfa/forgetDevices.php", { usersMfaDevices_id: id }))).toBe(true);
  expect(await loggedIn(laptop)).toBe(false);
  expect((await passwordLogin(laptop, user.email, password)).response.mfaRequired).toBe(true);

  // Changing the password forgets every device
  await loginWithCode(laptop, user.id, user.email, password, secret, true);
  const newPassword = "e2e new password 12345";
  expect(succeeded(await laptop.api("/api/account/changePass.php", { oldpass: password, newpass: newPassword }))).toBe(true);
  expect(devices(user.id)).toEqual([]);
  expect((await passwordLogin(laptop, user.email, newPassword)).response.mfaRequired).toBe(true);
  seedTenants(); // The password back to the usual one, and MFA off

  // Turning MFA off forgets them too
  const secret2 = await enableMfa(laptop, user.email, password);
  await loginWithCode(laptop, user.id, user.email, password, secret2, true);
  expect(devices(user.id)).toHaveLength(1);
  await passwordLogin(laptop, user.email, password); // Through the remembered device
  expect(succeeded(await laptop.api("/api/account/mfa/disable.php", { password }))).toBe(true);
  expect(devices(user.id)).toEqual([]);
  // With nothing to enter a code from, that session isn't asked for one
  expect(await loggedIn(laptop)).toBe(true);
});

test("a business that always asks for a code asks for one despite a remembered device", async ({ playwright, tenants: { a, password } }) => {
  const user = a.users.limited;
  const laptop = await browser(playwright);
  const secret = await enableMfa(laptop, user.email, password);
  await loginWithCode(laptop, user.id, user.email, password, secret, true);
  dbQuery("UPDATE instances SET instances_mfaRememberDays = 0 WHERE instances_id = ?", [a.instanceId]);

  // The password is enough to start the session, but the business asks for a code before anything else
  expect((await passwordLogin(laptop, user.email, password)).response.mfaRequired).toBeUndefined();
  const home = await laptop.page("/");
  expect(home.body).toContain('id="mfaForm"');
  expect(home.body).toContain(`${a.marker} Ltd`);
  expect(home.body).not.toContain(`${a.marker} project`);
  // No point offering to remember the device here
  expect(home.body).not.toContain('id="mfaRemember"');
  expect((await laptop.api("/api/projects/list.php")).json).toMatchObject({ result: false, error: { code: "MFA-STEP-UP" } });

  forgetLastCode(user.id);
  const stepUp = await laptop.api("/api/login/mfa.php", { code: totp(secret) });
  expect(stepUp.json).toMatchObject({ result: true, response: { redirect: `${BASE_URL}/` } });
  expect((await laptop.page("/")).body).toContain(`${a.marker} project`);
  expect(mentionsProjects(await laptop.api("/api/projects/list.php"), a.marker)).toBe(true);
});

function mentionsProjects(response: { body: string }, marker: string) {
  return response.body.includes(`${marker} project`);
}

test("a business that accepts remembered devices for 7 days asks for a code for an older one", async ({ playwright, tenants: { a, password } }) => {
  const user = a.users.limited;
  const laptop = await browser(playwright);
  const secret = await enableMfa(laptop, user.email, password);
  await loginWithCode(laptop, user.id, user.email, password, secret, true);
  dbQuery("UPDATE instances SET instances_mfaRememberDays = 7 WHERE instances_id = ?", [a.instanceId]);

  await passwordLogin(laptop, user.email, password);
  expect(await loggedIn(laptop)).toBe(true);

  dbQuery("UPDATE usersMfaDevices SET usersMfaDevices_created = NOW() - INTERVAL 10 DAY WHERE users_userid = ?", [user.id]);
  await passwordLogin(laptop, user.email, password);
  expect(await loggedIn(laptop)).toBe(false);
  expect((await laptop.page("/")).body).toContain('id="mfaForm"');
});

test("moving into a stricter business asks for a code there, and not again once given", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const laptop = await browser(playwright);
  const secret = await enableMfa(laptop, sharedUser.email, password);
  await loginWithCode(laptop, sharedUser.id, sharedUser.email, password, secret, true);
  dbQuery("UPDATE instances SET instances_mfaRememberDays = 0 WHERE instances_id = ?", [b.instanceId]);

  // Signed in with the remembered device, in A, which accepts it
  expect(succeeded(await laptop.api("/api/instances/switch.php", { instances_id: a.instanceId }))).toBe(true);
  await passwordLogin(laptop, sharedUser.email, password);
  expect((await laptop.page("/")).body).toContain(`${a.marker} project`);

  // Switching to B is allowed, but B asks for a code before showing anything
  expect(succeeded(await laptop.api("/api/instances/switch.php", { instances_id: b.instanceId }))).toBe(true);
  const inB = await laptop.page("/");
  expect(inB.body).toContain('id="mfaForm"');
  expect(inB.body).toContain(`${b.marker} Ltd`);
  expect(inB.body).not.toContain(`${b.marker} project`);
  // Asking for B's records from A's session is refused too
  expect((await laptop.api("/api/projects/list.php", { instances_id: b.instanceId })).json).toMatchObject({ result: false, error: { code: "MFA-STEP-UP" } });

  forgetLastCode(sharedUser.id);
  expect(succeeded(await laptop.api("/api/login/mfa.php", { code: totp(secret) }))).toBe(true);
  expect((await laptop.page("/")).body).toContain(`${b.marker} project`);
  // Having given a code, A doesn't ask again
  expect(succeeded(await laptop.api("/api/instances/switch.php", { instances_id: a.instanceId }))).toBe(true);
  expect((await laptop.page("/")).body).toContain(`${a.marker} project`);
});

test("a business admin chooses how long remembered devices are accepted", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const days = (id: number) => dbQuery<{ d: number }>("SELECT instances_mfaRememberDays d FROM instances WHERE instances_id = ?", [id])[0].d;
  expect(days(a.instanceId)).toBe(30);
  expect(succeeded(await asA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRememberDays: 14 }))).toBe(false);
  expect(succeeded(await asA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRememberDays: 7 }))).toBe(true);
  expect(days(a.instanceId)).toBe(7);
  expect(days(b.instanceId)).toBe(30);
  expect((await asA.page("/instances/settings.php")).body).toMatch(/<option value="7"\s+selected>/);

  expect((await asLimitedA.api("/api/instances/editInstanceMfaPolicy.php", { instances_mfaRememberDays: 0 })).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  expect(days(a.instanceId)).toBe(7);
});

test("ticking the box in the browser skips the code next time", async ({ page, tenants: { a, password } }) => {
  const user = a.users.limited;
  await cacheCdn(page.context());
  const session = new Session(page.request);
  const secret = await enableMfa(session, user.email, password);
  forgetLastCode(user.id);

  await page.goto("/login/?logout");
  await page.goto("/login/");
  await page.locator("#emailInput").fill(user.email);
  await page.locator("#passwordInput").fill(password);
  await page.getByRole("button", { name: "Login" }).click();
  await page.waitForURL(/\/login\/\?mfa/);
  await page.locator('label[for="mfaRemember"]').click(); // Bootstrap's custom checkbox: the label covers the input
  await expect(page.locator("#mfaRemember")).toBeChecked();
  await page.getByLabel("Verification code").fill(totp(secret));
  await page.getByRole("button", { name: "Verify" }).click();
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));

  await page.goto("/login/?logout");
  await login(page, user.email, password);
  expect(await loggedIn(session)).toBe(true);

  await page.goto("/user.php");
  await page.getByRole("link", { name: "Password & Sign-in" }).click();
  await expect(page.locator("#mfaDevicesTable")).toContainText("This device");
  await page.locator("#mfaDevicesTable").getByRole("button", { name: "Forget" }).click();
  await expect(page.locator("#mfaForm")).toBeVisible();
});
