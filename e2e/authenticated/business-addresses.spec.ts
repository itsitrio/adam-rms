import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, mentions, type Session, type Tenant, test } from "../tenants";

/**
 * A business's addresses. The main one is the business's own (instances_address, with its phone, email and website);
 * a business can add others - another warehouse, or an accounts office - each with a name and, if they differ, its own
 * phone and email. A project chooses which one it is run from, and its documents print that one as ours; the generate
 * dialog can choose another for one document. Invoices can say where to mail payments to. An address that is removed
 * stops being used without anything breaking: projects go back to the main address, and invoices stop saying where to
 * mail payments.
 */

/** The PDF is built in the browser from a script, where Twig's JS escaping writes spaces and the like as " ", and a new line as "\n" */
function jsEscaped(text: string) {
  return text.replace(/[^A-Za-z0-9,._]/g, (c) => (c == "\n" ? "\\n" : `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`));
}
/** Whether a document prints `text` as one of its lines */
const prints = (body: string, text: string) => body.includes(`"${jsEscaped(text)}"`);
/** The heading of the "mail payments to" block, as the document's labels are written into it */
const MAIL_LABEL = JSON.stringify("Mail payments to");

async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}

const MAIN = { phone: "0800 MAIN PHONE", email: "main-office@example.com", website: "main-office.example.com" };
test.beforeEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_phone = ?, instances_email = ?, instances_website = ? WHERE instances_id = ?", [MAIN.phone, MAIN.email, MAIN.website, a.instanceId]);
});
test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_email = 'e2e-tenant-a@example.com', instances_phone = NULL, instances_website = NULL, instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
  dbQuery("UPDATE instancesAddresses SET instancesAddresses_deleted = 1 WHERE instancesAddresses_name LIKE 'Addr49 %'");
});

/** A new address for business A, with its phone and email if given */
async function newAddress(session: Session, name: string, extra: { phone?: string; email?: string } = {}) {
  const stamp = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
  const address = { name: `Addr49 ${name} ${stamp}`, address: `${name} street ${stamp}\nTown ${stamp}`, phone: extra.phone ?? "", email: extra.email ?? "" };
  const json = await ok(session.api("/api/instances/addresses/new.php", {
    instancesAddresses_name: address.name, instancesAddresses_address: address.address, instancesAddresses_phone: address.phone, instancesAddresses_email: address.email,
  }), `adding ${name}`);
  return { id: json.response.instancesAddresses_id as number, ...address };
}

async function document(session: Session, projectId: number, type: "invoice" | "quote" | "deliveryNote", extra = "") {
  const page = await session.page(`/project/projectInvoice.php?id=${projectId}&type=${type}&ourAddress=on&ourEmail=on&ourPhone=on&ourWebsite=on&finance=on${extra}`);
  expect(page.status, `opening the ${type}`).toBe(200);
  return page.body;
}

const chosen = (projectId: number) => dbQuery<{ id: number | null }>("SELECT instancesAddresses_id id FROM projects WHERE projects_id = ?", [projectId])[0].id;
const newTestProject = (session: Session, a: Tenant) => newProject(session, a, a.users.full.id, { start: "2037-03-01 09:00:00", end: "2037-03-02 18:00:00" });

