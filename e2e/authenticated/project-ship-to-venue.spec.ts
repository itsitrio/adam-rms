import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * "Deliver to the venue, on behalf of a client". A project can deliver to its venue's address; its ship-to client (or,
 * without one, its client) becomes who the delivery is on behalf of. The owner's example: Acorn Media (the business)
 * rents gear to Barkline (the client, billed), delivered to the Hyatt Regency O'Hare (the venue) on behalf of MFF,
 * with Barkline as the carrier.
 */

const PREFIX = "ShipVenue";
const ALL_OPTIONS = ["clientAddress", "clientWebsite", "clientEmail", "clientPhone"];

test.beforeEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
  dbQuery(`UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE '${PREFIX} %'`);
  dbQuery(`UPDATE locations SET locations_deleted = 1 WHERE locations_name LIKE '${PREFIX} %'`);
});

const stamp = () => `${Date.now()}${Math.floor(Math.random() * 1000)}`;

type Client = { id: number; name: string; address: string; website: string; email: string; phone: string };
/** A client of business A with all its contact details filled in */
async function newClient(asA: Session, a: Tenant, label: string, carrier = false): Promise<Client> {
  const s = stamp();
  const name = `${PREFIX} ${label} ${s}`;
  const created = await asA.api("/api/clients/new.php", { instances_id: a.instanceId, clients_name: name });
  expect(created.json, `creating ${name}`).toMatchObject({ result: true });
  const client = { id: created.json.response.clients_id as number, name, address: `${label} House\n${s} Road`, website: `${label.toLowerCase()}-${s}.example.com`, email: `${label.toLowerCase()}-${s}@example.com`, phone: `0${s.slice(-9)}` };
  dbQuery("UPDATE clients SET clients_address = ?, clients_website = ?, clients_email = ?, clients_phone = ?, clients_isCarrier = ? WHERE clients_id = ?",
    [client.address, client.website, client.email, client.phone, carrier ? 1 : 0, client.id]);
  return client;
}

type Venue = { id: number; name: string; address: string | null };
/** A location of business A, optionally inside another one */
function newVenue(a: Tenant, label: string, address: string | null, subOf: number | null = null): Venue {
  const name = `${PREFIX} ${label} ${stamp()}`;
  dbQuery("INSERT INTO locations (locations_name, instances_id, locations_address, locations_subOf) VALUES (?, ?, ?, ?)", [name, a.instanceId, address, subOf]);
  return { id: dbQuery<{ id: number }>("SELECT MAX(locations_id) id FROM locations WHERE locations_name = ?", [name])[0].id, name, address };
}

/** A project of business A, of a project type of its own (venues and clients on unless asked otherwise) */
async function newVenueProject(asA: Session, a: Tenant, { venues = 1, clients = 1 } = {}) {
  const typeName = `${PREFIX} type ${stamp()}`;
  dbQuery("INSERT INTO projectsTypes (projectsTypes_name, instances_id, projectsTypes_config_venue, projectsTypes_config_client) VALUES (?, ?, ?, ?)", [typeName, a.instanceId, venues, clients]);
  const typeId = dbQuery<{ id: number }>("SELECT projectsTypes_id id FROM projectsTypes WHERE projectsTypes_name = ?", [typeName])[0].id;
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-09-01 09:00:00", end: "2037-09-01 18:00:00" });
  dbQuery("UPDATE projects SET projectsTypes_id = ? WHERE projects_id = ?", [typeId, project]);
  return { project, typeId };
}

const flag = (project: number) => dbQuery<{ f: number }>("SELECT projects_shipToVenue f FROM projects WHERE projects_id = ?", [project])[0].f;

/** What the top left of a document prints - the bill-to, ship-to and carrier blocks - line by line */
async function parties(session: Session, project: number, type: "invoice" | "quote" | "deliveryNote", options = ALL_OPTIONS) {
  const page = await session.page(`/project/projectInvoice.php?id=${project}&type=${type}${options.map((o) => `&${o}=on`).join("")}`);
  expect(page.status, `opening the ${type}`).toBe(200);
  const start = page.body.indexOf("stack: [", page.body.indexOf("content: ["));
  const end = page.body.indexOf('width: "50%"', start);
  expect(start, "the parties block").toBeGreaterThan(-1);
  return [...page.body.slice(start, end).matchAll(/"(?:[^"\\]|\\.)*"/g)].map((m) => JSON.parse(m[0]) as string);
}
/** The lines a client prints with every contact option ticked */
const clientLines = (c: Client) => [c.name, c.address, " ", c.website, c.email, c.phone];

