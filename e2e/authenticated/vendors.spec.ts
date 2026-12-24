import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, formData, mentions, seedTenants, succeeded, test, type Params, type Session, type Tenant } from "../tenants";

/**
 * Vendors (vendors.php): who the business buys from. One can be linked to the client that is the same company, made by
 * copying one to the other, and optionally kept in sync with it, when a change to the name, address, phone, email or
 * website of either is written to the other. Nearly all through the API; the last tests open the pages.
 */

const PREFIX = "Vendor spec";
/** The records these tests create are put away afterwards, so the lists' first pages stay the seeded ones */
test.afterEach(() => {
  dbQuery(`UPDATE vendors SET vendors_deleted = 1, clients_id = NULL WHERE vendors_name LIKE '${PREFIX}%'`);
  dbQuery(`UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE '${PREFIX}%'`);
});

const SHARED = ["name", "address", "phone", "email", "website"] as const;
type Shared = Record<(typeof SHARED)[number], string | null>;
let made = 0;
const details = (label: string): Shared => {
  const id = `${Date.now()}${made++}`;
  return { name: `${PREFIX} ${label} ${id}`, address: `${label} House\n${id} Road`, phone: `555-${id}`, email: `${label.toLowerCase()}-${id}@example.com`, website: `https://${id}.example.com` };
};
const as = (kind: "vendors" | "clients", values: Partial<Shared>) => Object.fromEntries(Object.entries(values).map(([key, value]) => [`${kind}_${key}`, value]));

const vendorRow = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM vendors WHERE vendors_id = ?", [id])[0];
const clientRow = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM clients WHERE clients_id = ?", [id])[0];
const shared = (row: Record<string, any>, kind: "vendors" | "clients") => Object.fromEntries(SHARED.map((key) => [key, row[`${kind}_${key}`]]));

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(endpoint, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
const newVendor = async (asA: Session, values: Partial<Shared>, extra: Params = {}) =>
  (await ok(asA, "/api/vendors/new.php", { ...as("vendors", values), ...extra })).vendors_id as number;
async function newClient(asA: Session, values: Shared) {
  const id = (await ok(asA, "/api/clients/new.php", { clients_name: values.name })).clients_id as number;
  await editClient(asA, id, values);
  return id;
}
const editVendor = (asA: Session, id: number, values: Partial<Shared>, extra: Params = {}) => ok(asA, "/api/vendors/edit.php", { vendors_id: id, ...as("vendors", values), ...extra });
const editClient = (asA: Session, id: number, values: Partial<Shared>, extra: Record<string, string | number> = {}) =>
  ok(asA, "/api/clients/edit.php", { formData: formData({ clients_id: id, ...as("clients", values), ...extra }) });

/** Whether the search box in the top bar (search.php) finds a vendor, with a link to its page */
const inGlobalSearch = async (session: Session, name: string, id: number) =>
  mentions(await session.page(`/search.php?term=${encodeURIComponent(name)}`), `/vendor.php?id=${id}" class="stretched-link"`);

/** Gives business A's limited role these permissions on top of its own for the length of `during` */
async function withPermissions(a: Tenant, permissions: string[], during: () => Promise<void>) {
  const before = dbQuery<{ a: string }>("SELECT instancePositions_actions a FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].a;
  dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [[before, ...permissions].join(","), a.positions.limited]);
  try {
    await during();
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [before, a.positions.limited]);
  }
}