test("a business can add, change and remove its other addresses, with the permission to edit its settings", async ({ asA, asLimitedA, tenants: { a } }) => {
  const north = await newAddress(asA, "North", { phone: "0161 000", email: "north@example.com" });
  const row = () => dbQuery("SELECT instances_id, instancesAddresses_name name, instancesAddresses_address address, instancesAddresses_phone phone, instancesAddresses_email email, instancesAddresses_deleted deleted FROM instancesAddresses WHERE instancesAddresses_id = ?", [north.id])[0];
  expect(row()).toEqual({ instances_id: a.instanceId, name: north.name, address: north.address, phone: "0161 000", email: "north@example.com", deleted: 0 });

  // A name and an address are needed; the phone and email are cleared by sending them empty
  expect((await asA.api("/api/instances/addresses/new.php", { instancesAddresses_name: "Addr49 no address", instancesAddresses_address: " " })).json).toMatchObject({ result: false });
  expect((await asA.api("/api/instances/addresses/new.php", { instancesAddresses_name: "", instancesAddresses_address: "Somewhere" })).json).toMatchObject({ result: false });
  await ok(asA.api("/api/instances/addresses/edit.php", { instancesAddresses_id: north.id, instancesAddresses_name: `${north.name} renamed`, instancesAddresses_address: "1 New Street", instancesAddresses_phone: "", instancesAddresses_email: "" }), "editing");
  expect(row()).toMatchObject({ name: `${north.name} renamed`, address: "1 New Street", phone: null, email: null });
  expect((await asA.api("/api/instances/addresses/edit.php", { instancesAddresses_id: north.id, instancesAddresses_name: "", instancesAddresses_address: "x" })).json).toMatchObject({ result: false });

  // Someone who can only view the business can't add, change or remove one
  expect((await asLimitedA.api("/api/instances/addresses/new.php", { instancesAddresses_name: "Addr49 limited", instancesAddresses_address: "x" })).json?.result).not.toBe(true);
  expect((await asLimitedA.api("/api/instances/addresses/edit.php", { instancesAddresses_id: north.id, instancesAddresses_name: "Limited", instancesAddresses_address: "x" })).json?.result).not.toBe(true);
  expect((await asLimitedA.api("/api/instances/addresses/delete.php", { instancesAddresses_id: north.id })).json?.result).not.toBe(true);
  expect(row()).toMatchObject({ name: `${north.name} renamed`, deleted: 0 });

  // Removing one is a soft delete
  await ok(asA.api("/api/instances/addresses/delete.php", { instancesAddresses_id: north.id }), "removing");
  expect(row()).toMatchObject({ deleted: 1 });
  expect((await asA.api("/api/instances/addresses/edit.php", { instancesAddresses_id: north.id, instancesAddresses_name: "Back", instancesAddresses_address: "x" })).json).toMatchObject({ result: false });
});

test("a project's address is printed as ours on its quote and invoice, with its own phone and email", async ({ asA, tenants: { a } }) => {
  const project = await newTestProject(asA, a);
  const north = await newAddress(asA, "North", { phone: "0161 NORTH" });

  // To start with, the main address as before
  const before = await document(asA, project, "quote");
  expect(prints(before, `${a.marker} address`)).toBe(true);
  expect(prints(before, MAIN.phone)).toBe(true);
  expect(chosen(project)).toBeNull();

  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: north.id }), "choosing North");
  expect(chosen(project)).toBe(north.id);
  for (const type of ["quote", "invoice", "deliveryNote"] as const) {
    const body = await document(asA, project, type);
    expect(prints(body, north.address), `${type}: North's address`).toBe(true);
    expect(prints(body, `${a.marker} address`), `${type}: not the main address`).toBe(false);
    // Its own phone; the main email and website, as it has none of its own
    expect(prints(body, "0161 NORTH"), `${type}: North's phone`).toBe(true);
    expect(prints(body, MAIN.phone), `${type}: not the main phone`).toBe(false);
    expect(prints(body, MAIN.email), `${type}: the main email`).toBe(true);
    expect(prints(body, MAIN.website), `${type}: the website`).toBe(true);
  }
  // The ticks still decide which details are printed
  const noAddress = (await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&ourPhone=on`)).body;
  expect(prints(noAddress, north.address)).toBe(false);
  expect(prints(noAddress, "0161 NORTH")).toBe(true);

  // Back to the main address
  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: "" }), "choosing the main address");
  expect(chosen(project)).toBeNull();
  expect(prints(await document(asA, project, "invoice"), `${a.marker} address`)).toBe(true);
});

test("choosing an address when generating a document changes that document only", async ({ asA, tenants: { a } }) => {
  const project = await newTestProject(asA, a);
  const north = await newAddress(asA, "North");
  const south = await newAddress(asA, "South", { email: "south@example.com" });
  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: north.id }), "choosing North");

  const southInvoice = await document(asA, project, "invoice", `&businessAddress=${south.id}`);
  expect(prints(southInvoice, south.address)).toBe(true);
  expect(prints(southInvoice, "south@example.com")).toBe(true);
  expect(prints(southInvoice, north.address)).toBe(false);
  const mainQuote = await document(asA, project, "quote", "&businessAddress=main");
  expect(prints(mainQuote, `${a.marker} address`)).toBe(true);
  expect(prints(mainQuote, north.address)).toBe(false);

  // The project keeps its own choice
  expect(chosen(project)).toBe(north.id);
  expect(prints(await document(asA, project, "invoice"), north.address)).toBe(true);
});

test("invoices say where to mail payments, when the business chooses an address for it", async ({ asA, tenants: { a } }) => {
  const project = await newTestProject(asA, a);
  const accounts = await newAddress(asA, "Accounts");
  const label = MAIL_LABEL;

  // Not unless it is chosen
  expect(await document(asA, project, "invoice")).not.toContain(label);

  await ok(asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: accounts.id }), "choosing Accounts");
  const invoice = await document(asA, project, "invoice");
  expect(invoice).toContain(label);
  expect(prints(invoice, accounts.address)).toBe(true);
  // Our address at the top is still the project's - the main one
  expect(prints(invoice, `${a.marker} address`)).toBe(true);
  // Only on invoices
  for (const type of ["quote", "deliveryNote"] as const) {
    const body = await document(asA, project, type);
    expect(body, type).not.toContain(label);
    expect(prints(body, accounts.address), type).toBe(false);
  }
  // Even with nothing else ticked, and in the business's own words
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { label_mailPaymentsTo: "Send cheques to" }), "changing the label");
  const bare = (await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice`)).body;
  expect(bare).toContain(JSON.stringify("Send cheques to"));
  expect(prints(bare, accounts.address)).toBe(true);

  // The main address, or none
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: "main", label_mailPaymentsTo: "" }), "choosing the main address");
  const main = await document(asA, project, "invoice", "&ourAddress=");
  expect(main).toContain(label);
  expect(prints(main, `${a.marker} address`)).toBe(true);
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: "" }), "choosing none");
  expect(await document(asA, project, "invoice")).not.toContain(label);
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: "somewhere" })).json).toMatchObject({ result: false });
});

