import type { APIRequestContext, PlaywrightWorkerArgs } from "@playwright/test";
import { test, expect, dbQuery, seedTenants, succeeded, Session, type Tenant } from "../tenants";
import { BASE_URL } from "../env";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { totp } from "../mfa";

/**
 * Which business a user in more than one starts in when they log in (users_instanceOnLogin): the one they used
 * last (the default), a home business, or one they pick each time. Uses the seeded user in both A and B;
 * setup/tenants.php puts the setting back to "last".
 */

type Playwright = PlaywrightWorkerArgs["playwright"];

test.afterEach(() => {
  seedTenants();
});

const contexts: APIRequestContext[] = [];
test.afterEach(async () => {
  for (const context of contexts.splice(0)) await context.dispose();
});

async function browser(playwright: Playwright) {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  contexts.push(request);
  return new Session(request);
}

/** Logs out and back in with a password, in the same browser */
async function relogin(session: Session, email: string, password: string) {
  await session.request.get("/login/?logout", { maxRedirects: 0 });
  expect((await session.api("/api/login/login.php", { formInput: email, password })).json).toMatchObject({ result: true });
}

/** Which business the dashboard is showing: its project is in the sidebar */
async function businessShown(session: Session, a: Tenant, b: Tenant) {
  const body = (await session.page("/")).body;
  if (body.includes('id="chooseInstanceList"')) return "picker";
  if (body.includes('id="mfaForm"')) return "code";
  const inA = body.includes(`${a.marker} project`);
  const inB = body.includes(`${b.marker} project`);
  return inA && !inB ? "A" : inB && !inA ? "B" : "unclear";
}

const setting = async (session: Session, mode: string, home?: number) =>
  session.api("/api/account/instanceOnLogin.php", { users_instanceOnLogin: mode, ...(home ? { users_homeInstanceID: home } : {}) });

test("by default, logging in opens the business used last", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const session = await browser(playwright);
  await relogin(session, sharedUser.email, password);
  expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: b.instanceId }))).toBe(true);
  await relogin(session, sharedUser.email, password);
  expect(await businessShown(session, a, b)).toBe("B");
  expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: a.instanceId }))).toBe(true);
  await relogin(session, sharedUser.email, password);
  expect(await businessShown(session, a, b)).toBe("A");
});

test("a home business opens at every login, and switching still works until the next one", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const session = await browser(playwright);
  await relogin(session, sharedUser.email, password);
  expect(succeeded(await setting(session, "home", a.instanceId))).toBe(true);
  expect(dbQuery("SELECT users_instanceOnLogin m, users_homeInstanceID h FROM users WHERE users_userid = ?", [sharedUser.id])[0]).toEqual({ m: "home", h: a.instanceId });

  expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: b.instanceId }))).toBe(true);
  expect(await businessShown(session, a, b)).toBe("B");
  await relogin(session, sharedUser.email, password);
  expect(await businessShown(session, a, b)).toBe("A");

  // Removed from their home business: they fall back to the one used last
  dbQuery("UPDATE userInstances JOIN instancePositions USING (instancePositions_id) SET userInstances_deleted = 1 WHERE users_userid = ? AND instancePositions.instances_id = ?", [sharedUser.id, a.instanceId]);
  await relogin(session, sharedUser.email, password);
  expect(await businessShown(session, a, b)).toBe("B");
});

test("asking each time shows a list of the user's businesses first, once per login", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const session = await browser(playwright);
  await relogin(session, sharedUser.email, password);
  expect(succeeded(await setting(session, "pick"))).toBe(true);
  await relogin(session, sharedUser.email, password);

  const picker = await session.page(`/project/?id=${a.projectId}`);
  expect(picker.body).toContain('id="chooseInstanceList"');
  expect(picker.body).toContain(`${a.marker} Ltd`);
  expect(picker.body).toContain(`${b.marker} Ltd`);
  expect(picker.body).not.toContain(`${a.marker} project`);

  expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: b.instanceId }))).toBe(true);
  expect(await businessShown(session, a, b)).toBe("B");
  // Switching later doesn't bring the list back
  expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: a.instanceId }))).toBe(true);
  expect(await businessShown(session, a, b)).toBe("A");
  // The next login does
  await relogin(session, sharedUser.email, password);
  expect(await businessShown(session, a, b)).toBe("picker");
});

test("a user in one business isn't asked to choose", async ({ playwright, tenants: { a, b, password } }) => {
  const session = await browser(playwright);
  await relogin(session, a.users.limited.email, password);
  expect(succeeded(await setting(session, "pick"))).toBe(true);
  await relogin(session, a.users.limited.email, password);
  expect(await businessShown(session, a, b)).toBe("A");
});