test("a vendor can be added, edited, searched for, archived and restored", async ({ asA, tenants: { a } }) => {
  const values = details("Rigging");
  const id = await newVendor(asA, values, { vendors_contactName: "Sam Rigger", vendors_terms: "Net 30", vendors_notes: "Ask for Sam", vendors_deleted: 1, clients_id: a.clientId });
  expect(shared(vendorRow(id), "vendors")).toEqual(values);
  // Only a vendor's own fields can be set
  expect(vendorRow(id)).toMatchObject({ instances_id: a.instanceId, vendors_contactName: "Sam Rigger", vendors_terms: "Net 30", vendors_notes: "Ask for Sam", vendors_deleted: 0, vendors_archived: 0, clients_id: null, vendors_syncWithClient: 0 });

  // Only what's sent changes, and an empty value clears a field
  await editVendor(asA, id, { phone: "" }, { vendors_terms: "Due on receipt" });
  expect(vendorRow(id)).toMatchObject({ vendors_phone: null, vendors_terms: "Due on receipt", vendors_email: values.email });
  for (const refused of [{ vendors_name: "  " }, { vendors_address: "x".repeat(501) }, { vendors_syncWithClient: 1 }, {}]) {
    expect(succeeded(await asA.api("/api/vendors/edit.php", { vendors_id: id, ...refused })), JSON.stringify(refused).slice(0, 50)).toBe(false);
  }
  expect(succeeded(await asA.api("/api/vendors/new.php", { vendors_name: "" }))).toBe(false);

  // What pickers get
  const found = { vendors_id: id, vendors_name: values.name, vendors_terms: "Due on receipt" };
  expect(await ok(asA, "/api/vendors/search.php", { term: values.name })).toEqual([found]);
  expect(await ok(asA, "/api/vendors/search.php", { term: "am rigg", unlinked: 1 })).toEqual([found]);

  const list = (query = "") => asA.page(`/vendors.php?q=${encodeURIComponent(values.name!)}${query}`);
  const row = `data-vendor-id="${id}"`;
  expect(mentions(await list(), row)).toBe(true);
  expect(await inGlobalSearch(asA, values.name!, id)).toBe(true);
  await ok(asA, "/api/vendors/archive.php", { vendors_id: id });
  expect(mentions(await list(), row)).toBe(false);
  expect(await inGlobalSearch(asA, values.name!, id)).toBe(false);
  expect(mentions(await list("&archive=1"), row)).toBe(true);
  expect(mentions(await asA.page(`/vendor.php?id=${id}`), row)).toBe(true);
  expect(await ok(asA, "/api/vendors/search.php", { term: values.name })).toEqual([]);
  await ok(asA, "/api/vendors/unarchive.php", { vendors_id: id });
  expect(mentions(await list(), row)).toBe(true);
});

test("a client copied to a vendor is linked to it, and synced both ways if asked", async ({ asA }) => {
  const values = details("Copied");
  const client = await newClient(asA, values);
  const vendor = (await ok(asA, "/api/vendors/copyFromClient.php", { clients_id: client, vendors_syncWithClient: 1 })).vendors_id as number;
  expect(shared(vendorRow(vendor), "vendors")).toEqual(values);
  expect(vendorRow(vendor)).toMatchObject({ clients_id: client, vendors_syncWithClient: 1 });

  // A client has one vendor
  expect((await asA.api("/api/vendors/copyFromClient.php", { clients_id: client })).json).toMatchObject({ result: false, error: { code: "ALREADY-LINKED", vendors_id: vendor } });

  // Each lists the other
  const clientPage = await asA.page(`/client.php?id=${client}`);
  expect(clientPage.body).toMatch(new RegExp(`href="[^"]*/vendor\\.php\\?id=${vendor}"`));
  expect((await asA.page(`/clients.php?q=${encodeURIComponent(values.name!)}`)).body).toMatch(new RegExp(`href="[^"]*/vendor\\.php\\?id=${vendor}"`));
  expect((await asA.page(`/vendor.php?id=${vendor}`)).body).toMatch(new RegExp(`href="[^"]*/client\\.php\\?id=${client}"`));

  const fromVendor = details("Fromvendor");
  await editVendor(asA, vendor, fromVendor, { vendors_terms: "Net 15", vendors_notes: "Vendor notes", vendors_contactName: "Vendor contact" });
  expect(shared(clientRow(client), "clients")).toEqual(fromVendor);
  expect(clientRow(client).clients_notes).toBeNull();

  await editClient(asA, client, { phone: "555-0100" }, { clients_notes: "Client notes" });
  expect(shared(vendorRow(vendor), "vendors")).toEqual({ ...fromVendor, phone: "555-0100" });
  expect(vendorRow(vendor)).toMatchObject({ vendors_terms: "Net 15", vendors_notes: "Vendor notes", vendors_contactName: "Vendor contact" });

  // Unlinking turns it off
  await ok(asA, "/api/vendors/unlink.php", { vendors_id: vendor });
  expect(vendorRow(vendor)).toMatchObject({ clients_id: null, vendors_syncWithClient: 0 });
  await editVendor(asA, vendor, { phone: "555-0199" });
  expect(clientRow(client).clients_phone).toBe("555-0100");
  expect(succeeded(await asA.api("/api/vendors/unlink.php", { vendors_id: vendor }))).toBe(false);
});

