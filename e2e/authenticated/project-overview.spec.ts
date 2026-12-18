import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * The project page opens on an overview of the project (issue 51): a header with its name, status and actions, then
 * cards for the client and delivery, the people, the venue, and the dates and pricing. Under each picker it shows what
 * that choice brings with it - the client's address and contact details, the ship-to's and carrier's, the venue's
 * address - which is what the project's documents print.
 */

/** The clients these tests create are put away afterwards, so the clients page's first page stays the seeded ones */
test.afterEach(() => { dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE 'Overview %'"); });

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
});

type Client = { id: number; name: string; address: string; email: string; phone: string; website: string };
async function newClient(asA: Session, a: Tenant, label: string, carrier = false): Promise<Client> {
  const stamp = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
  const name = `Overview ${label} ${stamp}`;
  const id = (await asA.api("/api/clients/new.php", { instances_id: a.instanceId, clients_name: name })).json.response.clients_id as number;
  const details = {
    address: `${label} House\n${stamp} High Street\nLeeds LS1 1AA`, email: `${label.toLowerCase()}-${stamp}@example.com`,
    phone: `0113 ${stamp.slice(-6)}`, website: `https://${label.toLowerCase()}-${stamp}.example.com`,
  };
  const edited = await asA.api("/api/clients/edit.php", { instances_id: a.instanceId, formData: formData({
    clients_id: id, clients_address: details.address, clients_email: details.email, clients_phone: details.phone, clients_website: details.website,
    ...(carrier ? { clients_isCarrier: 1 } : {}),
  }) });
  expect(edited.json, `filling in ${name}`).toMatchObject({ result: true });
  return { id, name, ...details };
}

/** A project with every field on the overview filled in */
async function filledProject(asA: Session, a: Tenant, dates: { start: string; end: string }) {
  const api = async (endpoint: string, params: Parameters<Session["api"]>[1]) => {
    const response = await asA.api(endpoint, { instances_id: a.instanceId, ...params });
    expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
    return response.json;
  };
  const project = await newProject(asA, a, a.users.full.id, dates);
  const client = await newClient(asA, a, "Client");
  const shipTo = await newClient(asA, a, "Warehouse");
  const carrier = await newClient(asA, a, "Couriers", true);
  await api("/api/projects/changeClient.php", { projects_id: project, clients_id: client.id });
  const brand = (await api("/api/clients/brands/new.php", { clients_id: client.id, clientsBrands_name: `Overview brand ${Date.now()}` })).response.clientsBrands_id as number;
  await api("/api/projects/changeBrand.php", { projects_id: project, clientsBrands_id: brand });
  await api("/api/projects/changeShipping.php", { projects_id: project, shipToClients_id: shipTo.id, carrierClients_id: carrier.id, projects_trackingReference: "WB-OVERVIEW-1" });
  await api("/api/projects/changeVenue.php", { projects_id: project, locations_id: a.locationId });
  await api("/api/projects/changeDescription.php", { projects_id: project, projects_description: "Main stage, two days of rigging" });
  await api("/api/projects/changeProjectDates.php", { projects_id: project, projects_dates_use_start: dates.start, projects_dates_use_end: dates.end });
  expect((await assign(asA, a, project, await newAsset(asA, a))).json, "assigning an asset").toMatchObject({ result: true });
  await api("/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_type: 2, payments_amount: "250.00", payments_quantity: 1, payments_comment: "Overview sale" }) });
  await api("/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_type: 1, payments_amount: "100.00", payments_date: "2024-02-01" }) });
  await api("/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Overview rigger", crewAssignments_comment: "" }), users: ["Sam Overview"] });
  return { project, client, shipTo, carrier };
}

/** What's wider than the window at this width: the page itself, and anything on the overview that runs off its right edge */
async function overflowing(page: Page) {
  return page.evaluate(() => {
    const width = document.documentElement.clientWidth;
    const problems: string[] = [];
    if (document.documentElement.scrollWidth > width) problems.push(`the page is ${document.documentElement.scrollWidth}px wide`);
    for (const element of Array.from(document.querySelectorAll<HTMLElement>("#details-view *"))) {
      const box = element.getBoundingClientRect();
      if (box.width === 0 || box.height === 0 || getComputedStyle(element).visibility === "hidden") continue;
      if (element.closest(".dropdown-menu, .daterangepicker, .select2-hidden-accessible")) continue;
      if (box.right > width + 0.5) problems.push(`${element.tagName.toLowerCase()}#${element.id}.${element.className} ends at ${Math.round(box.right)}`);
    }
    return problems;
  });
}