test("removing an address that is in use says so, and what used it goes back to the main address", async ({ asA, tenants: { a } }) => {
  const project = await newTestProject(asA, a);
  const other = await newTestProject(asA, a);
  const north = await newAddress(asA, "North");
  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: north.id }), "choosing North");
  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: other, instancesAddresses_id: north.id }), "choosing North again");
  await ok(asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: north.id }), "mailing payments to North");

  // The settings page says how much uses it before it is removed
  const settings = (await asA.page("/instances/settings.php")).body;
  expect(settings).toContain(north.name);
  expect(settings).toMatch(new RegExp(`data-id="${north.id}"[^>]*data-projects="2"[^>]*data-mail-payments="1"`));

  const removed = await ok(asA.api("/api/instances/addresses/delete.php", { instancesAddresses_id: north.id }), "removing North");
  expect(removed.response).toMatchObject({ projects: 2, mailPaymentsTo: true });

  const invoice = await document(asA, project, "invoice");
  expect(prints(invoice, `${a.marker} address`)).toBe(true);
  expect(prints(invoice, north.address)).toBe(false);
  expect(invoice).not.toContain(MAIL_LABEL);
  // The project page still opens, on the main address
  const page = await asA.page(`/project/?id=${project}`);
  expect(page.status).toBe(200);
  expect(page.body).not.toContain(north.address.split("\n")[0]);
  // Choosing it once it is removed is refused
  expect((await asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: north.id })).json).toMatchObject({ result: false });
  expect((await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&businessAddress=${north.id}`)).body).not.toContain(jsEscaped(north.address));
});

test("another business's address is never used or changed", async ({ asA, tenants: { a, b } }) => {
  const project = await newTestProject(asA, a);
  const theirs = b.businessAddressId;
  const theirRow = () => dbQuery("SELECT * FROM instancesAddresses WHERE instancesAddresses_id = ?", [theirs])[0];
  const before = theirRow();

  // Settings
  expect((await asA.api("/api/instances/addresses/edit.php", { instancesAddresses_id: theirs, instancesAddresses_name: "Taken", instancesAddresses_address: "x" })).json?.result).not.toBe(true);
  expect((await asA.api("/api/instances/addresses/delete.php", { instancesAddresses_id: theirs })).json?.result).not.toBe(true);
  expect(theirRow()).toEqual(before);
  expect(mentions(await asA.page("/instances/settings.php"), `${b.marker} warehouse`)).toBe(false);
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: theirs })).json).toMatchObject({ result: false });

  // The project
  expect((await asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: theirs })).json?.result).not.toBe(true);
  expect(chosen(project)).toBeNull();
  // ...and B's project can't be pointed at A's address
  expect((await asA.api("/api/projects/changeBusinessAddress.php", { projects_id: b.projectId, instancesAddresses_id: a.businessAddressId })).json?.result).not.toBe(true);
  expect(chosen(b.projectId)).toBeNull();
  const page = await asA.page(`/project/?id=${project}`);
  expect(mentions(page, `${b.marker} warehouse`)).toBe(false);

  // Generating a document with it
  const generated = await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&ourAddress=on&businessAddress=${theirs}`);
  expect(mentions(generated, jsEscaped(`${b.marker} warehouse`))).toBe(false);
  expect(mentions(generated, b.marker)).toBe(false);

  // Even if it got onto the project or the settings some other way, a document never prints it
  dbQuery("UPDATE projects SET instancesAddresses_id = ? WHERE projects_id = ?", [theirs, project]);
  dbQuery("UPDATE instances SET instances_config_documents = ? WHERE instances_id = ?", [JSON.stringify({ mailPaymentsTo: theirs }), a.instanceId]);
  const invoice = await document(asA, project, "invoice");
  expect(mentions({ status: 200, body: invoice, json: null }, b.marker)).toBe(false);
  expect(prints(invoice, `${a.marker} address`)).toBe(true);
  expect(invoice).not.toContain(MAIL_LABEL);
  expect(mentions(await asA.page(`/project/?id=${project}`), b.marker)).toBe(false);
});

