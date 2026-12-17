import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, type Session, type Tenant, test } from "../tenants";

/**
 * Which contact details a quote, invoice or delivery note prints at the top: the client's (each party printed - bill-to,
 * ship-to and carrier) address, email, phone and website, and the business's own, each chosen on its own. They used to
 * be one "Addresses" option, so saved defaults and links that still say `addresses` keep doing what they did.
 */

const CLIENT_OPTIONS = ["clientAddress", "clientEmail", "clientPhone", "clientWebsite"] as const;
const OUR_OPTIONS = ["ourAddress", "ourEmail", "ourPhone", "ourWebsite"] as const;
const OPTIONS = [...CLIENT_OPTIONS, ...OUR_OPTIONS];
type Option = (typeof OPTIONS)[number];

/** The PDF is built in the browser from a script, where Twig's JS escaping writes spaces and the like as " " */
function jsEscaped(text: string) {
  return text.replace(/[^A-Za-z0-9,._]/g, (c) => `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`);
}

async function ok(response: Promise<{ json: any }>, what: string) {
  expect((await response).json, what).toMatchObject({ result: true });
}

/** A client with all four details, named by `role`, and the line each option prints for it */
async function newClient(session: Session, t: Tenant, role: string) {
  const stamp = Date.now();
  const details = { address: `AddrOpt ${role} street ${stamp}`, email: `addropt-${role}-${stamp}@example.com`, phone: `0${stamp} ${role}`, website: `${role}-${stamp}.example.com` };
  const created = await session.api("/api/clients/new.php", { instances_id: t.instanceId, clients_name: `AddrOpt ${role} ${stamp}` });
  expect(created.json, `creating the ${role} client`).toMatchObject({ result: true });
  const id = created.json.response.clients_id as number;
  dbQuery("UPDATE clients SET clients_address = ?, clients_email = ?, clients_phone = ?, clients_website = ?, clients_isCarrier = ? WHERE clients_id = ?",
    [details.address, details.email, details.phone, details.website, role == "carrier" ? 1 : 0, id]);
  return { id, name: `AddrOpt ${role} ${stamp}`, lines: { clientAddress: details.address, clientEmail: details.email, clientPhone: details.phone, clientWebsite: details.website } };
}

const ours = (t: Tenant) => ({ ourAddress: `${t.marker} address`, ourEmail: "addropt-ours@example.com", ourPhone: "0800 ADDROPT", ourWebsite: "addropt-ours.example.com" });

let projectTypeClients: number;
test.beforeEach(({ tenants: { a } }) => {
  projectTypeClients = dbQuery<{ c: number }>("SELECT projectsTypes_config_client c FROM projectsTypes WHERE projectsTypes_id = ?", [a.projectTypeId])[0].c;
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
  dbQuery("UPDATE instances SET instances_email = ?, instances_phone = ?, instances_website = ? WHERE instances_id = ?", [ours(a).ourEmail, ours(a).ourPhone, ours(a).ourWebsite, a.instanceId]);
});
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = ? WHERE projectsTypes_id = ?", [projectTypeClients, a.projectTypeId]);
  dbQuery("UPDATE instances SET instances_email = 'e2e-tenant-a@example.com', instances_phone = NULL, instances_website = NULL, instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
  dbQuery("UPDATE userInstances SET userInstances_documentDefaults = NULL WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [a.instanceId]);
  dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE 'AddrOpt %'");
});

/** A project billed to one client, shipped to another and carried by a third */
async function project(session: Session, t: Tenant) {
  const billTo = await newClient(session, t, "billto");
  const shipTo = await newClient(session, t, "shipto");
  const carrier = await newClient(session, t, "carrier");
  const id = await newProject(session, t, t.users.full.id, { start: "2037-08-01 09:00:00", end: "2037-08-01 18:00:00" });
  dbQuery("UPDATE projects SET clients_id = ?, shipToClients_id = ?, carrierClients_id = ? WHERE projects_id = ?", [billTo.id, shipTo.id, carrier.id, id]);
  return { id, billTo, shipTo, carrier };
}