test("the project page opens on an overview with what each choice brings with it", async ({ page, asA, tenants: { a } }) => {
  await page.setViewportSize({ width: 1920, height: 1080 });
  const { project, client, shipTo, carrier } = await filledProject(asA, a, { start: "2037-11-02 09:00:00", end: "2037-11-03 18:00:00" });
  await page.goto(`/project/?id=${project}`);

  for (const card of ["#projectOverview", "#projectClientCard", "#projectPeopleCard", "#projectVenueCard", "#projectDatesCard"]) {
    await expect(page.locator(`#details-view ${card}`), card).toBeVisible();
  }

  // The header: name, description, status, and the facts someone opening the project wants first
  const header = page.locator("#projectOverview");
  await expect(page.locator("#projectOverviewName")).toHaveText(/Booking test 2037-11-02/);
  await expect(header).toContainText("Main stage, two days of rigging");
  await expect(header).toContainText("Status:");
  const glance = page.locator("#projectAtAGlance");
  await expect(glance).toContainText("1 asset");
  await expect(glance).toContainText("1 crew");
  await expect(glance).toContainText("£270.00"); // the total: the asset for two days at £10 a day, and the £250 sale
  await expect(glance).toContainText("£170.00 still owed"); // less the £100 paid

  // The client's details, under its picker - what the documents print
  const clientDetails = page.locator("#projectClientDetails");
  for (const detail of [client.email, client.phone, client.website, "Client House"]) await expect(clientDetails).toContainText(detail);
  await expect(clientDetails.locator(`a[href="mailto:${client.email}"]`)).toBeVisible();
  await expect(page.locator("#projectShipToDetails")).toContainText("Warehouse House");
  await expect(page.locator("#projectShipToDetails")).toContainText(shipTo.phone);
  await expect(page.locator("#projectCarrierDetails")).toContainText(carrier.phone);
  await expect(page.locator("#projectVenueDetails")).toContainText(`${a.marker} location address`);

  // The links in the overview open the tab they're about
  await glance.locator('[data-tab="#crew-view"]').click();
  await expect(page.locator("#crew-view")).toBeVisible();
  await expect(page.locator("#crew-view")).toContainText("Overview rigger");
});

test("choosing another client shows that client's details", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-11-05 09:00:00", end: "2037-11-05 18:00:00" });
  const client = await newClient(asA, a, "Chosen");
  await page.goto(`/project/?id=${project}`);
  await expect(page.locator("#projectShipToDetails")).toContainText("the client's address");

  await page.locator("#projectClientContainer .select2-selection").click();
  await page.locator(".select2-container--open .select2-search__field").fill(client.name);
  const reloaded = page.waitForEvent("load");
  await page.locator(".select2-results__option", { hasText: client.name }).click();
  await reloaded;
  expect(dbQuery("SELECT clients_id FROM projects WHERE projects_id = ?", [project])[0].clients_id).toBe(client.id);
  await expect(page.locator("#projectClientDetails")).toContainText("Chosen House");
  await expect(page.locator("#projectClientDetails")).toContainText(client.phone);
  // With no ship-to of its own, deliveries go to the client
  await expect(page.locator("#projectShipToDetails")).toContainText("the client's address");
});

test("nothing on the overview runs off a phone's screen", async ({ page, asA, tenants: { a } }) => {
  const { project } = await filledProject(asA, a, { start: "2037-11-08 09:00:00", end: "2037-11-09 18:00:00" });
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto(`/project/?id=${project}`);
  await expect(page.locator("#projectClientDetails")).toBeVisible();
  expect(await overflowing(page)).toEqual([]);
  // ...nor in dark mode
  await page.evaluate(() => document.body.classList.add("dark-mode"));
  expect(await overflowing(page)).toEqual([]);
});

