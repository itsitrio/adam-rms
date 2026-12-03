import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, formData, test, type Session } from "../tenants";

/** The clients these tests create are put away afterwards, so the clients page's first page stays the seeded ones */
test.afterEach(() => { dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE 'Bill-to %' OR clients_name LIKE 'Ship-to %' OR clients_name LIKE 'Carrier %' OR clients_name LIKE 'Carrier page %'"); });


/**
 * Bill-to, ship-to and carrier. The project's client is who's billed; it can also have a ship-to client, a carrier
 * (a client marked as one) and a waybill or tracking reference.
 */

const row = (project: number) =>
  dbQuery<{ shipTo: number | null; carrier: number | null; tracking: string | null; client: number | null }>(
    "SELECT shipToClients_id shipTo, carrierClients_id carrier, projects_trackingReference tracking, clients_id client FROM projects WHERE projects_id = ?", [project])[0];

test("a project can have a ship-to client, a carrier and a tracking reference, kept apart from the client billed", async ({ asA, tenants: { a, b } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const newClient = async (name: string) => (await api("/api/clients/new.php", { clients_name: `${name} ${Date.now()}` })).json.response.clients_id as number;
  const billTo = await newClient("Bill-to");
  const shipTo = await newClient("Ship-to");
  const carrier = await newClient("Carrier");
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-06-01 09:00:00", end: "2037-06-01 18:00:00" });
  const change = (params: Parameters<Session["api"]>[1]) => api("/api/projects/changeShipping.php", { projects_id: project, ...params });

  expect(row(project)).toMatchObject({ shipTo: null, carrier: null, tracking: null });
  expect((await api("/api/projects/changeClient.php", { projects_id: project, clients_id: billTo })).json).toMatchObject({ result: true });

  // A ship-to can be any client, but a carrier has to be marked as one
  expect((await change({ shipToClients_id: shipTo })).json).toMatchObject({ result: true });
  expect((await change({ carrierClients_id: carrier })).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  expect((await api("/api/clients/edit.php", { formData: formData({ clients_id: carrier, clients_isCarrier: 1 }) })).json).toMatchObject({ result: true });
  expect((await change({ carrierClients_id: carrier, projects_trackingReference: "  WB-123  " })).json).toMatchObject({ result: true });
  expect(row(project)).toEqual({ shipTo, carrier, tracking: "WB-123", client: billTo });

  // Nothing to change, a long reference, and another business's clients are all refused and change nothing
  expect((await change({})).json).toMatchObject({ result: false });
  expect((await change({ projects_trackingReference: "x".repeat(201) })).json).toMatchObject({ result: false });
  expect((await change({ shipToClients_id: b.clientId })).json).toMatchObject({ result: false });
  expect((await change({ shipToClients_id: 999999999 })).json).toMatchObject({ result: false });
  dbQuery("UPDATE clients SET clients_isCarrier = 1 WHERE clients_id = ?", [b.clientId]);
  try { expect((await change({ carrierClients_id: b.clientId })).json, "another business's carrier").toMatchObject({ result: false }); }
  finally { dbQuery("UPDATE clients SET clients_isCarrier = 0 WHERE clients_id = ?", [b.clientId]); }
  expect(row(project)).toEqual({ shipTo, carrier, tracking: "WB-123", client: billTo });

  // Only the fields sent change, and an empty value clears one
  expect((await change({ shipToClients_id: "" })).json).toMatchObject({ result: true });
  expect(row(project)).toEqual({ shipTo: null, carrier, tracking: "WB-123", client: billTo });
  expect((await change({ carrierClients_id: "", projects_trackingReference: "" })).json).toMatchObject({ result: true });
  expect(row(project)).toEqual({ shipTo: null, carrier: null, tracking: null, client: billTo });
  expect(dbQuery("SELECT COUNT(*) n FROM auditLog WHERE projects_id = ? AND auditLog_actionType = 'CHANGE-SHIPPING'", [project])).toEqual([{ n: 4 }]);
});

test("the project page and the clients page show and edit them", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const name = `Carrier page ${Date.now()}`;
  const carrier = (await asA.api("/api/clients/new.php", { instances_id: a.instanceId, clients_name: name })).json.response.clients_id as number;
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-06-02 09:00:00", end: "2037-06-02 18:00:00" });

  // The project's type has to use clients for the client section to show
  dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = (SELECT projectsTypes_id FROM projects WHERE projects_id = ?)", [project]);

  // Marking a client as a carrier from the clients page
  await page.goto(`/clients.php?q=${encodeURIComponent(name)}`);
  await page.locator(`button[data-target="#clientModal${carrier}"]`).click();
  await page.locator(`#clientIsCarrier${carrier}`).check();
  await page.locator(`.saveClientEdit-button[data-clientid="${carrier}"]`).click();
  await expect.poll(() => dbQuery("SELECT clients_isCarrier c FROM clients WHERE clients_id = ?", [carrier])[0]).toEqual({ c: 1 });

  // Choosing it, and a tracking reference, on the project page - which reloads itself after each change
  await page.goto(`/project/?id=${project}`);
  let reloaded = page.waitForEvent("load");
  await page.locator("#editProjectCarrier").selectOption(String(carrier));
  await reloaded;
  expect(row(project).carrier).toBe(carrier);
  reloaded = page.waitForEvent("load");
  await page.locator("#editProjectTracking").fill("TRACK-9");
  await page.locator("#editProjectTracking").blur();
  await reloaded;
  expect(row(project).tracking).toBe("TRACK-9");
  await expect(page.locator("#editProjectCarrier option:checked")).toHaveText(name);
  await expect(page.locator("#editProjectTracking")).toHaveValue("TRACK-9");
});
