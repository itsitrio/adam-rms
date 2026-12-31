import fs from "fs";
import os from "os";
import path from "path";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { assign, newAsset, newProject } from "../projects";
import { dbQuery, expect, formData, newSession, type Params, type Session, succeeded, type Tenant, test } from "../tenants";

/**
 * Document numbers (src/common/libs/Documents/DocumentNumbers.php): one counter per business, a number per project and
 * type of document, a revision each time it's generated again. And the boxed document layouts (Ruled, Accent and Soft,
 * src/project/twigIncludes/pdfBlocks.twig), which print the number; the Current layout is covered by the other document specs.
 */

type Type = "quote" | "invoice" | "deliveryNote" | "changeOrder" | "callSheet";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
let folder: string;
function files(enabled: boolean) {
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', ?)", [enabled ? "Enabled" : "Disabled"]);
}

test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-documents-"));
  files(true);
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
});
test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
});
test.afterEach(({ tenants: { a, b } }) => {
  files(true);
  dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id IN (?, ?)", [a.instanceId, b.instanceId]);
});

async function settings(session: Session, values: Params) {
  expect((await session.api("/api/instances/editInstanceDocuments.php", values)).json, JSON.stringify(values)).toMatchObject({ result: true });
}
const url = (project: number, type: Type, options = "") => `/project/projectInvoice.php?id=${project}&type=${type}${options}`;

type Document = { id: number; prefix: string; number: number; revision: number; file: number | null; reserved: number };
const documents = (project: number, type: Type) => dbQuery<Document>(
  "SELECT documents_id id, documents_prefix prefix, documents_number number, documents_revision revision, s3files_id file, documents_reserved reserved FROM documents WHERE projects_id = ? AND documents_type = ? ORDER BY documents_id", [project, type]);
const counter = (t: Tenant) => dbQuery<{ n: number }>("SELECT instances_documentCounter n FROM instances WHERE instances_id = ?", [t.instanceId])[0].n;

/** What the page that makes the PDF was told: the version of the document and the number reserved for it */
async function open(session: Session, project: number, type: Type, options = "") {
  const page = await session.page(url(project, type, `&upload=true${options}`));
  expect(page.status).toBe(200);
  const sent = (name: string) => page.body.match(new RegExp(`formData\\.append\\("${name}", "([^"]*)"\\)`))![1];
  return { body: page.body, id: sent("documents_id"), version: sent("fileNumber") };
}
async function store(session: Session, project: number, type: Type, made: { id: string; version: string }) {
  const response = await session.request.post("/api/s3files/uploadProjectInvoice.php", {
    multipart: { file: { name: "document.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF-e2e") }, type, id: String(project), fileNumber: made.version, documents_id: made.id },
  });
  return { ...(await response.json()), status: response.status() };
}
async function generate(session: Session, project: number, type: Type) {
  const stored = await store(session, project, type, await open(session, project, type));
  expect(stored, `storing the ${type}`).toMatchObject({ result: true });
  return dbQuery<{ name: string }>("SELECT s3files_name name FROM s3files WHERE s3files_id = ?", [stored.response.id])[0].name;
}
const project = (session: Session, t: Tenant, day: string) => newProject(session, t, t.users.full.id, { start: `2037-${day} 09:00:00`, end: `2037-${day} 18:00:00` });

