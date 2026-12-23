import vm from "vm";
import type { Locator } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { openTab } from "../tabs";
import { dbQuery, expect, formData, type Params, type Session, type Tenant, test } from "../tenants";

/**
 * Crew on the client's quotes and invoices (src/common/libs/bCMS/crewDocuments.php): identical ones grouped into one line,
 * whose names and which suppliers are printed, and lines marked as estimates. In all four layouts.
 */

const DATES = { start: "2036-11-01 09:00:00", end: "2036-11-02 18:00:00" };
const LAYOUTS = ["current", "ruled", "accent", "soft"];
const HAND = { crewAssignments_role: "Stagehand", crewAssignments_quantity: "10", crewAssignments_rateUnit: "hour", crewAssignments_price: "45.00" };
const ALL = "&finance=1&prices=1&staff=1&sales=1&subHires=1&groupCrew=on";
const NOTE = "Lines marked Estimate are our best estimate; you will be billed for actual hours worked.";

test.afterEach(({ tenants: { a } }) => {
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [a.instanceId]);
});

async function addCrew(session: Session, t: Tenant, project: number, people: string[], fields: Record<string, string> = {}) {
  const added = await session.api("/api/projects/crew/assign.php", {
    instances_id: t.instanceId, formData: formData({ projects_id: project, crewAssignments_comment: "", ...HAND, ...fields }), users: people,
  });
  expect(added.json, "adding crew").toMatchObject({ result: true });
  return added.json.response.crewAssignments as number[];
}
const addLine = async (session: Session, t: Tenant, project: number, type: number, supplier: string, comment: string) =>
  expect((await session.api("/api/projects/newPayment.php", { instances_id: t.instanceId, formData: formData({ projects_id: project, payments_type: type, payments_amount: "50.00", payments_quantity: 1, payments_supplier: supplier, payments_date: "2036-11-01", payments_comment: comment }) })).json).toMatchObject({ result: true });
const settings = async (session: Session, values: Params) =>
  expect((await session.api("/api/instances/editInstanceDocuments.php", values)).json, JSON.stringify(values)).toMatchObject({ result: true });
const crewRow = (id: number) => dbQuery<Record<string, unknown>>("SELECT * FROM crewAssignments WHERE crewAssignments_id = ?", [id])[0];

/** The rows of text of a document's tables, and its other text, by running the script that makes the PDF without making one */
async function printed(session: Session, project: number, type: string, options = ALL) {
  const page = await session.page(`/project/projectInvoice.php?id=${project}&type=${type}${options}`);
  expect(page.status).toBe(200);
  const script = [...page.body.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]).find((code) => code.includes("docDefinition"))!;
  let definition: any;
  vm.runInNewContext(script, {
    window: { addEventListener: (_: string, run: () => void) => run() }, alert: (message: string) => { throw new Error(message); },
    pdfMake: { createPdf: (made: any) => { definition = made; return { download: () => {}, getBlob: () => {} }; } },
  });
  const text = (node: any): string => {
    if (node === null || node === undefined) return "";
    if (Array.isArray(node)) return node.map(text).filter(Boolean).join(" ");
    if (typeof node === "object") return [node.text, node.stack, node.columns, node.table?.body].map(text).filter(Boolean).join(" ");
    return String(node);
  };
  const rows: string[] = [];
  const walk = (node: any) => {
    if (Array.isArray(node)) node.forEach(walk);
    else if (node && typeof node === "object") {
      // As one line for each row, without the tables that only lay the page out
      for (const row of node.table?.body ?? []) rows.push(row.map(text).filter(Boolean).join(" | "));
      Object.values(node).forEach(walk);
    }
  };
  walk(definition.content);
  return { rows, text: text(definition.content) };
}
/** The document's staff lines, and what's under them */
const staff = async (...args: Parameters<typeof printed>) => (await printed(...args)).rows.filter((row) => /Stagehand|Crew One|Crew Two|Crew Three|Crew Four|hours \||Meal/.test(row) && !row.includes("Total")).map((row) => row.replace(/^1 \| /, "").replace(/^(\d+) \| /, "$1x | "));