test("a vendor copied to a client is linked to it, and independent unless synced", async ({ asA }) => {
  const values = details("Hired");
  const vendor = await newVendor(asA, values);
  const client = (await ok(asA, "/api/vendors/copyToClient.php", { vendors_id: vendor })).clients_id as number;
  expect(shared(clientRow(client), "clients")).toEqual(values);
  expect(vendorRow(vendor)).toMatchObject({ clients_id: client, vendors_syncWithClient: 0 });
  expect((await asA.api("/api/vendors/copyToClient.php", { vendors_id: vendor })).json).toMatchObject({ result: false, error: { code: "ALREADY-LINKED", clients_id: client } });

  await editVendor(asA, vendor, { phone: "555-0101" });
  await editClient(asA, client, { email: "client@example.com" });
  expect(shared(clientRow(client), "clients")).toEqual({ ...values, email: "client@example.com" });
  expect(shared(vendorRow(vendor), "vendors")).toEqual({ ...values, phone: "555-0101" });
});

test("a linked pair syncs only once it's turned on, when the record being edited wins", async ({ asA }) => {
  const [vendorValues, clientValues] = [details("Supplier"), details("Customer")];
  const vendor = await newVendor(asA, vendorValues);
  const client = await newClient(asA, clientValues);
  await ok(asA, "/api/vendors/link.php", { vendors_id: vendor, clients_id: client });
  // Linking changes neither, and each can have one link
  expect(vendorRow(vendor)).toMatchObject({ clients_id: client, vendors_syncWithClient: 0 });
  expect(shared(vendorRow(vendor), "vendors")).toEqual(vendorValues);
  expect(shared(clientRow(client), "clients")).toEqual(clientValues);
  const another = await newVendor(asA, details("Another"));
  expect(succeeded(await asA.api("/api/vendors/link.php", { vendors_id: another, clients_id: client }))).toBe(false);
  expect(await ok(asA, "/api/vendors/search.php", { term: vendorValues.name, unlinked: 1 })).toEqual([]);

  // Turned on from the client: its details, with what was just changed, overwrite the vendor's
  await editClient(asA, client, { phone: "555-0102" }, { vendors_syncWithClient: 1 });
  expect(shared(vendorRow(vendor), "vendors")).toEqual({ ...clientValues, phone: "555-0102" });
  expect(vendorRow(vendor).vendors_syncWithClient).toBe(1);

  // Turned off from the client, then on from the vendor
  await editClient(asA, client, { phone: "555-0103" }, { vendors_syncWithClient: 0 });
  expect(vendorRow(vendor)).toMatchObject({ vendors_phone: "555-0102", vendors_syncWithClient: 0 });
  await editVendor(asA, vendor, {}, { vendors_syncWithClient: 1 });
  expect(clientRow(client).clients_phone).toBe("555-0102");
});

test("syncing and linking need permission for both sides", async ({ asA, asLimitedA, tenants: { a } }) => {
  const guarded = details("Guarded");
  const vendor = await newVendor(asA, guarded);
  const client = await newClient(asA, details("Guard"));
  // The limited role can view clients. One that can edit vendors can link them, but not sync, which would let it change the client
  await withPermissions(a, ["VENDORS:VIEW", "VENDORS:CREATE", "VENDORS:EDIT"], async () => {
    expect(succeeded(await asLimitedA.api("/api/vendors/copyFromClient.php", { clients_id: client, vendors_syncWithClient: 1 }))).toBe(false);
    expect(succeeded(await asLimitedA.api("/api/vendors/copyToClient.php", { vendors_id: vendor }))).toBe(false);
    expect(await inGlobalSearch(asLimitedA, guarded.name!, vendor)).toBe(true);
    await ok(asLimitedA, "/api/vendors/link.php", { vendors_id: vendor, clients_id: client });
    expect(succeeded(await asLimitedA.api("/api/vendors/edit.php", { vendors_id: vendor, vendors_phone: "555-0104", vendors_syncWithClient: 1 }))).toBe(false);
    expect(vendorRow(vendor)).toMatchObject({ vendors_syncWithClient: 0 });
    expect(vendorRow(vendor).vendors_phone).not.toBe("555-0104");
  });
  await withPermissions(a, ["CLIENTS:EDIT", "CLIENTS:CREATE"], async () => {
    expect(succeeded(await asLimitedA.api("/api/clients/edit.php", { formData: formData({ clients_id: client, vendors_syncWithClient: 1 }) }))).toBe(false);
    expect(succeeded(await asLimitedA.api("/api/vendors/copyToClient.php", { vendors_id: vendor }))).toBe(false);
    expect(succeeded(await asLimitedA.api("/api/vendors/search.php", {}))).toBe(false);
    expect(await inGlobalSearch(asLimitedA, guarded.name!, vendor)).toBe(false);
    // The vendor isn't named on the client's page either
    expect(mentions(await asLimitedA.page(`/client.php?id=${client}`), "clientVendor")).toBe(false);
  });
  expect(vendorRow(vendor)).toMatchObject({ clients_id: client, vendors_syncWithClient: 0 });
  expect(succeeded(await asLimitedA.api("/api/vendors/unlink.php", { vendors_id: vendor }))).toBe(false);
  expect(vendorRow(vendor).clients_id).toBe(client);
});