test("stored documents are numbered from one counter for the business, and keep their number when generated again", async ({ asA, playwright, tenants: { a, b, password } }) => {
  const [first, second] = [await project(asA, a, "01-05"), await project(asA, a, "01-06")];
  const start = counter(a);
  expect(await generate(asA, first, "quote")).toBe(`Q-${start + 1} - v1`);
  expect(await generate(asA, first, "quote")).toBe(`Q-${start + 1} R2 - v2`);
  expect(await generate(asA, first, "invoice")).toBe(`INV-${start + 2} - v1`);
  expect(await generate(asA, second, "quote")).toBe(`Q-${start + 3} - v1`);

  // Another business has a counter of its own
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(context, b.users.full.email, password);
  const startB = counter(b);
  expect(await generate(asB, await project(asB, b, "01-05"), "deliveryNote")).toBe(`DN-${startB + 1} - v1`);
  expect(counter(a)).toBe(start + 3);

  // The project's Documents tab shows the number, beside documents from before there were any
  dbQuery("INSERT INTO s3files (s3files_extension, s3files_path, s3files_storage, s3files_meta_size, s3files_meta_type, s3files_meta_subType, users_userid, s3files_original_name, s3files_filename, s3files_name, s3files_meta_public, instances_id) VALUES ('pdf', 'uploads/PROJECT_QUOTES', 'Local', 8, 21, ?, ?, 'quote.pdf', 'e2e-unnumbered', 'v0', 0, ?)", [first, a.users.full.id, a.instanceId]);
  const [old] = dbQuery<{ id: number }>("SELECT s3files_id id FROM s3files WHERE s3files_filename = 'e2e-unnumbered'");
  const page = (await asA.page(`/project/?id=${first}`)).body;
  expect(page).toContain(`Q-${start + 1} R2 - v2`);
  expect(page).toMatch(/>\s*v0\s/);
  expect(succeeded(await asA.api("/api/file/index.php", { f: old.id }))).toBe(true);

  // B can't confirm or see A's numbers
  const reserved = await open(asA, first, "quote");
  expect((await store(asB, first, "quote", reserved)).result).toBe(false);
  const ofB = await project(asB, b, "01-07");
  expect((await store(asB, ofB, "quote", reserved)).result).toBe(false);
  expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_meta_type = 21 AND s3files_meta_subType = ?", [ofB])).toHaveLength(0);
  expect(documents(first, "quote").at(-1)).toMatchObject({ revision: 3, reserved: 1 });
  await context.dispose();
});

test("only a document that is stored uses up a number", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await project(asA, a, "02-05");
  const start = counter(a);
  await settings(asA, { layout: "ruled" });
  expect((await asA.page(url(id, "quote", "&preview=1"))).body).toContain("Q-####");
  expect((await asA.page(url(id, "quote", "&draft=true"))).body).toContain("Q-DRAFT");
  files(false);
  expect((await asA.page(url(id, "quote", "&upload=true"))).body).not.toContain("Q-");
  files(true);
  dbQuery("UPDATE instances SET instances_storageEnabled = 0 WHERE instances_id = ?", [a.instanceId]);
  try {
    await asA.page(url(id, "quote", "&upload=true"));
  } finally {
    dbQuery("UPDATE instances SET instances_storageEnabled = 1 WHERE instances_id = ?", [a.instanceId]);
  }
  // Nor does anyone who may not see the project
  const actions = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].actions;
  const setActions = (value: string) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [value, a.positions.limited]);
  setActions(actions.split(",").filter((action) => action !== "PROJECTS:VIEW").join(","));
  try {
    await asLimitedA.page(url(id, "quote", "&upload=true"));
    expect((await store(asLimitedA, id, "quote", { id: "", version: "1" })).result).toBe(false);
  } finally {
    setActions(actions);
  }
  expect(documents(id, "quote")).toHaveLength(0);
  expect(counter(a)).toBe(start);

  // One that was never stored gives its number to the next, and a number can't be stored twice
  const abandoned = await open(asA, id, "quote");
  const made = await open(asA, id, "quote");
  expect(made.id).toBe(abandoned.id);
  expect((await store(asA, id, "invoice", made)).result, "as another type").toBe(false);
  expect((await store(asA, a.projectId, "quote", made)).result, "for another project").toBe(false);
  expect((await store(asA, id, "quote", made)).result).toBe(true);
  expect((await store(asA, id, "quote", abandoned)).result, "a second time").toBe(false);
  expect(documents(id, "quote")).toEqual([{ id: Number(made.id), prefix: "Q-", number: start + 1, revision: 1, file: expect.any(Number), reserved: 0 }]);
  expect((await asA.page(url(id, "quote", "&preview=1"))).body, "a preview of the next one").toContain(`Q-${start + 1} R2`);
  expect(documents(id, "quote")).toHaveLength(1);
});