test("identical crew are one line on quotes and invoices, in every layout", async ({ asA, asLimitedA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await addCrew(asA, a, project, ["Crew One", "Crew Two"], { crewAssignments_start: "2036-11-01T08:00" });
  // Another day is still the same to the client, as dates aren't printed; another rate or time isn't
  await addCrew(asA, a, project, ["Crew One"], { crewAssignments_start: "2036-11-02T08:00" });
  await addCrew(asA, a, project, ["Crew Three"], { crewAssignments_start: "2036-11-02T09:00", crewAssignments_price: "46.00" });
  // Overtime that rounds: 7.33 hours at £45.55 and 2.5 at 1.5 times that, £68.33, is £333.88 + £170.83 each
  const overtime = { crewAssignments_start: "2036-11-02T10:00", crewAssignments_quantity: "9.83", crewAssignments_price: "45.55", crewAssignments_overtimeOverride: JSON.stringify({ dailyAfter: "7.33", dailyMultiplier: "1.5" }) };
  await addCrew(asA, a, project, ["Crew Three", "Crew Four"], overtime);
  // The same line without overtime, and lines typed in by hand, stay apart
  await addCrew(asA, a, project, ["Crew Four"], { ...overtime, crewAssignments_overtimeOverride: "none" });
  await addLine(asA, a, project, 4, "Secret Subcontractor", "Hand typed Stagehand");
  await addLine(asA, a, project, 4, "Secret Subcontractor", "Hand typed Stagehand");

  const grouped = [
    "Hand typed Stagehand | £50.00 | £50.00", "Hand typed Stagehand | £50.00 | £50.00",
    "3x | Stagehand - 10 hours @ £45.00 | £450.00 | £1,350.00",
    "Stagehand - 10 hours @ £46.00 | £460.00 | £460.00",
    "2x | Stagehand - 9.83 hours @ £45.55 with overtime | £504.71 | £1,009.42",
    "Regular hours: 2 x 7.33 hours | £45.55 | £667.76",
    "Overtime (1.5x): 2 x 2.5 hours | £68.33 | £341.66",
    "Stagehand - 9.83 hours @ £45.55 | £447.76 | £447.76",
  ];
  for (const layout of LAYOUTS) {
    await settings(asA, { layout });
    for (const type of ["quote", "invoice"]) expect(await staff(asA, project, type), `${layout} ${type}`).toEqual(grouped);
  }
  // Without the option, and on a delivery note even with it, everyone has a line
  const apart = await staff(asA, project, "quote", ALL.replace("&groupCrew=on", ""));
  expect(apart.filter((row) => row === "Stagehand - 10 hours @ £45.00 | £450.00 | £450.00")).toHaveLength(3);
  expect((await staff(asA, project, "deliveryNote", "&staff=1&groupCrew=on&crewNames=show")).filter((row) => row.startsWith("Stagehand - 10 hours @ £45.00"))).toHaveLength(3);
  // The total is the same either way, and what's charged is unchanged
  expect((await printed(asA, project, "quote")).text).toContain("£3,367.18");

  // Someone who can't see crew prices doesn't get their lines by asking for them in the address, on any document
  for (const type of ["quote", "invoice", "deliveryNote"]) {
    const { text } = await printed(asLimitedA, project, type);
    expect(text).not.toContain("Stagehand - ");
    expect(text).toContain("Hand typed Stagehand");
    expect(text).not.toContain("£3,367.18");
  }
});

test("names are printed as the business, the person's entry and the document say", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await addCrew(asA, a, project, ["Crew One", "Crew One", "Crew Two"], { crewAssignments_showName: "" });
  await addCrew(asA, a, project, ["Crew Three"], { crewAssignments_showName: "1" });
  await addCrew(asA, a, project, ["Crew Four"], { crewAssignments_showName: "0" });
  const line = (count: number) => `${count > 1 ? `${count}x | ` : ""}Stagehand - 10 hours @ £45.00 | £450.00 | £${(count * 450).toLocaleString("en-GB", { minimumFractionDigits: 2 })}`;

  // The business doesn't print names to begin with. Those with a name are grouped apart from those without
  for (const layout of LAYOUTS) {
    await settings(asA, { layout });
    for (const type of ["quote", "invoice"]) expect(await staff(asA, project, type), `${layout} ${type}`).toEqual([line(4), line(1), "Crew Three"]);
  }
  await settings(asA, { showCrewNames: "true" });
  expect(await staff(asA, project, "quote")).toEqual([line(4), "Crew One (x2), Crew Two, Crew Three", line(1)]);
  expect(await staff(asA, project, "quote", `${ALL}&crewNames=hide`)).toEqual([line(5)]);
  expect(await staff(asA, project, "quote", `${ALL}&crewNames=show`)).toEqual([line(5), "Crew One (x2), Crew Two, Crew Three, Crew Four"]);
  expect(await staff(asA, project, "quote", ALL.replace("&groupCrew=on", ""))).toEqual([line(1), "Crew One", line(1), "Crew One", line(1), "Crew Two", line(1), "Crew Three", line(1)]);

  // Suppliers of sales and subrental lines are printed unless they're turned off, and those of staff never are
  await addLine(asA, a, project, 2, "Seller Ltd", "Gaffer tape");
  await addLine(asA, a, project, 3, "Hirer Ltd", "Moving lights");
  await addLine(asA, a, project, 4, "Secret Subcontractor", "Loaders");
  for (const layout of LAYOUTS) {
    await settings(asA, { layout, showSupplierNames: "true" });
    const named = (await printed(asA, project, "quote")).text;
    for (const shown of ["Seller Ltd", "Hirer Ltd", "Gaffer tape", "Moving lights", "Loaders"]) expect(named, layout).toContain(shown);
    expect(named).not.toContain("Secret");
    expect((await printed(asA, project, "invoice", `${ALL}&supplierNames=hide`)).text).not.toMatch(/Seller Ltd|Hirer Ltd/);
    await settings(asA, { showSupplierNames: "false" });
    const { text } = await printed(asA, project, "quote");
    expect(text, layout).not.toMatch(/Seller Ltd|Hirer Ltd|Secret/);
    for (const shown of ["Gaffer tape", "Moving lights", "Loaders"]) expect(text, layout).toContain(shown);
    expect((await printed(asA, project, "quote", `${ALL}&supplierNames=show`)).text).toContain("Seller Ltd");
    // Delivery notes are as they were
    expect((await printed(asA, project, "deliveryNote", "&sales=1&subHires=1")).text).toContain("Hirer Ltd");
  }
});