test("another business's link can't be removed", async ({ asA, tenants: { b } }) => {
  dbQuery("UPDATE vendors SET clients_id = ? WHERE vendors_id = ?", [b.clientId, b.vendorId]);
  try {
    expect(succeeded(await asA.api("/api/vendors/unlink.php", { vendors_id: b.vendorId }))).toBe(false);
    expect(vendorRow(b.vendorId).clients_id).toBe(b.clientId);
  } finally {
    seedTenants();
  }
});

test("the pages: add a vendor, copy it to a client, edit it in sync, then unlink from the client", async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const name = `${PREFIX} <b>page</b> & "co" ${Date.now()}`;

  await page.goto("/vendors.php");
  await page.locator("#newVendorButton").click();
  await page.locator("#vendorForm #vendors_name").fill(name);
  await page.locator("#vendorForm #vendors_terms").fill("Net 45");
  await expect(page.locator("#vendorSync")).toBeHidden();
  await Promise.all([page.waitForEvent("load"), page.locator("#vendorSave").click()]);
  const { vendors_id: id } = dbQuery<{ vendors_id: number }>("SELECT vendors_id FROM vendors WHERE vendors_name = ?", [name])[0];

  await page.goto(`/vendors.php?q=${encodeURIComponent(name)}`);
  const row = page.locator(`tr[data-vendor-id="${id}"]`);
  await expect(row).toContainText("Net 45");
  await row.getByRole("button", { name: "More" }).click();
  await row.locator(".vendorClientLinkButton").click();
  await expect(page.locator("#vendorClientLinkTitle")).toHaveText(`${name} as a client`);
  await expect(page.locator("#vendorClientCopySync")).toBeChecked();
  await Promise.all([page.waitForEvent("load"), page.locator("#vendorClientCopy").click()]);
  const client = vendorRow(id).clients_id as number;
  expect(clientRow(client).clients_name).toBe(name);

  await row.locator(".vendorEditButton").click();
  await expect(page.locator("#vendorSyncWithClient")).toBeChecked();
  await expect(page.locator("#vendorSync")).toContainText(name);
  await page.locator("#vendorForm #vendors_phone").fill("555-0105");
  await Promise.all([page.waitForEvent("load"), page.locator("#vendorSave").click()]);
  expect(clientRow(client).clients_phone).toBe("555-0105");

  // The vendor's own page leads to the client
  await row.getByRole("link", { name }).first().click();
  await page.locator("#vendorClient a").click();
  await expect(page.locator("#clientVendor")).toContainText("details kept in sync");
  await page.locator(".vendorClientLinkButton").click();
  await Promise.all([page.waitForEvent("load"), page.locator("#vendorClientUnlink").click()]);
  await expect(page.locator("#clientVendor")).toHaveCount(0);

  // Link it back from the client, choosing the vendor from the search
  await page.locator(".vendorClientLinkButton").click();
  await page.locator("#vendorClientNotLinked .select2-selection").click();
  await page.locator(".select2-container--open .select2-search__field").fill(name);
  await page.locator(".select2-results__option", { hasText: name }).click();
  await Promise.all([page.waitForEvent("load"), page.locator("#vendorClientLink").click()]);
  expect(vendorRow(id)).toMatchObject({ clients_id: client, vendors_syncWithClient: 0 });

  // The client's edit form has the switch too
  await page.goto(`/clients.php?q=${encodeURIComponent(`${PREFIX} `)}`);
  await page.locator(`[data-target="#clientModal${client}"]`).click();
  await page.locator(`#clientSyncWithVendor${client}`).check();
  await page.locator(`#clientModal${client} [name=clients_phone]`).fill("555-0106");
  await Promise.all([page.waitForEvent("load"), page.locator(`#clientModal${client} .saveClientEdit-button`).click()]);
  expect(vendorRow(id)).toMatchObject({ vendors_phone: "555-0106", vendors_syncWithClient: 1 });
});