test("the setting only takes one of the user's own businesses", async ({ playwright, tenants: { a, b, password } }) => {
  const session = await browser(playwright);
  await relogin(session, a.users.full.email, password);
  expect((await setting(session, "home", b.instanceId)).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect((await setting(session, "home")).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect((await setting(session, "sometimes")).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  // Only ever their own account
  expect(succeeded(await session.api("/api/account/instanceOnLogin.php", { users_instanceOnLogin: "pick", users_userid: b.users.full.id }))).toBe(true);
  expect(dbQuery("SELECT users_instanceOnLogin m FROM users WHERE users_userid = ?", [b.users.full.id])[0]).toEqual({ m: "last" });
  expect(dbQuery("SELECT users_instanceOnLogin m FROM users WHERE users_userid = ?", [a.users.full.id])[0]).toEqual({ m: "pick" });
});

test.describe("with a remembered device", () => {
  /** The shared user with an authenticator app and this browser remembered; A accepts that, B always asks */
  async function setUp(playwright: Playwright, sharedUser: { id: number; email: string }, password: string, b: Tenant) {
    const session = await browser(playwright);
    await relogin(session, sharedUser.email, password);
    const secret = (await session.api("/api/account/mfa/totpSetup.php", { password })).json.response.secret as string;
    expect(succeeded(await session.api("/api/account/mfa/totpConfirm.php", { code: totp(secret) }))).toBe(true);
    dbQuery("UPDATE usersMfaTotp SET usersMfaTotp_lastStep = NULL WHERE users_userid = ?", [sharedUser.id]);
    await relogin(session, sharedUser.email, password);
    expect(succeeded(await session.api("/api/login/mfa.php", { code: totp(secret), remember: 1 }))).toBe(true);
    dbQuery("UPDATE instances SET instances_mfaRememberDays = 0 WHERE instances_id = ?", [b.instanceId]);
    return { session, secret };
  }

  test("starting in a home business that always asks for a code asks for it, and stays there after", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
    const { session, secret } = await setUp(playwright, sharedUser, password, b);
    expect(succeeded(await setting(session, "home", b.instanceId))).toBe(true);
    await relogin(session, sharedUser.email, password);
    expect(await businessShown(session, a, b)).toBe("code");

    dbQuery("UPDATE usersMfaTotp SET usersMfaTotp_lastStep = NULL WHERE users_userid = ?", [sharedUser.id]);
    expect(succeeded(await session.api("/api/login/mfa.php", { code: totp(secret) }))).toBe(true);
    expect(await businessShown(session, a, b)).toBe("B");
  });

  test("picking a business that always asks for a code asks for it then, and the choice sticks", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
    const { session, secret } = await setUp(playwright, sharedUser, password, b);
    expect(succeeded(await setting(session, "pick"))).toBe(true);
    await relogin(session, sharedUser.email, password);
    expect(await businessShown(session, a, b)).toBe("picker");

    // A accepts the remembered device
    expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: a.instanceId }))).toBe(true);
    expect(await businessShown(session, a, b)).toBe("A");

    // Moving to B asks for a code, and after it they're in B, without being asked to choose again
    expect(succeeded(await session.api("/api/instances/switch.php", { instances_id: b.instanceId }))).toBe(true);
    expect(await businessShown(session, a, b)).toBe("code");
    dbQuery("UPDATE usersMfaTotp SET usersMfaTotp_lastStep = NULL WHERE users_userid = ?", [sharedUser.id]);
    expect(succeeded(await session.api("/api/login/mfa.php", { code: totp(secret) }))).toBe(true);
    expect(await businessShown(session, a, b)).toBe("B");
  });
});

test("choosing in the browser", async ({ page, tenants: { b, sharedUser, password } }) => {
  await cacheCdn(page.context());
  await login(page, sharedUser.email, password);
  await page.goto("/user.php");
  await page.locator("#accountMenu").getByRole("link", { name: "Profile" }).click();
  await page.locator('label[for="instanceOnLoginPick"]').click();
  await page.locator("#instanceOnLoginSave").click();
  await expect(page.locator(".bootbox")).toContainText("Saved");

  await page.goto("/login/?logout");
  await login(page, sharedUser.email, password);
  await expect(page.locator("#chooseInstanceList")).toBeVisible();
  await page.locator("#chooseInstanceList").getByText(`${b.marker} Ltd`).click();
  await expect(page.locator("#chooseInstanceList")).toHaveCount(0);
  await expect(page.getByText(`${b.marker} Ltd`).first()).toBeVisible();
  expect(dbQuery("SELECT users_selectedInstanceIDLast i FROM users WHERE users_userid = ?", [sharedUser.id])[0]).toEqual({ i: b.instanceId });
});