async function document(session: Session, projectId: number, type: "invoice" | "quote" | "deliveryNote", options: string[]) {
  const query = options.map((option) => `&${option}=on`).join("");
  const page = await session.page(`/project/projectInvoice.php?id=${projectId}&type=${type}${query}`);
  expect(page.status, `opening the ${type}`).toBe(200);
  return page.body;
}

/** Which of the lines each option prints are in the document */
function printed(body: string, lines: Partial<Record<Option, string>>) {
  return Object.fromEntries(Object.entries(lines).map(([option, line]) => [option, body.includes(`"${jsEscaped(line!)}"`)]));
}
const all = (lines: Partial<Record<Option, string>>, on: boolean) => Object.fromEntries(Object.keys(lines).map((option) => [option, on]));

test("each contact detail on a document has its own option", async ({ asA, tenants: { a } }) => {
  const p = await project(asA, a);
  const lines = { ...p.billTo.lines, ...ours(a) };

  const everything = await document(asA, p.id, "invoice", OPTIONS);
  expect(printed(everything, lines)).toEqual(all(lines, true));
  expect(everything).toContain(jsEscaped(p.billTo.name));

  for (const option of OPTIONS) {
    const body = await document(asA, p.id, "invoice", OPTIONS.filter((o) => o != option));
    expect(printed(body, lines), `with only ${option} off`).toEqual({ ...all(lines, true), [option]: false });
    // The names print whatever is ticked
    expect(body).toContain(jsEscaped(p.billTo.name));
    expect(body).toContain(jsEscaped(`${a.marker} Ltd`));
  }

  const nothing = await document(asA, p.id, "quote", []);
  expect(printed(nothing, lines)).toEqual(all(lines, false));
  expect(nothing).toContain(jsEscaped(p.billTo.name));
});

test("a ship-to and a carrier follow the client options", async ({ asA, tenants: { a } }) => {
  const p = await project(asA, a);
  const shipTo = p.shipTo.lines;
  const carrier = p.carrier.lines;

  const everything = await document(asA, p.id, "deliveryNote", OPTIONS);
  expect(printed(everything, shipTo)).toEqual(all(shipTo, true));
  expect(printed(everything, carrier)).toEqual(all(carrier, true));

  for (const option of CLIENT_OPTIONS) {
    const body = await document(asA, p.id, "deliveryNote", OPTIONS.filter((o) => o != option));
    expect(printed(body, shipTo), `ship-to with only ${option} off`).toEqual({ ...all(shipTo, true), [option]: false });
    expect(printed(body, carrier), `carrier with only ${option} off`).toEqual({ ...all(carrier, true), [option]: false });
  }
  // Our own details don't change the client's
  const noOurs = await document(asA, p.id, "deliveryNote", [...CLIENT_OPTIONS]);
  expect(printed(noOurs, shipTo)).toEqual(all(shipTo, true));
  expect(printed(noOurs, ours(a))).toEqual(all(ours(a), false));
});

test("an old link that asks for addresses prints them all, and one that doesn't prints none", async ({ asA, tenants: { a } }) => {
  const p = await project(asA, a);
  const lines = { ...p.billTo.lines, ...ours(a) };
  expect(printed(await document(asA, p.id, "invoice", ["addresses"]), lines)).toEqual(all(lines, true));
  expect(printed(await document(asA, p.id, "invoice", ["venue"]), lines)).toEqual(all(lines, false));
  const delivery = await document(asA, p.id, "deliveryNote", ["addresses"]);
  expect(printed(delivery, p.shipTo.lines)).toEqual(all(p.shipTo.lines, true));
  expect(printed(delivery, p.carrier.lines)).toEqual(all(p.carrier.lines, true));
});