test("the owner's example: delivered to the venue on behalf of MFF, carried by Barkline, billed to Barkline", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Record<string, string | number>) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const barkline = await newClient(asA, a, "Barkline", true);
  const mff = await newClient(asA, a, "MFF");
  const hyatt = newVenue(a, "Hyatt Regency O'Hare", "9300 Bryn Mawr Avenue\nRosemont, IL 60018");
  const { project } = await newVenueProject(asA, a);
  expect((await api("/api/projects/changeClient.php", { projects_id: project, clients_id: barkline.id })).json).toMatchObject({ result: true });
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: hyatt.id })).json).toMatchObject({ result: true });
  expect((await api("/api/projects/changeShipping.php", { projects_id: project, shipToClients_id: mff.id, carrierClients_id: barkline.id, projects_shipToVenue: "1" })).json).toMatchObject({ result: true });
  expect(flag(project)).toBe(1);

  // The delivery note ships to the venue on MFF's behalf, with MFF's contact details, and Barkline carries it
  expect(await parties(asA, project, "deliveryNote")).toEqual([
    "Ship to", hyatt.name, `On behalf of ${mff.name}`, hyatt.address, " ", mff.website, mff.email, mff.phone, " ",
    "Carrier", ...clientLines(barkline),
  ]);
  // With no contact options ticked, the names and the on-behalf-of line still print
  expect(await parties(asA, project, "deliveryNote", [])).toEqual(["Ship to", hyatt.name, `On behalf of ${mff.name}`, " ", "Carrier", barkline.name]);
  // The invoice is still billed to Barkline
  expect(await parties(asA, project, "invoice")).toEqual(clientLines(barkline));
});

test("without a separate ship-to client the delivery is on behalf of the project's client, also when bill-to is printed too", async ({ asA, tenants: { a } }) => {
  const client = await newClient(asA, a, "Client");
  const venue = newVenue(a, "Hall", "1 Hall Street");
  const { project } = await newVenueProject(asA, a);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ? WHERE projects_id = ?", [client.id, venue.id, project]);

  // Today: a delivery note ships to the client; an invoice that prints bill-to and ship-to prints only bill-to, as ship-to would repeat it
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { instances_id: a.instanceId, parties_invoice: "billTo,shipTo" })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual(clientLines(client));
  expect(await parties(asA, project, "invoice")).toEqual(clientLines(client));

  expect((await asA.api("/api/projects/changeShipping.php", { instances_id: a.instanceId, projects_id: project, projects_shipToVenue: "1" })).json).toMatchObject({ result: true });
  const venueLines = [venue.name, `On behalf of ${client.name}`, venue.address, " ", client.website, client.email, client.phone];
  expect(await parties(asA, project, "deliveryNote")).toEqual(venueLines);
  expect(await parties(asA, project, "invoice")).toEqual([...clientLines(client), " ", "Ship to", ...venueLines]); // the bill-to is never labelled
});

test("with no venue a document prints what it does today, and the venue's details once one is chosen or changed", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Record<string, string | number>) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const client = await newClient(asA, a, "Client");
  const shipTo = await newClient(asA, a, "Warehouse");
  const { project } = await newVenueProject(asA, a);
  dbQuery("UPDATE projects SET clients_id = ?, shipToClients_id = ? WHERE projects_id = ?", [client.id, shipTo.id, project]);
  const today = { delivery: await parties(asA, project, "deliveryNote"), invoice: await parties(asA, project, "invoice") };
  expect(today.delivery).toEqual(clientLines(shipTo));

  // Switched on with no venue: nothing changes, and nothing errors
  expect((await api("/api/projects/changeShipping.php", { projects_id: project, projects_shipToVenue: "1" })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual(today.delivery);
  expect(await parties(asA, project, "invoice")).toEqual(today.invoice);

  // A venue chosen later is used, and it follows the venue when it changes
  const first = newVenue(a, "First venue", "1 First Street");
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: first.id })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual([first.name, `On behalf of ${shipTo.name}`, first.address, " ", shipTo.website, shipTo.email, shipTo.phone]);
  const second = newVenue(a, "Second venue", "2 Second Street");
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: second.id })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual([second.name, `On behalf of ${shipTo.name}`, second.address, " ", shipTo.website, shipTo.email, shipTo.phone]);

  // A room inside a venue, with no address of its own, prints as the venue box shows it: its own address only, so none
  const room = newVenue(a, "Ballroom", null, second.id);
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: room.id })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual([room.name, `On behalf of ${shipTo.name}`, shipTo.website, shipTo.email, shipTo.phone]);
  expect(await parties(asA, project, "deliveryNote", ["clientAddress"])).toEqual([room.name, `On behalf of ${shipTo.name}`]);

  // Removing the venue goes back to today's output, keeping the setting; so does switching it off with a venue chosen
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: "" })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual(today.delivery);
  expect(flag(project)).toBe(1);
  expect((await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: first.id })).json).toMatchObject({ result: true });
  expect((await api("/api/projects/changeShipping.php", { projects_id: project, projects_shipToVenue: "0" })).json).toMatchObject({ result: true });
  expect(await parties(asA, project, "deliveryNote")).toEqual(today.delivery);
  expect(await parties(asA, project, "invoice")).toEqual(today.invoice);
});

