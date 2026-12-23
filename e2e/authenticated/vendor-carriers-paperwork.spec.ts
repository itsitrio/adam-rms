import fs from "fs";
import os from "os";
import path from "path";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, formData, mentions, seedTenants, snapshot, succeeded, test, type Params, type Session, type Tenant } from "../tenants";

/**
 * A vendor's page (vendor.php) and what hangs off a vendor: being a project's carrier, its optional paperwork
 * (src/common/libs/bCMS/vendorPaperwork.php) and the team member who is the same person. vendors.spec.ts has the rest.
 */

const PREFIX = "Vendor extras";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
let folder: string;
test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-vendor-paperwork-"));
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled'), ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
});
test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
});
test.afterEach(({ tenants: { a, b } }) => {
  dbQuery("UPDATE vendors SET vendors_deleted = 1, users_userid = NULL WHERE vendors_name LIKE ?", [`${PREFIX}%`]);
  dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE ?", [`${PREFIX}%`]);
  dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [a.instanceId, a.purchaseOrderId, a.subrentalOrderId]);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id IN (?, ?)", [a.instanceId, b.instanceId]);
});

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(`/api/${endpoint}.php`, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
let made = 0;
const newVendor = async (session: Session, label: string, values: Params = {}) =>
  (await ok(session, "vendors/new", { vendors_name: `${PREFIX} ${label} ${Date.now()}${made++}`, ...values })).vendors_id as number;
const vendorRow = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM vendors WHERE vendors_id = ?", [id])[0];
const day = (days: number) => {
  const date = new Date();
  date.setDate(date.getDate() + days);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
};
const savePaperwork = async (session: Session, params: Params) => (await ok(session, "vendors/paperwork/save", params)).vendorPaperwork_id as number;
const turnOn = (session: Session, required = "") => ok(session, "instances/editInstanceDocuments", { vendorPaperwork: "true", vendorPaperworkRequired: required });

test("a vendor's page shows it, its links and its purchase orders", async ({ asA, tenants: { a } }) => {
  const page = await asA.page(`/vendor.php?id=${a.vendorId}`);
  for (const text of [`${a.marker} vendor contact`, `${a.marker} vendor notes`, "Net 30", `/purchaseOrder.php?id=${a.purchaseOrderId}"`, "LPO-", `/purchaseOrder.php?vendor=${a.vendorId}"`]) expect(page.body).toContain(text);
  expect(page.body).not.toContain('id="vendorPaperwork"');
  // The lists lead to it, as do links to what used to be a filter of the list
  expect((await asA.page("/purchaseOrders.php")).body).toContain(`/vendor.php?id=${a.vendorId}"`);
  expect((await asA.page("/vendors.php")).body).toContain(`/vendor.php?id=${a.vendorId}"`);
  expect(mentions(await asA.page(`/vendors.php?id=${a.vendorId}`), `data-vendor-id="${a.vendorId}"`)).toBe(true);
  for (const id of ["999999999", "x", `${a.vendorId}x`]) expect(mentions(await asA.page(`/vendor.php?id=${id}`), "Page not found")).toBe(true);
});

test("a project's carrier can be a vendor marked as one, in place of a client", async ({ asA, tenants: { a, b } }) => {
  const client = (await ok(asA, "clients/new", { clients_name: `${PREFIX} client ${Date.now()}` })).clients_id as number;
  const details = { phone: "555-0177", address: "9 Depot Road", email: "depot@example.com", website: "https://depot.example.com" };
  const as = (kind: string) => Object.fromEntries(Object.entries(details).map(([key, value]) => [`${kind}_${key}`, value]));
  await ok(asA, "clients/edit", { formData: formData({ clients_id: client, clients_isCarrier: 1, ...as("clients") }) });
  const vendor = await newVendor(asA, "carrier", as("vendors"));
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-07-01 09:00:00", end: "2037-07-01 18:00:00" });
  const change = (params: Params) => asA.api("/api/projects/changeShipping.php", { projects_id: project, ...params });
  const carriers = () => dbQuery("SELECT carrierClients_id client, carrierVendors_id vendor FROM projects WHERE projects_id = ?", [project])[0];
  // The delivery note's text. A carrier client and a carrier vendor with the same details print the same
  const note = async (plain: string) => {
    const name = plain.replace(/ /g, "\\u0020"); // As it is written in the page's script
    const response = await asA.page(`/project/projectInvoice.php?id=${project}&type=deliveryNote`);
    return { named: response.body.includes(name), text: response.body.split(name).join("(carrier)").replace(/\d{1,2}:\d{2}(:\d{2})?( ?[AP]M)?/gi, "(time)") };
  };

  // A delivery note names a carrier once there is a ship-to
  expect(succeeded(await change({ shipToClients_id: a.clientId }))).toBe(true);

  // Until a vendor is marked, only clients are offered, as before
  const picker = async () => (await asA.page(`/project/?id=${project}`)).body.match(/<select[^>]*id="editProjectCarrier"[\s\S]*?<\/select>/)?.[0] ?? "";
  expect(succeeded(await change({ carrierVendors_id: vendor }))).toBe(false);
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = (SELECT projectsTypes_id FROM projects WHERE projects_id = ?)", [project]);
  expect(await picker()).toContain(`value="${client}"`);
  expect(await picker()).not.toMatch(/optgroup|vendor-/);

  await ok(asA, "vendors/edit", { vendors_id: vendor, vendors_isCarrier: 1 });
  expect(await picker()).toMatch(new RegExp(`optgroup label="Vendors"[\\s\\S]*value="vendor-${vendor}"[\\s\\S]*optgroup label="Clients"[\\s\\S]*value="${client}"`));

  // One takes the place of the other, whichever is sent, and an empty value for either is no carrier
  expect(succeeded(await change({ carrierClients_id: client }))).toBe(true);
  expect(carriers()).toEqual({ client, vendor: null });
  const byClient = await note(dbQuery<{ n: string }>("SELECT clients_name n FROM clients WHERE clients_id = ?", [client])[0].n);
  expect(succeeded(await change({ carrierVendors_id: vendor }))).toBe(true);
  expect(carriers()).toEqual({ client: null, vendor });
  expect(succeeded(await change({ carrierVendors_id: vendor, carrierClients_id: client }))).toBe(false);
  dbQuery("UPDATE vendors SET vendors_isCarrier = 1 WHERE vendors_id = ?", [b.vendorId]);
  expect(succeeded(await change({ carrierVendors_id: b.vendorId })), "another business's vendor").toBe(false);
  dbQuery("UPDATE vendors SET vendors_isCarrier = 0 WHERE vendors_id = ?", [b.vendorId]);
  expect(carriers()).toEqual({ client: null, vendor });

  // It is named as a client would be, and still offered to the project that has it once it's no longer marked
  expect((await asA.api("/api/projects/data.php", { id: project })).json.response.project.carrier_name).toBe(vendorRow(vendor).vendors_name);
  await ok(asA, "vendors/edit", { vendors_id: vendor, vendors_isCarrier: 0 });
  expect(await picker()).toMatch(new RegExp(`value="vendor-${vendor}" selected`));
  const byVendor = await note(vendorRow(vendor).vendors_name);
  expect(byClient.named).toBe(true);
  expect(byVendor).toEqual(byClient);
  expect(succeeded(await change({ carrierClients_id: "" }))).toBe(true);
  expect(carriers()).toEqual({ client: null, vendor: null });
});

test("paperwork is off until the business turns it on", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const add = { vendors_id: a.vendorId, vendorPaperwork_type: "w9" };
  const before = snapshot(a.instanceId);
  expect(succeeded(await asA.api("/api/vendors/paperwork/save.php", add))).toBe(false);
  expect(succeeded(await asA.api("/api/vendors/paperwork/delete.php", { vendorPaperwork_id: a.vendorPaperworkId }))).toBe(false);
  expect(snapshot(a.instanceId)).toEqual(before);
  // In what it says: the script that pays bills has a place for a warning about it
  const says = (await asA.page(`/vendor.php?id=${a.vendorId}`)).body.replace(/<script[\s\S]*?<\/script>/g, "").replace(/<[^>]+>/g, "");
  expect(says).toContain(`${a.marker} vendor`);
  expect(says).not.toMatch(/paperwork/i);

  expect(succeeded(await asA.api("/api/instances/editInstanceDocuments.php", { vendorPaperworkRequired: "w9,other" }))).toBe(false);
  await turnOn(asA);
  expect(mentions(await asA.page(`/vendor.php?id=${a.vendorId}`), `${a.marker} paperwork notes`)).toBe(true);

  // Another business's records, and a user without the permission. B keeps paperwork too, so it isn't that which refuses them
  dbQuery("UPDATE instances SET instances_config_documents = '{\"vendorPaperwork\":true}' WHERE instances_id = ?", [b.instanceId]);
  const [ofA, ofB] = [snapshot(a.instanceId), snapshot(b.instanceId)];
  for (const [session, t] of [[asA, b], [asLimitedA, a]] as [Session, Tenant][]) {
    for (const [endpoint, params] of [
      ["save", { vendors_id: t.vendorId, vendorPaperwork_type: "w9" }], ["save", { vendorPaperwork_id: t.vendorPaperworkId, vendorPaperwork_type: "w9" }], ["delete", { vendorPaperwork_id: t.vendorPaperworkId }],
    ] as [string, Params][]) expect(succeeded(await session.api(`/api/vendors/paperwork/${endpoint}.php`, params)), `${endpoint} ${t.marker}`).toBe(false);
  }
  expect(snapshot(a.instanceId)).toEqual(ofA);
  expect(snapshot(b.instanceId)).toEqual(ofB);
  await ok(asA, "vendors/paperwork/delete", { vendorPaperwork_id: a.vendorPaperworkId });
  expect(dbQuery("SELECT vendorPaperwork_deleted d FROM vendorPaperwork WHERE vendorPaperwork_id = ?", [a.vendorPaperworkId])).toEqual([{ d: 1 }]);
  seedTenants();
});