test("a new sub-project is run from its parent's address", async ({ asA, tenants: { a } }) => {
  const north = await newAddress(asA, "North");
  const parent = await newTestProject(asA, a);
  await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: parent, instancesAddresses_id: north.id }), "choosing North");
  const sub = await ok(asA.api("/api/projects/new.php", { projects_name: "Addr49 sub-project", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: parent }), "creating the sub-project");
  expect(chosen(sub.response.projects_id)).toBe(north.id);
  const plain = await ok(asA.api("/api/projects/new.php", { projects_name: "Addr49 project", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId }), "creating a project");
  expect(chosen(plain.response.projects_id)).toBeNull();
});

test.describe("in the browser", () => {
  test.beforeEach(async ({ page, tenants: { a, password } }) => {
    await cacheCdn(page.context());
    await login(page, a.users.full.email, password);
  });

  test("the settings page adds, changes and removes addresses, and warns when one is in use", async ({ page, asA, tenants: { a } }) => {
    await page.goto("/instances/settings.php");
    const card = page.locator("#businessAddresses");
    await expect(card).toContainText("Main address");
    await expect(card).toContainText(`${a.marker} address`);

    await card.getByRole("button", { name: "Add an address" }).click();
    const modal = page.locator("#businessAddressModal");
    await expect(modal).toBeVisible();
    const name = `Addr49 Browser ${Date.now()}`;
    await modal.locator('[name="instancesAddresses_name"]').fill(name);
    await modal.locator('[name="instancesAddresses_address"]').fill("9 Browser Road\nLeeds");
    await modal.locator('[name="instancesAddresses_phone"]').fill("0113 000");
    await modal.getByRole("button", { name: "Save" }).click();
    const row = card.locator(".businessAddress", { hasText: name });
    await expect(row).toContainText("9 Browser Road");
    await expect(row).toContainText("0113 000");

    await row.getByRole("button", { name: "Edit" }).click();
    await expect(modal).toBeVisible();
    await expect(modal.locator('[name="instancesAddresses_address"]')).toHaveValue("9 Browser Road\nLeeds");
    await modal.locator('[name="instancesAddresses_address"]').fill("10 Browser Road");
    await modal.getByRole("button", { name: "Save" }).click();
    await expect(card.locator(".businessAddress", { hasText: name })).toContainText("10 Browser Road");

    // In use by a project: removing it says so
    const id = dbQuery<{ id: number }>("SELECT instancesAddresses_id id FROM instancesAddresses WHERE instancesAddresses_name = ?", [name])[0].id;
    const project = await newTestProject(asA, a);
    await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: id }), "choosing it");
    await page.reload();
    await card.locator(".businessAddress", { hasText: name }).getByRole("button", { name: "Remove" }).click();
    const confirm = page.locator(".bootbox");
    await expect(confirm).toContainText("1 project uses this address");
    await expect(confirm).toContainText("main address");
    await confirm.getByRole("button", { name: "Remove" }).click();
    await expect(card.locator(".businessAddress", { hasText: name })).toHaveCount(0);
    expect(dbQuery("SELECT instancesAddresses_deleted d FROM instancesAddresses WHERE instancesAddresses_id = ?", [id])[0]).toEqual({ d: 1 });
  });

  test("a project chooses its address in the Client and delivery card, and the generate dialog starts on it", async ({ page, asA, tenants: { a } }) => {
    const north = await newAddress(asA, "North", { phone: "0161 NORTH" });
    const project = await newTestProject(asA, a);
    dbQuery("UPDATE projects SET clients_id = ? WHERE projects_id = ?", [a.clientId, project]);
    const clientType = dbQuery<{ c: number }>("SELECT projectsTypes_config_client c FROM projectsTypes WHERE projectsTypes_id = ?", [a.projectTypeId])[0].c;
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
    try {
      await page.goto(`/project/?id=${project}`);
      const picker = page.locator("#editProjectBusinessAddress");
      await expect(picker).toHaveValue("");
      await expect(page.locator("#projectBusinessAddressDetails")).toContainText(`${a.marker} address`);
      await picker.selectOption(String(north.id));
      await expect(page.locator("#projectBusinessAddressDetails")).toContainText(north.address.split("\n")[0]);
      await expect(page.locator("#projectBusinessAddressDetails")).toContainText("0161 NORTH");
      await expect(picker).toHaveValue(String(north.id));
      expect(chosen(project)).toBe(north.id);

      // The generate dialog starts on the project's address, and the preview follows a change to it
      await page.locator('.nav-link[href="#file-view"]').click();
      await page.getByRole("button", { name: "Create Invoice", exact: true }).click();
      const modal = page.locator("#pdfGenerateModal");
      await expect(modal).toBeVisible();
      const oneOff = modal.locator('select[name="businessAddress"]');
      await expect(oneOff).toHaveValue(String(north.id));
      await expect(page.locator("#pdfPreviewFrame")).toHaveAttribute("src", new RegExp(`businessAddress=${north.id}`));
      await oneOff.selectOption("main");
      await expect(page.locator("#pdfPreviewFrame")).toHaveAttribute("src", /businessAddress=main/);
      expect(chosen(project)).toBe(north.id);
    } finally {
      dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = ? WHERE projectsTypes_id = ?", [clientType, a.projectTypeId]);
    }
  });

  test("an address's name and text are shown as text, not run, wherever they appear", async ({ page, asA, tenants: { a } }) => {
    const script = (where: string) => `x<img src=x onerror=__xss("${where}")>'"</script><script>__xss("${where}")</script>`;
    await page.addInitScript(() => {
      const w = window as unknown as { __xssRan: string[]; __xss: (n: string) => void };
      w.__xssRan = [];
      w.__xss = (n) => w.__xssRan.push(n);
    });
    const json = await ok(asA.api("/api/instances/addresses/new.php", { instancesAddresses_name: `Addr49 ${script("name")}`, instancesAddresses_address: script("address"), instancesAddresses_phone: script("phone"), instancesAddresses_email: script("email") }), "adding");
    const id = json.response.instancesAddresses_id;
    const project = await newTestProject(asA, a);
    await ok(asA.api("/api/projects/changeBusinessAddress.php", { projects_id: project, instancesAddresses_id: id }), "choosing it");
    await ok(asA.api("/api/instances/editInstanceDocuments.php", { mailPaymentsTo: id }), "mailing payments to it");
    const clientType = dbQuery<{ c: number }>("SELECT projectsTypes_config_client c FROM projectsTypes WHERE projectsTypes_id = ?", [a.projectTypeId])[0].c;
    dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = 1 WHERE projectsTypes_id = ?", [a.projectTypeId]);
    try {
      for (const url of ["/instances/settings.php", "/instances/configuration/invoices.php", `/project/?id=${project}`, `/project/projectInvoice.php?id=${project}&type=invoice&preview=1&ourAddress=on&ourPhone=on&ourEmail=on`]) {
        const errors: string[] = [];
        page.on("pageerror", (error) => errors.push(error.message));
        await page.goto(url, { waitUntil: "load" });
        await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
        if (url.startsWith("/instances/settings.php")) {
          await page.locator(".businessAddress", { hasText: "Addr49" }).getByRole("button", { name: "Remove" }).click();
          await expect(page.locator(".bootbox")).toContainText("1 project uses this address");
        }
        expect(await page.evaluate(() => (window as unknown as { __xssRan: string[] }).__xssRan), url).toEqual([]);
        expect(errors, url).toEqual([]);
        page.removeAllListeners("pageerror");
      }
    } finally {
      dbQuery("UPDATE projectsTypes SET projectsTypes_config_client = ? WHERE projectsTypes_id = ?", [clientType, a.projectTypeId]);
    }
  });

  test("the document settings choose where to mail payments", async ({ page, asA, tenants: { a } }) => {
    const accounts = await newAddress(asA, "Accounts");
    // It is on the Invoice tab
    await page.goto("/instances/configuration/invoices.php#invoice");
    const select = page.locator('#documentSettings select[name="mailPaymentsTo"]');
    await expect(select).toHaveValue("");
    await select.selectOption(String(accounts.id));
    await page.locator('#documentSettings button[type="submit"]').click();
    await expect(page.locator('#documentSettings select[name="mailPaymentsTo"]')).toHaveValue(String(accounts.id));
    const stored = JSON.parse(dbQuery<{ json: string }>("SELECT instances_config_documents json FROM instances WHERE instances_id = ?", [a.instanceId])[0].json);
    expect(stored.mailPaymentsTo).toBe(accounts.id);
  });
});