test("the prefix and the reference pattern are the business's own", async ({ asA, tenants: { a } }) => {
  const id = await project(asA, a, "03-05");
  const number = counter(a) + 1;
  await settings(asA, { prefix_quote: "EST", prefix_invoice: "", reference_quote: "{project}/{version}", reference_deliveryNote: "{prefix}{number}/{project}/{version}" });
  const body = async (type: Type) => (await open(asA, id, type)).body.replace(/\\u002[DF]/g, (c) => (c.endsWith("D") ? "-" : "/")).replace(/\\\//g, "/");
  expect(await body("quote"), "a pattern from before there were numbers").toContain(`"${id}/1"`);
  expect(await body("deliveryNote")).toContain(`"DN-${number + 1}/${id}/1"`);
  expect(await body("invoice"), "the Current layout prints the version unless told otherwise").toContain('text: "v1"');
  expect(await generate(asA, id, "quote")).toBe(`EST${number} - v1`);
  // A new prefix is for new documents
  await settings(asA, { prefix_quote: "Q26-" });
  expect(await generate(asA, id, "quote")).toBe(`Q26-${number} R2 - v2`);
  expect(documents(id, "quote").map((document) => document.prefix)).toEqual(["EST", "Q26-"]);
  expect(await generate(asA, id, "invoice")).toBe(`${number + 2} - v1`);
  expect((await asA.api("/api/instances/editInstanceDocuments.php", { layout: "fancy" })).json).toMatchObject({ result: false });
});

test("a long quote keeps its headings, signature and bearings from page to page", async ({ page, asA, tenants: { a, password } }) => {
  const id = await project(asA, a, "04-07");
  dbQuery("UPDATE projects SET projects_name = 'Long project', clients_id = ? WHERE projects_id = ?", [a.clientId, id]);
  for (let i = 0; i < 45; i++) dbQuery("INSERT INTO payments (payments_amount, payments_quantity, payments_type, payments_date, payments_supplier, payments_comment, projects_id) VALUES (1000, 1, 2, '2037-01-01 00:00:00', 'Supplier Ltd', ?, ?)", [`Sale line ${i}`, id]);
  const sentence = "The client confirmed the final floor plan and payment is due within thirty days of the invoice. ";
  const cover = ["# Proposal", "===", ...Array.from({ length: 12 }, (_, i) => [`## Section ${i + 1}`, sentence.repeat(4 + (i % 4)), "", `### Part ${i + 1}.1`, sentence.repeat(3), ""]).flat()].join("\n");
  const terms = dbQuery<{ terms: string }>("SELECT instances_quoteTerms terms FROM instances WHERE instances_id = ?", [a.instanceId])[0].terms;
  dbQuery("UPDATE instances SET instances_quoteTerms = ? WHERE instances_id = ?", [`## Acceptance\n${sentence.repeat(3)}\n\nBy signing below you accept these terms.`, a.instanceId]);
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.addInitScript(capturePdf);

  /** Where everything was printed: each piece of text with its page and how far down it, and each page's header */
  const laidOut = async (options: string) => {
    await page.goto(url(id, "quote", `&preview=1&sales=on&finance=on&prices=on${options}`), { waitUntil: "load" });
    await page.waitForSelector("body[data-preview-bytes]", { state: "attached" });
    return page.evaluate(() => {
      const pieces: { text: string; page: number; top: number; heading: boolean }[] = [];
      const flat = (text: any): string => (Array.isArray(text) ? text.map(flat).join("") : typeof text === "object" && text ? flat(text.text) : String(text ?? ""));
      let signedWith = "";
      const walk = (node: any, inside?: any) => {
        if (Array.isArray(node)) return node.forEach((each) => walk(each, inside));
        if (!node || typeof node !== "object") return;
        // The lines to sign are in one piece, which pdfmake won't split, with what is above them
        if (node.signature && inside?.unbreakable && inside.stack?.[1] === node) signedWith = JSON.stringify(inside.stack[0], (key, value) => (key.startsWith("_") || key === "positions" ? undefined : value));
        if (node.text !== undefined && node.positions?.length && flat(node.text).trim() !== "") pieces.push({ text: flat(node.text), page: node.positions[0].pageNumber, top: node.positions[0].top, heading: !!node.headlineLevel });
        for (const key of ["stack", "columns", "ul", "ol", "table", "body"]) if (node[key] !== undefined) walk(node[key], node);
      };
      walk((window as any).pdfDefinition.content);
      return { pieces, signedWith, headers: (window as any).pdfHeaders as Record<number, string> };
    });
  };
  const pageOf = (pieces: { text: string; page: number }[], text: string) => pieces.find((piece) => piece.text.startsWith(text))?.page;
  try {
    for (const layout of ["ruled", "current"]) {
      await settings(asA, { layout, cover_quote: cover, coverLayout: "custom", coverAlign: "left", signature_quote: "Accepted By", firstPage: "false" });
      const { pieces, headers, signedWith } = await laidOut("&coverPage=on&paymentTerms=on");
      const pages = Math.max(...pieces.map((piece) => piece.page));
      // No heading is the last thing on its page
      const headings = pieces.filter((piece) => piece.heading);
      expect(headings.length, layout).toBeGreaterThanOrEqual(24);
      for (const heading of headings) expect(pieces.some((piece) => piece.page === heading.page && piece.top > heading.top), `${layout}: "${heading.text}" has text under it on page ${heading.page}`).toBe(true);
      // Every page after the cover's first has the header, with the document's number beside the client and project
      expect(headers[1], layout).toBe("null");
      for (let number = 2; number <= pages; number++) expect(headers[number], `${layout} page ${number}`).toMatch(/ - Long project.*Q-####/);
      // The quote's own pages after its first start by saying what they carry on, and no others do
      const [first, last] = [pageOf(pieces, "Sale line 0")!, pageOf(pieces, "Printed name")!];
      expect(last, layout).toBeGreaterThan(first);
      for (let number = 2; number <= pages; number++) expect(headers[number].includes("Q-#### (continued)"), `${layout} page ${number}`).toBe(number > first && number <= last);
      expect(headers[last], layout).toContain("Long project");
      // The lines to sign are on the page of the text they sign for
      expect(pageOf(pieces, "Accepted By"), layout).toBe(pageOf(pieces, "By signing below"));
      expect(pageOf(pieces, "Printed name"), layout).toBe(pageOf(pieces, "Accepted By"));
      expect(signedWith, layout).toContain("By signing below");
    }
    // And on the page of the total when there is no text between them
    const { pieces, signedWith } = await laidOut("");
    expect(signedWith).toContain("Grand Total");
    expect(pageOf(pieces, "Accepted By")).toBe(pageOf(pieces, "Grand Total"));
    expect(pageOf(pieces, "Title")).toBe(pageOf(pieces, "Grand Total"));
  } finally {
    dbQuery("UPDATE instances SET instances_quoteTerms = ? WHERE instances_id = ?", [terms, a.instanceId]);
  }
});

/** A project with everything a document can print: two assets of one type (one discounted) and one of another, a line from each ledger and a payment */
async function fullProject(session: Session, t: Tenant) {
  const id = await project(session, t, "04-05");
  dbQuery("UPDATE projects SET projects_name = 'Styled project', clients_id = ?, locations_id = ?, projects_invoiceNotes = 'Bring the long cables', projects_dates_use_start = '2037-04-05 12:00:00', projects_dates_use_end = '2037-04-05 17:00:00' WHERE projects_id = ?", [t.clientId, t.locationId, id]);
  const assets: number[] = [];
  for (let i = 0; i < 2; i++) {
    assets.push(await newAsset(session, t));
    expect((await assign(session, t, id, assets[i])).json).toMatchObject({ result: true });
  }
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_discount = 50, assetsAssignments_comment = 'Handle with care' WHERE projects_id = ? AND assets_id = ?", [id, assets[0]]);
  for (const [type, amount, quantity, comment] of [[1, 500, 1, "Deposit"], [2, 250, 4, "Gaffer tape"], [3, 3000, 1, "Hired generator"], [4, 2000, 2, "Stage hand"]] as const) {
    dbQuery("INSERT INTO payments (payments_amount, payments_quantity, payments_type, payments_date, payments_supplier, payments_comment, projects_id) VALUES (?, ?, ?, '2037-01-01 00:00:00', 'Supplier Ltd', ?, ?)", [amount, quantity, type, comment, id]);
  }
  return { id, tags: dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id IN (?, ?) ORDER BY assets_id", assets).map((asset) => asset.tag) };
}

/** The definition is captured as it's handed to pdfmake, which changes it while making the PDF */
function capturePdf() {
  let pdfMake: any;
  Object.defineProperty(window, "pdfMake", { configurable: true, get: () => pdfMake, set: (value) => {
    const createPdf = value.createPdf;
    value.createPdf = (definition: any, ...rest: any[]) => {
      (window as any).pdfContent = JSON.stringify(definition.content);
      // And kept as pdfmake leaves it, with where each piece was printed and what each page's header said
      const header = definition.header, headers: Record<number, string> = {};
      definition.header = (page: number, ...more: any[]) => {
        const made = header(page, ...more);
        headers[page] = JSON.stringify(made, (key, value) => (key.startsWith("_") || key === "positions" ? undefined : value)) ?? "";
        return made;
      };
      Object.assign(window, { pdfDefinition: definition, pdfHeaders: headers });
      return createPdf.call(value, definition, ...rest);
    };
    pdfMake = value;
  } });
}

/** Everything printed by the PDF a page makes, in order, with | between pieces - once pdfmake has made the PDF without an error */
async function printed(page: Page, address: string) {
  await page.goto(address, { waitUntil: "load" });
  await page.waitForSelector("body[data-preview-bytes]", { state: "attached" });
  return page.evaluate(() => {
    const found: string[] = [];
    const walk = (node: any) => {
      if (typeof node === "string") found.push(node);
      else if (Array.isArray(node)) node.forEach(walk);
      else if (node && typeof node === "object") for (const key of ["text", "stack", "columns", "table", "body"]) if (node[key] !== undefined) walk(node[key]);
    };
    walk(JSON.parse((window as any).pdfContent));
    return found.filter((text) => text !== "").join("|");
  });
}

test("quotes, invoices and delivery notes can be made in each of the boxed layouts", async ({ page, asA, tenants: { a, password } }) => {
  const { id, tags } = await fullProject(asA, a);
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.addInitScript(capturePdf);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("dialog", async (dialog) => { errors.push(dialog.message()); await dialog.dismiss(); });

  const details = "&preview=1&clientAddress=on&ourAddress=on&pmdetails=on&venue=on&invoiceNotes=on&assets=on&masses=on&totalmass=on&totalvalue=on&subHires=on&sales=on&staff=on&paymentTerms=on";
  const money = "&finance=on&prices=on&discounts=on";
  const text: Record<string, string> = {};
  for (const [layout, accent] of [["ruled", ""], ["accent", "#2b0078"], ["soft", ""]]) {
    await settings(asA, { layout, accentColour: accent, signature_quote: "Accepted by", mailPaymentsTo: "main" });
    text[`${layout} quote`] = await printed(page, url(id, "quote", details + money));
    text[`${layout} invoice`] = await printed(page, url(id, "invoice", `${details}${money}&dueDate=on&paymentStamp=on&coverPage=on`));
    text[`${layout} deliveryNote`] = await printed(page, url(id, "deliveryNote", `${details}${money}&showAll=on&comments=on&checkboxes=on`));
  }
  expect(errors).toEqual([]);
  // The styles only differ in how they look
  for (const type of ["quote", "invoice", "deliveryNote"]) {
    expect(text[`accent ${type}`]).toBe(text[`ruled ${type}`]);
    expect(text[`soft ${type}`]).toBe(text[`ruled ${type}`]);
  }

  // One day at £10.00 each, one of them half price. The payment received (£5.00) isn't mentioned or taken off
  const quote = text["ruled quote"];
  expect(quote).toMatch(/\|Quotation\|Quotation Number: Q-####\|Styled project\|Client\|/);
  for (const piece of [
    "|Venue|", "|Deliver|Start|Finish|Pickup|", "|Terms|", "|30 days|", "|Notes|Bring the long cables|", "|Qty|Description|Weight|Price|Price Extended|After Disc|",
    "|2.00kg|£10.00|£20.00|£15.00|", "|Hired generator|£30.00|£30.00|£30.00|", "|4|Gaffer tape|£2.50|£10.00|£10.00|", "|2|Stage hand|£20.00|£40.00|£40.00|",
    "|Equipment Subtotal|£20.00|Discounts|-£5.00|Equipment Total|£15.00|Subrental Items|£30.00|Sales|£10.00|Staff|£40.00|Grand Total|£95.00|", "|Accepted by|Date",
  ]) expect(quote).toContain(piece);

  expect(quote).not.toContain("Payments Received");

  const invoice = text["ruled invoice"];
  expect(invoice, "the cover page").toContain("Prepared for");
  for (const piece of ["|Bill To|", "|Mail payments to|", "|Invoice Date|Payment Due|", "|Subtotal|£95.00|Payments Received to Date|-£5.00|Grand Total Outstanding|£90.00"]) expect(invoice).toContain(piece);

  const note = text["ruled deliveryNote"];
  expect(note, "no prices on a delivery note").not.toContain("£1");
  for (const piece of ["|Client|", "|Deliver To|", "|Qty|Description|Asset Tags|Notes|Weight|Out|In|", "Handle with care|2.00kg|", "|Total Items|7|Total Weight|2.00kg", "|Received by|Date and time|Returned to|Date and time"]) expect(note).toContain(piece);
  for (const tag of tags) expect(note).toContain(tag);

  // With its sub-projects: a summary page, then each project under the one document number
  const child = await project(asA, a, "04-06");
  dbQuery("UPDATE projects SET projects_name = 'Styled sub-project', projects_parent_project_id = ? WHERE projects_id = ?", [id, child]);
  const combined = await printed(page, url(id, "quote", `${details}${money}&subProjects=on`));
  expect(combined).toContain("Quotation Summary");
  expect(combined.split("Quotation Number: Q-####"), "a heading for each project").toHaveLength(3);
  expect(combined).toContain("Quotation Number: Q-####|Styled sub-project|");

  // Asked to show the payments received, a quote takes them off as an invoice does - in the Current layout too
  const withPayments = `${details}${money}&paymentsReceived=on`;
  expect(await printed(page, url(id, "quote", withPayments))).toContain("|Staff|£40.00|Subtotal|£95.00|Payments Received to Date|-£5.00|Grand Total Outstanding|£90.00|");
  const summary = await printed(page, url(id, "quote", `${withPayments}&subProjects=on`));
  expect(summary).toContain("|Total|Received|Outstanding|");
  await settings(asA, { layout: "current" });
  expect(await printed(page, url(id, "quote", withPayments))).toContain("|SubTotal|£95.00|Payments Received to Date|-£5.00|Grand Total Outstanding|£90.00|");
  const current = await printed(page, url(id, "quote", details + money));
  expect(current).toContain("|Grand Total|£95.00|");
  expect(current).not.toContain("Payments Received");

  // The prices after discounts have a column only if something printed is discounted, or they are the only prices. Under a heading, whose total goes across the columns
  expect(current).toContain("|Price £|After Disc £|");
  const setDiscount = (value: number, hidden = 0) => dbQuery("UPDATE assetsAssignments SET assetsAssignments_discount = ?, assetsAssignments_hidden = ? WHERE projects_id = ? AND assetsAssignments_comment = 'Handle with care'", [value, hidden, id]);
  dbQuery("INSERT INTO projectsQuoteSections (projects_id, projectsQuoteSections_name) VALUES (?, 'Lighting')", [id]);
  const [section] = dbQuery<{ id: number }>("SELECT projectsQuoteSections_id id FROM projectsQuoteSections WHERE projects_id = ?", [id]);
  dbQuery("INSERT INTO projectsQuoteAllocations (projectsQuoteSections_id, assetsAssignments_id, projectsQuoteAllocations_quantity) SELECT ?, assetsAssignments_id, 1 FROM assetsAssignments WHERE projects_id = ?", [section.id, id]);
  const discounted = await printed(page, url(id, "quote", details + money));
  expect(discounted).toContain("|Lighting Total|£20.00|£15.00|");
  setDiscount(0);
  const plain = await printed(page, url(id, "quote", details + money));
  expect(plain).toContain("|Lighting Total|£20.00|");
  expect(plain).not.toContain("Lighting Total|£20.00|£");
  expect(plain).not.toContain("After Disc");
  expect(await printed(page, url(id, "quote", `${details}&finance=on&discounts=on`))).toContain("|After Disc £|");
  await settings(asA, { layout: "ruled" });
  const boxed = await printed(page, url(id, "quote", details + money));
  expect(boxed).toContain("|Qty|Description|Weight|Price|Price Extended|Lighting|");
  expect(boxed).toMatch(/\|2\.00kg\|£10\.00\|£20\.00\|(\s*\|)*Lighting Total\|£20\.00\|/);
  setDiscount(50, 1); // A discount on a line that isn't printed
  expect((await asA.page(url(id, "quote", details + money))).body).not.toContain("After Disc");
  setDiscount(50);

  // Each option still decides what is printed
  const bare = await printed(page, url(id, "quote", "&preview=1"));
  for (const piece of ["Venue", "£", "Stage hand", "Weight", "Account Manager", "Bring the long cables"]) expect(bare).not.toContain(piece);

  // The generate form starts a delivery note with the columns made for it, and a quote without them
  for (const [name, checked] of [["Delivery Note", true], ["Quote", false]] as const) {
    await page.goto(`/project/?id=${id}`, { waitUntil: "domcontentloaded" });
    await page.locator('.nav-link[href="#file-view"]').click();
    await page.getByRole("button", { name: `Create ${name}`, exact: true }).click();
    await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${name}`);
    for (const option of ["showAll", "comments", "checkboxes"]) await expect(page.locator(`#pdfGenerateModal input[name="${option}"]`), `${name}: ${option}`).toBeChecked({ checked });
    // Showing payments received is offered on quotes only, and is off until it's chosen
    const paymentsReceived = page.locator('#pdfGenerateModal input[name="paymentsReceived"]');
    await expect(paymentsReceived).toBeVisible({ visible: name === "Quote" });
    await expect(paymentsReceived).not.toBeChecked();
  }
  // Saved as the default for quotes, it starts ticked on them and nowhere else
  await settings(asA, { defaultsType: "quote", defaults: { paymentsReceived: "true" } });
  await page.reload({ waitUntil: "domcontentloaded" });
  await page.locator('.nav-link[href="#file-view"]').click();
  await page.getByRole("button", { name: "Create Quote", exact: true }).click();
  await expect(page.locator('#pdfGenerateModal input[name="paymentsReceived"]')).toBeChecked();
  expect(errors).toEqual([]);
});

test("a delivery note can leave out who prepared it", async ({ page, asA, tenants: { a, password } }) => {
  const id = await project(asA, a, "04-07");
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.addInitScript(capturePdf);
  await settings(asA, { layout: "ruled" });
  expect(await printed(page, url(id, "deliveryNote", "&preview=1&preparedBy=on"))).toContain(`|Prepared by|Date|Status|Full ${a.marker} user|`);
  expect(await printed(page, url(id, "deliveryNote", "&preview=1"))).not.toMatch(/Prepared by|Full /);

  const option = page.locator('#pdfGenerateModal input[name="preparedBy"]');
  const generate = async (name: string) => {
    await page.goto(`/project/?id=${id}`, { waitUntil: "domcontentloaded" });
    await page.locator('.nav-link[href="#file-view"]').click();
    await page.getByRole("button", { name: `Create ${name}`, exact: true }).click();
    await expect(page.locator("#pdfGenerateModal .modal-title")).toHaveText(`Create ${name}`);
  };
  // Only a delivery note says who prepared it, and does unless told not to
  await generate("Quote");
  await expect(option).toBeHidden();
  await expect(option).not.toBeChecked();
  await generate("Delivery Note");
  await expect(option).toBeVisible();
  await expect(option).toBeChecked();

  // Left off by default for the whole business
  await option.uncheck();
  await page.locator("#pdfSaveDefaults").click();
  await expect(page.locator("#pdfSaveDefaults")).not.toHaveText("Save these options as the default for everyone");
  await generate("Delivery Note");
  await expect(option).not.toBeChecked();

  // The Current layout never prints it, so doesn't offer it
  await settings(asA, { layout: "current" });
  await generate("Delivery Note");
  await expect(option).toHaveCount(0);
});

test("change orders and call sheets can be made in every layout", async ({ page, asA, tenants: { a, password } }) => {
  const { id } = await fullProject(asA, a);
  await generate(asA, id, "quote");
  expect((await asA.api("/api/projects/documents/setStatus.php", { documents_id: documents(id, "quote")[0].id, status: "accepted", date: "2037-01-01", name: "Client" })).json).toMatchObject({ result: true });
  dbQuery("UPDATE payments SET payments_quantity = 5 WHERE projects_id = ? AND payments_type = 2", [id]);
  expect((await asA.api("/api/projects/crew/assign.php", { formData: formData({ projects_id: id, crewAssignments_role: "Rigger", crewAssignments_start: "2037-04-05T09:00", crewAssignments_end: "2037-04-05T17:00" }), users: ["Crew One"] })).json).toMatchObject({ result: true });
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.addInitScript(capturePdf);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  const text: Record<string, string> = {};
  expect((await store(asA, id, "invoice", await open(asA, id, "invoice", "&invoiceKind=deposit&invoiceAmount=10.00"))).result).toBe(true);
  for (const layout of ["ruled", "current", "accent", "soft"]) {
    await settings(asA, { layout });
    for (const type of ["changeOrder", "callSheet"] as const) {
      const made = await printed(page, url(id, type, "&preview=1&vacancies=on"));
      expect(made, `${layout} ${type}`).toBe(text[type] ??= made);
    }
    const partial = await printed(page, url(id, "invoice", "&preview=1&invoiceKind=percent&invoicePercent=50&projectAccount=on&previouslyInvoiced=on&notYetInvoiced=on&paymentStamp=on"));
    for (const piece of ["|Partial Invoice|", "|Balance Due|", "|Project Account|", "|Previously Invoiced|", "|Not Yet Invoiced|"]) expect(partial, layout).toContain(piece);
  }
  expect(errors).toEqual([]);
  for (const piece of ["|Change Order Number: CO-####|", "|4 to 5|Gaffer tape|", "|£10.00|£12.50|+£2.50|", "|Previous Contract Total|£95.00|Net Change|+£2.50|Revised Contract Total|£97.50|Approved by|Date"]) expect(text.changeOrder).toContain(piece);
  expect(text.callSheet).toContain("|Rigger|Crew One");
  expect(text.callSheet).not.toContain("£");
});

test("a business's own wording for subrentals is used on the Finance tab, documents and reports", async ({ asA, tenants: { a } }) => {
  const { id } = await fullProject(asA, a);
  const quoteBody = async () => (await asA.page(url(id, "quote", "&subHires=on&finance=on"))).body;
  const finance = async () => (await asA.page(`/project/?id=${id}`)).body;
  const report = async () => (await asA.page("/reports/report.php?report=revenue-trend&format=csv")).body;

  let body = await finance();
  for (const piece of ['<h3 class="card-title">Subrentals</h3>', ">Add Subrental</a>", '<label class="form-check-label">Subrentals</label>']) expect(body).toContain(piece);
  body = await quoteBody();
  expect(body).toContain('text: "Subrental Items"');
  expect(body).toContain('text: "Subrentals"');
  expect(await report()).toContain("Subrental");
  expect((await asA.page("/instances/configuration/invoices.php")).body).toMatch(/name="label_additionalHires"[^>]*placeholder="Subrental Items"/);

  await settings(asA, { label_additionalHires: "Cross <b>Hire" });
  body = await finance();
  for (const piece of ['<h3 class="card-title">Cross &lt;b&gt;Hire</h3>', ">Add Cross &lt;b&gt;Hire</a>", '<label class="form-check-label">Cross &lt;b&gt;Hire</label>']) expect(body).toContain(piece);
  expect(body).not.toContain("Cross <b>");
  expect(body).not.toContain("Subrental");
  body = await quoteBody();
  // The section's heading and its line in the totals
  expect(body.split('text: "Cross \\u003Cb\\u003EHire"')).toHaveLength(3);
  expect(body).not.toContain("Subrental");
  expect(await report()).toContain("Cross <b>Hire");
  expect(await report()).not.toContain("Subrental");
});