test("the header's buttons still do their jobs", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-11-11 09:00:00", end: "2037-11-11 18:00:00" });
  await page.goto(`/project/?id=${project}`);
  const actions = page.locator("#projectOverview .card-footer");

  // Edit name and edit description are buttons of their own now
  await actions.locator("#editProjectName").click();
  let dialog = page.locator(".bootbox", { hasText: "Change Project Name" });
  await dialog.locator("input").fill("Overview renamed");
  let reloaded = page.waitForEvent("load");
  await dialog.locator(".bootbox-accept").click();
  await reloaded;
  await expect(page.locator("#projectOverviewName")).toHaveText("Overview renamed");

  await actions.locator("#editProjectDescription").click();
  dialog = page.locator(".bootbox", { hasText: "Edit Project Description" });
  await dialog.locator("textarea").fill("Described from the overview");
  reloaded = page.waitForEvent("load");
  await dialog.locator(".bootbox-accept").click();
  await reloaded;
  await expect(page.locator("#projectOverview")).toContainText("Described from the overview");

  await actions.locator("#editProjectStatus").click();
  dialog = page.locator(".bootbox", { hasText: "Set project status" });
  await dialog.locator("select").selectOption(String(a.projectStatusIds.second));
  reloaded = page.waitForEvent("load");
  await dialog.locator(".bootbox-accept").click();
  await reloaded;
  expect(dbQuery("SELECT projectsStatuses_id FROM projects WHERE projects_id = ?", [project])[0].projectsStatuses_id).toBe(a.projectStatusIds.second);

  // The rarely used and destructive ones are in the menu
  await actions.locator(".dropdown-toggle").click();
  const menu = actions.locator(".dropdown-menu");
  for (const item of ["#newSubProject", "#assignParentProject", "#archiveProject", "#deleteProject"]) await expect(menu.locator(item), item).toBeVisible();
  await menu.locator("#archiveProject").click();
  await expect(page.locator(".bootbox", { hasText: "Are you sure you wish to archive the project?" })).toBeVisible();
});

test("the pickers in the cards still save", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-11-14 09:00:00", end: "2037-11-14 18:00:00" });
  const shipTo = await newClient(asA, a, "Saved");
  const row = () => dbQuery<Record<string, unknown>>("SELECT shipToClients_id, locations_id, projects_dates_finances_weeks w, projects_dates_finances_days d FROM projects WHERE projects_id = ?", [project])[0];
  await page.goto(`/project/?id=${project}`);

  let reloaded = page.waitForEvent("load");
  await page.locator("#projectClientCard #editProjectShipTo").selectOption(String(shipTo.id));
  await reloaded;
  expect(row().shipToClients_id).toBe(shipTo.id);
  await expect(page.locator("#projectShipToDetails")).toContainText("Saved House");

  await page.locator("#projectVenueContainer .select2-selection").click();
  reloaded = page.waitForEvent("load");
  await page.locator(".select2-results__option", { hasText: `${a.marker} location` }).first().click();
  await reloaded;
  expect(row().locations_id).toBe(a.locationId);
  await expect(page.locator("#projectVenueDetails")).toContainText(`${a.marker} location address`);

  await page.locator("#projectDatesCard #financeDurationMathsWeeks").fill("2");
  await page.locator("#projectDatesCard #financeDurationMathsDays").fill("3");
  reloaded = page.waitForEvent("load");
  await page.locator("#projectDatesCard #financeDurationMathsSave").click();
  await reloaded;
  expect(row()).toMatchObject({ w: 2, d: 3 });
});

test("someone who can only view the project sees the same details, and never another business's", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const { project, client, shipTo } = await filledProject(asA, a, { start: "2037-11-17 09:00:00", end: "2037-11-17 18:00:00" });
  const page = (await asLimitedA.page(`/project/?id=${project}`)).body;
  expect(page).not.toContain('id="editProjectClient"');
  for (const detail of [client.email, client.phone, shipTo.phone, `${a.marker} location address`]) expect(page).toContain(detail);

  // A ship-to or carrier that isn't the business's own is never shown, however the project came to point at it
  dbQuery("UPDATE projects SET shipToClients_id = ?, carrierClients_id = ? WHERE projects_id = ?", [b.clientId, b.clientId, project]);
  const leaked = (await asA.page(`/project/?id=${project}`)).body;
  expect(leaked).not.toContain(`${b.marker} client`);
  expect(leaked).not.toContain("client-b@example.com");
});