test("estimates are marked on quotes, with a note in the business's own words, and not on invoices", async ({ asA, tenants: { a } }) => {
  const [parent, child] = [await newProject(asA, a, a.users.full.id, DATES), await newProject(asA, a, a.users.full.id, DATES)];
  dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [parent, child]);
  await addCrew(asA, a, parent, ["Crew One"]);
  await addCrew(asA, a, child, ["Crew One"]);
  expect((await printed(asA, child, "quote")).text).not.toContain("Estimate");
  await addCrew(asA, a, child, ["Crew Two", "Crew Three"], { crewAssignments_estimate: "1" });
  const total = "£450.00 | £900.00";
  for (const layout of LAYOUTS) {
    await settings(asA, { layout });
    expect(await staff(asA, child, "quote"), layout).toEqual(["Stagehand - 10 hours @ £45.00 | £450.00 | £450.00", `2x | Stagehand - 10 hours @ £45.00 (Estimate) | ${total}`]);
    // In a combined quote, only under the lines of the project that has one
    const { text } = await printed(asA, parent, "quote", `${ALL}&subProjects=on`);
    expect(text.split(NOTE), layout).toHaveLength(2);
    // The invoice bills what it says, so there they're the same as everyone else
    expect(await staff(asA, child, "invoice"), layout).toEqual(["3x | Stagehand - 10 hours @ £45.00 | £450.00 | £1,350.00"]);
    expect((await printed(asA, child, "invoice")).text).not.toContain("Estimate");
    expect((await printed(asA, child, "quote", "&finance=1&prices=1")).text, "without staff there are none to explain").not.toContain(NOTE);
  }
  await settings(asA, { label_estimate: "Approx." });
  expect((await printed(asA, child, "quote")).text).toContain(NOTE.replace("Estimate", "Approx."));
  const wording = `We bill the hours worked, however many that is. ${"x".repeat(100)}`;
  await settings(asA, { label_estimateNote: wording });
  const { text } = await printed(asA, child, "quote");
  expect(text).toContain("(Approx.)");
  expect(text).toContain(wording);
});