test("a project type without venues ignores the setting and doesn't offer it", async ({ asA, tenants: { a } }) => {
  const client = await newClient(asA, a, "Client");
  const venue = newVenue(a, "Unused venue", "3 Unused Street");
  const { project, typeId } = await newVenueProject(asA, a, { venues: 0 });
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ?, projects_shipToVenue = 1 WHERE projects_id = ?", [client.id, venue.id, project]);
  expect(await parties(asA, project, "deliveryNote")).toEqual(clientLines(client));
  expect((await asA.page(`/project/?id=${project}`)).body).not.toContain('id="editProjectShipToVenue"');

  // With venues on, the switch is there
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_venue = 1 WHERE projectsTypes_id = ?", [typeId]);
  expect((await asA.page(`/project/?id=${project}`)).body).toContain('id="editProjectShipToVenue"');
  // With clients off there's no project's client to deliver on behalf of, so that line is left out
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 0 WHERE projectsTypes_id = ?", [typeId]);
  expect(await parties(asA, project, "deliveryNote", ["clientAddress"])).toEqual([venue.name, venue.address]);
});

test("the setting is changed through changeShipping, on its own, by those who may and only in their business", async ({ asA, asLimitedA, playwright, tenants: { a, b, password } }) => {
  const change = (session: Session, project: number, value: string) => session.api("/api/projects/changeShipping.php", { instances_id: a.instanceId, projects_id: project, projects_shipToVenue: value });
  const shipTo = await newClient(asA, a, "Warehouse");
  const carrier = await newClient(asA, a, "Couriers", true);
  const { project } = await newVenueProject(asA, a);
  dbQuery("UPDATE projects SET shipToClients_id = ?, carrierClients_id = ?, projects_trackingReference = 'WB-VENUE' WHERE projects_id = ?", [shipTo.id, carrier.id, project]);
  const row = () => dbQuery("SELECT shipToClients_id shipTo, carrierClients_id carrier, projects_trackingReference tracking, projects_shipToVenue venue FROM projects WHERE projects_id = ?", [project])[0];
  expect(row()).toEqual({ shipTo: shipTo.id, carrier: carrier.id, tracking: "WB-VENUE", venue: 0 });

  // Only "1" and "0" are accepted
  for (const bad of ["", "2", "yes", "true", "1 "]) {
    expect((await change(asA, project, bad)).json, `"${bad}"`).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
  expect(row().venue).toBe(0);

  // On its own it changes nothing else, and it's in the project's history
  expect((await change(asA, project, "1")).json).toMatchObject({ result: true });
  expect(row()).toEqual({ shipTo: shipTo.id, carrier: carrier.id, tracking: "WB-VENUE", venue: 1 });
  expect((await change(asA, project, "0")).json).toMatchObject({ result: true });
  expect(row()).toEqual({ shipTo: shipTo.id, carrier: carrier.id, tracking: "WB-VENUE", venue: 0 });
  expect(dbQuery("SELECT auditLog_actionData d FROM auditLog WHERE projects_id = ? AND auditLog_actionType = 'CHANGE-SHIPPING' ORDER BY auditLog_id", [project]))
    .toEqual([{ d: "Set the ship-to to the venue" }, { d: "Stopped shipping to the venue" }]);

  // Someone without PROJECTS:EDIT:CLIENT can't, and nor can another business
  expect((await change(asLimitedA, project, "1")).json?.result).not.toBe(true);
  expect(row().venue).toBe(0);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const asB = await newSession(request, b.users.full.email, password);
    const refused = await asB.api("/api/projects/changeShipping.php", { instances_id: b.instanceId, projects_id: project, projects_shipToVenue: "1" });
    expect(refused.json?.result).not.toBe(true);
    expect(row().venue).toBe(0);
  } finally { await request.dispose(); }
});