test("the generate form has the eight options, and starts with the business's and the user's saved defaults", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const box = (name: string) => page.locator(`#pdfGenerateModal input[type="checkbox"][name="${name}"]`);
  const ticks = async () => Object.fromEntries(await Promise.all(OPTIONS.map(async (o) => [o, await box(o).isChecked({ timeout: 5000 })])));
  const open = async (type: "Quote" | "Invoice" | "Delivery Note") => {
    await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
    await page.locator('.nav-link[href="#file-view"]').click();
    await page.getByRole("button", { name: `Create ${type}`, exact: true }).click();
    await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${type}`);
  };
  const everything = Object.fromEntries(OPTIONS.map((o) => [o, true]));

  await open("Invoice");
  expect(await ticks()).toEqual(everything);
  await expect(box("addresses")).toHaveCount(0);

  // The business's defaults, then a user's own on top
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { defaultsType: "invoice", defaults: { clientEmail: "false", ourPhone: "false" } }), "business defaults");
  await ok(asA.api("/api/projects/documentDefaults.php", { defaultsType: "invoice", defaults: { ourWebsite: "false", clientEmail: "true" } }), "my defaults");
  await open("Invoice");
  expect(await ticks()).toEqual({ ...everything, ourPhone: false, ourWebsite: false });

  // Saving from the form saves them, and the preview asks for what is ticked
  await box("clientPhone").uncheck();
  await expect(page.locator("#pdfPreviewFrame")).toHaveAttribute("src", /clientAddress=on/);
  await page.locator("#pdfSaveMyDefaults").click();
  await expect(page.locator("#pdfSaveMyDefaults")).toHaveText("Saved as my default");
  await open("Invoice");
  expect(await ticks()).toEqual({ ...everything, ourPhone: false, ourWebsite: false, clientPhone: false });
  await open("Quote");
  expect(await ticks()).toEqual(everything);
});

test("defaults saved before the options were split keep their choice for all eight", async ({ page, asA, tenants: { a, password } }) => {
  // The business turned addresses off for quotes, and this user turned them back on for theirs
  dbQuery("UPDATE instances SET instances_config_documents = ? WHERE instances_id = ?", [JSON.stringify({ defaults: { quote: { addresses: false, venue: false }, invoice: { addresses: false } } }), a.instanceId]);
  dbQuery("UPDATE userInstances SET userInstances_documentDefaults = ? WHERE users_userid = ? AND instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)",
    [JSON.stringify({ invoice: { addresses: true } }), a.users.full.id, a.instanceId]);

  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const box = (name: string) => page.locator(`#pdfGenerateModal input[type="checkbox"][name="${name}"]`);
  const ticks = async () => Object.fromEntries(await Promise.all(OPTIONS.map(async (o) => [o, await box(o).isChecked({ timeout: 5000 })])));
  const open = async (type: "Quote" | "Invoice") => {
    await page.goto(`/project/?id=${a.projectId}`, { waitUntil: "domcontentloaded" });
    await page.locator('.nav-link[href="#file-view"]').click();
    await page.getByRole("button", { name: `Create ${type}`, exact: true }).click();
    await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${type}`);
  };
  await open("Quote");
  expect(await ticks()).toEqual(Object.fromEntries(OPTIONS.map((o) => [o, false])));
  await expect(box("venue")).not.toBeChecked();
  await open("Invoice");
  expect(await ticks()).toEqual(Object.fromEntries(OPTIONS.map((o) => [o, true])));

  // Saving something else keeps the choice, now stored as the eight
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { defaultsType: "quote", defaults: { comments: "true" } }), "business defaults");
  const stored = JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json);
  expect(stored.defaults.quote).toEqual({ venue: false, comments: true, ...Object.fromEntries(OPTIONS.map((o) => [o, false])) });
  expect(stored.defaults.invoice).toEqual(Object.fromEntries(OPTIONS.map((o) => [o, false])));
  await ok(asA.api("/api/projects/documentDefaults.php", { defaultsType: "quote", defaults: { ourEmail: "true" } }), "my defaults");
  const mine = JSON.parse(dbQuery<{ json: string }>("SELECT userInstances_documentDefaults json FROM userInstances WHERE users_userid = ? AND instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [a.users.full.id, a.instanceId])[0].json);
  expect(mine.invoice).toEqual(Object.fromEntries(OPTIONS.map((o) => [o, true])));
  expect(mine.quote).toEqual({ ourEmail: true });
});