test("only someone who can set crew prices can change how crew are printed, which changes nothing else", async ({ asA, asLimitedA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const [crew] = await addCrew(asA, a, project, ["Crew One"]);
  const before = crewRow(crew);
  expect(before).toMatchObject({ crewAssignments_showName: null, crewAssignments_estimate: 0 });
  const edit = (session: Session, fields: Params) => session.api("/api/projects/crew/edit.php", { instances_id: a.instanceId, crewAssignments_id: crew, ...fields });

  const [{ actions }] = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited]);
  try {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${actions},PROJECTS:PROJECT_CREW:EDIT,PROJECTS:PROJECT_CREW:CREATE,PROJECTS:PROJECT_PAYMENTS:VIEW`, a.positions.limited]);
    for (const fields of [{ crewAssignments_estimate: "1" }, { crewAssignments_showName: "1" }] as Record<string, string>[]) {
      expect((await edit(asLimitedA, fields)).json).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
      expect((await asLimitedA.api("/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", ...fields }), users: ["Sneaky Printed Person"] })).json).toMatchObject({ result: false });
    }
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [actions, a.positions.limited]);
  }
  expect((await edit(asA, { crewAssignments_estimate: "maybe" })).json).toMatchObject({ result: false });
  expect((await edit(asA, { "crewAssignments_showName[]": "1" })).json).toMatchObject({ result: false });
  expect(crewRow(crew)).toEqual(before);
  expect(dbQuery("SELECT 1 FROM crewAssignments WHERE crewAssignments_personName = 'Sneaky Printed Person'")).toEqual([]);

  expect((await edit(asA, { crewAssignments_estimate: "1", crewAssignments_showName: "0" })).json).toMatchObject({ result: true });
  expect(crewRow(crew)).toEqual({ ...before, crewAssignments_estimate: 1, crewAssignments_showName: 0 });
  expect((await edit(asA, { crewAssignments_estimate: "0", crewAssignments_showName: "" })).json).toMatchObject({ result: true });
  expect(crewRow(crew)).toEqual(before);
});

// Bootstrap ignores a click on a dialog's close button while the dialog is still fading in, so try until it has closed
async function closeModal(modal: Locator) {
  await expect(modal).toBeVisible();
  await expect(async () => {
    if (await modal.isVisible()) await modal.locator(".close").click({ timeout: 1000 }).catch(() => {});
    await expect(modal).toBeHidden({ timeout: 2000 });
  }).toPass();
}

test("the crew form sets the name and estimate, and the generate form offers the options for quotes and invoices", async ({ page, asA, tenants: { a, password } }) => {
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const [crew] = await addCrew(asA, a, project, ["Crew One"]);
  await page.goto(`/project/?id=${project}`);
  await openTab(page, "#crew-view");
  const row = page.locator(`#crewList tr[data-assignment="${crew}"]`);
  await expect(row).not.toContainText("Estimate");
  await row.locator(".editCrewAssignment").click();
  const form = page.locator("#editCrewModal");
  await expect(form.getByLabel("Name on quotes and invoices")).toHaveValue("");
  await form.getByLabel("Name on quotes and invoices").selectOption("Show");
  await form.getByText("Estimate - client pays actuals").click();
  const saved = page.waitForEvent("load");
  await form.getByRole("button", { name: "Save" }).click();
  await saved;
  expect(crewRow(crew)).toMatchObject({ crewAssignments_showName: 1, crewAssignments_estimate: 1, crewAssignments_price: 4500 });
  await expect(row).toContainText("Estimate");
  // The form comes back as it was saved
  await row.locator(".editCrewAssignment").click();
  await expect(form.getByLabel("Name on quotes and invoices")).toHaveValue("1");
  await expect(form.getByLabel("Estimate - client pays actuals")).toBeChecked();
  await closeModal(form);

  await openTab(page, "#file-view");
  const modal = page.locator("#pdfGenerateModal");
  for (const [button, offered] of [["Create Quote", true], ["Create Delivery Note", false], ["Create Invoice", true]] as [string, boolean][]) {
    await page.getByRole("button", { name: button, exact: true }).click();
    await expect(modal.getByLabel("Group Identical Crew")).toBeVisible({ visible: offered });
    await expect(modal.getByLabel("Group Identical Crew")).toBeChecked({ checked: offered });
    await expect(modal.getByLabel("Crew names")).toBeVisible({ visible: offered });
    await expect(modal.getByLabel("Crew names")).toHaveValue("");
    if (offered) await modal.getByLabel("Crew names").selectOption("Hide all");
    await closeModal(modal);
  }
});