test("paperwork that has expired, is about to or is required and missing is warned about", async ({ asA, tenants: { a } }) => {
  await turnOn(asA, "w9,insurance");
  const vendor = await newVendor(asA, "insured");
  const name = vendorRow(vendor).vendors_name as string;
  const list = async () => [...(await asA.page(`/vendors.php?q=${encodeURIComponent(name)}`)).body.matchAll(/badge badge-(?:danger|warning)">([^<]*)/g)].map((match) => match[1]);
  const own = async () => (await asA.page(`/vendor.php?id=${vendor}`)).body.match(/id="vendorPaperworkWarnings"[\s\S]*?<\/div>/)?.[0] ?? "";
  const payee = async () => (await ok(asA, "vendors/payee", { vendors_id: vendor })).paperwork;

  // Missing is for the vendor's page and purchase orders; the list keeps to what was there and is running out
  expect(await payee()).toEqual(["W-9 missing", "Insurance missing"]);
  expect(await own()).toContain("Insurance missing");
  expect(await list()).toEqual([]);

  await savePaperwork(asA, { vendors_id: vendor, vendorPaperwork_type: "w9", vendorPaperwork_received: day(-3) });
  const insurance = await savePaperwork(asA, { vendors_id: vendor, vendorPaperwork_type: "insurance", vendorPaperwork_expires: day(-1) });
  await savePaperwork(asA, { vendors_id: vendor, vendorPaperwork_type: "other", vendorPaperwork_label: "Permit", vendorPaperwork_expires: day(30) });
  expect(await payee()).toEqual(["Insurance expired"]);
  expect(await list()).toEqual(["Insurance expired", "Permit expires in 30 days"]);

  // Changing when it expires, and a newer record beside an expired one, both put it right
  const change = (expires: string) => savePaperwork(asA, { vendorPaperwork_id: insurance, vendorPaperwork_type: "insurance", vendorPaperwork_expires: expires });
  await change(day(0));
  expect(await payee()).toEqual([]);
  expect(await list()).toEqual(["Insurance expires today", "Permit expires in 30 days"]);
  await change(day(-1));
  await savePaperwork(asA, { vendors_id: vendor, vendorPaperwork_type: "insurance", vendorPaperwork_expires: day(31) });
  expect(await list()).toEqual(["Permit expires in 30 days"]);

  for (const bad of [{ vendorPaperwork_type: "passport" }, { vendorPaperwork_type: "other" }, { vendorPaperwork_type: "w9", vendorPaperwork_expires: "2030-02-30" }]) {
    expect((await asA.api("/api/vendors/paperwork/save.php", { vendors_id: vendor, ...bad })).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
  // It never stops a purchase order being issued
  const order = (await ok(asA, "purchaseOrders/new", { purchaseOrders_type: "labor", vendors_id: await newVendor(asA, "no paperwork"), lines: JSON.stringify([{ quantity: "1", description: "Something", rate: "1" }]) })).purchaseOrders_id;
  expect((await asA.page(`/purchaseOrder.php?id=${order}`)).body).toContain('"paperwork":["W-9 missing","Insurance missing"]');
  await ok(asA, "purchaseOrders/status", { purchaseOrders_id: order, status: "issued" });
});

test("a paperwork file is opened only by those who can see paperwork", async ({ asA, asLimitedA, playwright, tenants: { a }, baseURL }) => {
  await turnOn(asA);
  const vendor = await newVendor(asA, "file");
  const file = (name: string, content: string) => ({ name, mimeType: "application/pdf", buffer: Buffer.from(content) });
  const send = (params: Record<string, string | number>, upload: ReturnType<typeof file>) => asA.upload("/api/vendors/paperwork/save.php", { vendorPaperwork_type: "w9", ...params, file: upload });
  expect(succeeded(await send({ vendors_id: vendor }, file("w9.php", "<?php")))).toBe(false);
  expect(dbQuery("SELECT * FROM vendorPaperwork WHERE vendors_id = ?", [vendor])).toEqual([]);

  const added = await send({ vendors_id: vendor }, file("w9.pdf", "%PDF first"));
  expect(added.json, added.body.slice(0, 300)).toMatchObject({ result: true });
  const id = added.json.response.vendorPaperwork_id as number;
  const stored = () => dbQuery<{ f: number }>("SELECT s3files_id f FROM vendorPaperwork WHERE vendorPaperwork_id = ? AND vendorPaperwork_deleted = 0", [id])[0].f;
  const first = stored();
  const open = (session: Session, params: Params) => session.api("/api/file/index.php", params);
  const link = await open(asA, { f: first });
  expect((await asA.page(link.json.response.url)).body).toBe("%PDF first");

  // Someone who can see vendors but not paperwork, someone not logged in, and a share key
  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  const anyone = await playwright.request.newContext({ baseURL });
  try {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},VENDORS:VIEW`, a.positions.limited]);
    expect(mentions(await asLimitedA.page(`/vendor.php?id=${vendor}`), PREFIX)).toBe(true);
    expect(mentions(await asLimitedA.page(`/vendor.php?id=${vendor}`), 'id="vendorPaperwork"')).toBe(false);
    expect(succeeded(await open(asLimitedA, { f: first }))).toBe(false);
    dbQuery("UPDATE s3files SET s3files_shareKey = 'e2e-share-key' WHERE s3files_id = ?", [first]);
    expect(succeeded(await open(asLimitedA, { f: first, key: "e2e-share-key" }))).toBe(false);
    expect((await (await anyone.post("/api/file/index.php", { form: { f: first, key: "e2e-share-key" } })).json()).result).toBe(false);
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},VENDORS:VIEW,VENDORS:PAPERWORK:VIEW`, a.positions.limited]);
    expect(succeeded(await open(asLimitedA, { f: first })), "control: with the permission").toBe(true);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
    await anyone.dispose();
  }

  // The endpoints for other files leave it alone
  const row = () => dbQuery("SELECT s3files_name, s3files_shareKey, s3files_meta_deleteOn FROM s3files WHERE s3files_id = ?", [first])[0];
  const before = row();
  await asA.api("/api/file/share.php", { s3files_id: first });
  await asA.api("/api/file/rename.php", { s3files_id: first, s3files_name: "Renamed" });
  await asA.api("/api/file/delete.php", { s3files_id: first });
  expect(row()).toEqual(before);

  // Another file takes its place, and deleting the record deletes that too
  expect(succeeded(await send({ vendorPaperwork_id: id }, file("new.pdf", "%PDF second")))).toBe(true);
  const second = stored();
  expect(second).not.toBe(first);
  expect(succeeded(await open(asA, { f: first }))).toBe(false);
  await ok(asA, "vendors/paperwork/delete", { vendorPaperwork_id: id });
  expect(succeeded(await open(asA, { f: second }))).toBe(false);
});

test("a vendor can be linked to one team member, who can be linked to one vendor", async ({ asA, tenants: { a, b } }) => {
  const user = a.users.limited.id;
  expect(succeeded(await asA.api("/api/vendors/payee.php", { users_userid: b.users.full.id })), "another business's user").toBe(false);
  const [vendor, other] = [await newVendor(asA, "freelancer", { vendors_terms: "Net 15", vendors_address: "2 Loft Street" }), await newVendor(asA, "other")];
  expect(await ok(asA, "vendors/payee", { users_userid: user })).toEqual({ vendor: null, user: null, paperwork: [] });
  const order = (await ok(asA, "purchaseOrders/new", { purchaseOrders_type: "labor", purchaseOrders_payeeUser: user, lines: JSON.stringify([{ quantity: "1", description: "Work", rate: "1" }]) })).purchaseOrders_id;
  const payeeOf = () => dbQuery("SELECT vendors_id, purchaseOrders_payeeUser, purchaseOrders_payeeName, purchaseOrders_payeeAddress, purchaseOrders_terms FROM purchaseOrders WHERE purchaseOrders_id = ?", [order])[0];
  const snapshotOfPayee = payeeOf();

  await ok(asA, "vendors/linkUser", { vendors_id: vendor, users_userid: user });
  expect((await asA.api("/api/vendors/linkUser.php", { vendors_id: other, users_userid: user })).json).toMatchObject({ result: false, error: { code: "ALREADY-LINKED", vendors_id: vendor } });
  expect(await ok(asA, "vendors/payee", { users_userid: user })).toMatchObject({ vendor: { vendors_id: vendor, vendors_terms: "Net 15" }, user: { users_userid: user } });
  expect((await asA.page(`/vendor.php?id=${vendor}`)).body).toContain(`/user.php?id=${user}"`);
  expect((await asA.page(`/user.php?id=${user}`)).body).toMatch(new RegExp(`Paid via vendor[^\\n]*/vendor\\.php\\?id=${vendor}"`));

  // An archived vendor isn't one to pay, and a deleted one no longer holds on to them
  await ok(asA, "vendors/archive", { vendors_id: vendor });
  expect((await ok(asA, "vendors/payee", { users_userid: user })).vendor).toBeNull();
  dbQuery("UPDATE vendors SET vendors_deleted = 1 WHERE vendors_id = ?", [vendor]);
  await ok(asA, "vendors/linkUser", { vendors_id: other, users_userid: user });
  expect([vendorRow(vendor).users_userid, vendorRow(other).users_userid]).toEqual([null, user]);

  // Neither linking nor unlinking changes a purchase order there is
  await ok(asA, "vendors/linkUser", { vendors_id: other, users_userid: "" });
  expect(vendorRow(other).users_userid).toBeNull();
  expect(succeeded(await asA.api("/api/vendors/linkUser.php", { vendors_id: other, users_userid: "" }))).toBe(false);
  expect(payeeOf()).toEqual(snapshotOfPayee);
});

test("the pages: mark a carrier and choose it, turn on paperwork and add some, and pay a team member as their vendor", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.setViewportSize({ width: 1400, height: 900 });
  const shot = (name: string) => (process.env.E2E_SCREENSHOTS ? page.screenshot({ path: path.join(process.env.E2E_SCREENSHOTS, `${name}.png`), animations: "disabled" }) : undefined);
  const vendor = await newVendor(asA, "page", { vendors_terms: "Net 15", vendors_contactName: "Sam", vendors_email: "sam@example.com" });
  const name = vendorRow(vendor).vendors_name as string;
  const after = (action: Promise<void>) => Promise.all([page.waitForEvent("load"), action]);

  // Settings
  await page.goto("/instances/configuration/invoices.php#purchaseOrder");
  await expect(page.locator("#vendorPaperworkRequired")).toBeHidden();
  await page.locator("#vendorPaperworkOn").check();
  await page.locator("#vendorPaperworkRequired_w9").check();
  await page.locator("#vendorPaperworkRequired_insurance").check();
  await after(page.locator("#documentsSave").click());
  const settings = () => JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json ?? "{}");
  await expect.poll(settings).toMatchObject({ vendorPaperwork: true, vendorPaperworkRequired: ["w9", "insurance"] });

  // The vendor's page
  await page.goto(`/vendor.php?id=${vendor}`);
  await page.locator(".vendorEditButton").click();
  await page.locator("#vendorIsCarrier").check();
  await after(page.locator("#vendorSave").click());
  await expect(page.locator("#vendorDetails .badge", { hasText: "Carrier" })).toBeVisible();
  await page.locator("#vendorPaperwork .paperworkEditButton").click();
  await page.locator("#vendorPaperwork_type").selectOption("insurance");
  await page.locator("#vendorPaperwork_expires").fill(day(12));
  await page.locator("#paperworkFile").setInputFiles({ name: "certificate.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF certificate") });
  await after(page.locator("#paperworkSave").click());
  await expect(page.locator("#vendorPaperworkWarnings")).toContainText("Insurance expires in 12 days");
  await expect(page.locator("#vendorPaperworkWarnings")).toContainText("W-9 missing");
  await expect(page.locator('#vendorPaperwork a[title="Open the file"]')).toBeVisible();
  await page.locator("#vendorUserButton").click();
  await page.locator("#vendorUserModal .select2-selection").click();
  const person = dbQuery<{ name: string }>("SELECT CONCAT(users_name1, ' ', users_name2) name FROM users WHERE users_userid = ?", [a.users.limited.id])[0].name;
  await page.locator(".select2-container--open .select2-search__field").fill(person);
  await page.locator(".select2-results__option", { hasText: person }).first().click();
  await after(page.locator("#vendorUserLink").click());
  await expect(page.locator("#vendorUser")).toContainText(person);
  await shot("vendor-page");
  await page.locator("#vendorPaperwork .paperworkEditButton[data-record]").click();
  await expect(page.locator("#vendorPaperwork_expires")).toHaveValue(day(12));
  await expect(page.locator("#paperworkReplaces")).toBeVisible();
  await page.waitForTimeout(process.env.E2E_SCREENSHOTS ? 500 : 0); // The dialog fades in
  await shot("paperwork-dialog");

  // The list's actions fit the page
  await page.goto(`/vendors.php?q=${encodeURIComponent(name)}`);
  const more = page.locator(`tr[data-vendor-id="${vendor}"]`).getByRole("button", { name: "More" });
  expect((await more.boundingBox())!.x + (await more.boundingBox())!.width).toBeLessThanOrEqual(1400);
  await more.click();
  await expect(page.locator(".vendorArchiveButton:visible")).toBeVisible();

  // A purchase order for the team member can be switched to the vendor, and back
  await page.goto("/purchaseOrder.php");
  await page.locator("#poPayeeKind").selectOption("user");
  await page.locator('.poPayee[data-kind="user"] .select2-selection').click();
  await page.locator(".select2-container--open .select2-search__field").fill(person);
  await page.locator(".select2-results__option", { hasText: person }).first().click();
  await expect(page.locator("#poPayeeSwitch")).toHaveText(`Use vendor record ${name}`);
  await page.locator("#poPayeeSwitch").click();
  await expect(page.locator("#poPayeeKind")).toHaveValue("vendor");
  await expect(page.locator("#poVendor")).toHaveValue(String(vendor));
  await expect(page.locator('.poPayee[data-kind="vendor"] .select2-selection')).toContainText(name);
  await expect(page.locator("#purchaseOrders_terms")).toHaveValue("Net 15");
  await expect(page.locator("#poPayeeSwitch")).toHaveText(`Use team member ${person} instead`);
  await expect(page.locator("#poPayeePaperwork")).toHaveText(/W-9 missing$/);
  await shot("purchase-order");

  // The carrier, on a project whose type uses clients
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-07-02 09:00:00", end: "2037-07-02 18:00:00" });
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = (SELECT projectsTypes_id FROM projects WHERE projects_id = ?)", [project]);
  await page.goto(`/project/?id=${project}`);
  await after(page.locator("#editProjectCarrier").selectOption(`vendor-${vendor}`).then(() => undefined));
  await expect(page.locator("#editProjectCarrier option:checked")).toHaveText(name);
  expect(dbQuery("SELECT carrierVendors_id v FROM projects WHERE projects_id = ?", [project])).toEqual([{ v: vendor }]);
  if (process.env.E2E_SCREENSHOTS) {
    await page.locator("#editProjectCarrier").evaluate((select: HTMLSelectElement) => { select.size = 6; select.scrollIntoView({ block: "center" }); });
    await shot("carrier");
  }
});