test("a venue's or client's name and address with markup or quotes print as text", async ({ asA, tenants: { a } }) => {
  const client = await newClient(asA, a, "Client");
  const nasty = `<script>alert("x")</script> & 'quoted' "name"`;
  dbQuery("UPDATE clients SET clients_name = ? WHERE clients_id = ?", [`${PREFIX} ${nasty}`, client.id]);
  const venue = newVenue(a, nasty, `<img src=x onerror=alert(1)>\n"Line" 'two' & </script>`);
  const { project } = await newVenueProject(asA, a);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ?, projects_shipToVenue = 1 WHERE projects_id = ?", [client.id, venue.id, project]);

  const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=deliveryNote&clientAddress=on`);
  expect(page.body).not.toContain("<script>alert");
  expect(page.body).not.toContain("<img src=x");
  expect(await parties(asA, project, "deliveryNote", ["clientAddress"])).toEqual([venue.name, `On behalf of ${PREFIX} ${nasty}`, venue.address]);

  const projectPage = (await asA.page(`/project/?id=${project}`)).body;
  expect(projectPage).not.toContain("<script>alert");
  expect(projectPage).not.toContain("<img src=x");
});

test("the project page switches it on and off, and shows what documents will print", async ({ page, asA, asLimitedA, tenants: { a, password } }) => {
  const client = await newClient(asA, a, "Client");
  const venue = newVenue(a, "Arena", "4 Arena Way\nManchester");
  const { project } = await newVenueProject(asA, a);
  dbQuery("UPDATE projects SET clients_id = ?, locations_id = ? WHERE projects_id = ?", [client.id, venue.id, project]);

  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  const card = page.locator("#projectClientCard");
  await expect(card).toContainText("Ship to (if not the client)");
  await expect(card.locator("#projectShipToVenueDetails")).toHaveCount(0);

  let reloaded = page.waitForEvent("load");
  await card.getByText("Deliver to the venue").click();
  await reloaded;
  expect(flag(project)).toBe(1);
  await expect(card.locator("#editProjectShipToVenue")).toBeChecked();
  await expect(card).toContainText("On behalf of (if not the client)");
  await expect(card).not.toContainText("Ship to (if not the client)");
  const preview = card.locator("#projectShipToVenueDetails");
  await expect(preview).toContainText(venue.name);
  await expect(preview).toContainText(`On behalf of ${client.name}`);
  await expect(preview).toContainText("4 Arena Way");
  await expect(preview).toContainText("Manchester");

  // Someone who can't edit it sees the same, without the controls
  const readOnly = (await asLimitedA.page(`/project/?id=${project}`)).body;
  expect(readOnly).not.toContain('id="editProjectShipToVenue"');
  expect(readOnly).toContain('id="projectShipToVenueDetails"');
  expect(readOnly).toContain(`On behalf of ${client.name}`);

  // With no venue chosen, a hint says documents use the client's address for now
  dbQuery("UPDATE projects SET locations_id = NULL WHERE projects_id = ?", [project]);
  await page.reload();
  await expect(card.locator("#projectShipToVenueDetails")).toHaveCount(0);
  await expect(card).toContainText("Until a venue is chosen, documents use the client's address");
  dbQuery("UPDATE projects SET locations_id = ? WHERE projects_id = ?", [venue.id, project]);
  await page.reload();

  reloaded = page.waitForEvent("load");
  await card.getByText("Deliver to the venue").click();
  await reloaded;
  expect(flag(project)).toBe(0);
  await expect(card.locator("#editProjectShipToVenue")).not.toBeChecked();
  await expect(card).toContainText("Ship to (if not the client)");
  await expect(card.locator("#projectShipToVenueDetails")).toHaveCount(0);
});
