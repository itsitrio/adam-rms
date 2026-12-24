import crypto from "crypto";
import fs from "fs";
import os from "os";
import path from "path";
import type { APIRequestContext } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { startSmtp } from "../smtp";
import { dbQuery, expect, type Params, type Session, snapshot, test } from "../tenants";

/**
 * Emailing a purchase order (api/purchaseOrders/send.php and its dialog on purchaseOrder.php), and the page where a vendor
 * confirms it (public/purchaseOrder.php). The app sends to a mail server these tests run (smtp.ts).
 */

let smtp: Awaited<ReturnType<typeof startSmtp>>;
let folder: string;
const FILES = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
const filesOn = () => dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled'), ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
const filesOff = () => dbQuery(`DELETE FROM config WHERE config_key IN (${FILES.map(() => "?").join(",")})`, FILES);
test.beforeAll(async () => {
  smtp = await startSmtp();
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-purchase-order-emails-"));
});
test.beforeEach(() => {
  smtp.config();
  smtp.refuse("");
  smtp.mails.length = 0;
  filesOn();
});
/** The purchase orders these tests make are put away, so the first page of the list stays the seeded one */
test.afterEach(({ tenants: { a, b } }) => {
  for (const t of [a, b]) {
    dbQuery("UPDATE purchaseOrders SET purchaseOrders_deleted = 1 WHERE instances_id = ? AND purchaseOrders_id NOT IN (?, ?)", [t.instanceId, t.purchaseOrderId, t.subrentalOrderId]);
    dbQuery("UPDATE instances SET instances_config_documents = NULL WHERE instances_id = ?", [t.instanceId]);
  }
});
test.afterAll(async () => {
  smtp.unconfig();
  filesOff();
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
  await smtp.stop();
});

const PDF = Buffer.from("%PDF-1.3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
const api = (session: Session, endpoint: string, params: Params) => session.api(`/api/purchaseOrders/${endpoint}.php`, params);
async function ok(session: Session, endpoint: string, params: Params) {
  const response = await api(session, endpoint, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
type Made = { id: number; number: string };
async function create(session: Session, values: Params = {}, status: string | null = "issued"): Promise<Made> {
  const made = await ok(session, "new", {
    purchaseOrders_type: "labor", purchaseOrders_payeeName: "Email spec", purchaseOrders_payeeEmail: "vendor@example.com", purchaseOrders_internalNotes: "INTERNAL margin", ...values,
    lines: JSON.stringify([{ quantity: "2", timeQuantity: "10", rate: "45", unit: "hour", description: "Rigger", subrows: [{ description: "Meal break" }] }]),
  });
  if (status) await ok(session, "status", { purchaseOrders_id: made.purchaseOrders_id, status });
  return { id: made.purchaseOrders_id, number: made.number };
}
const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM purchaseOrders WHERE purchaseOrders_id = ?", [id])[0];
const emails = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM purchaseOrderEmails WHERE purchaseOrders_id = ? ORDER BY purchaseOrderEmails_id", [id]);
const history = (id: number) => dbQuery<{ text: string }>("SELECT auditLog_actionData text FROM auditLog WHERE auditLog_actionTable = 'purchaseOrders' AND auditLog_targetID = ? ORDER BY auditLog_id", [id]).map((event) => event.text);
/** Sends it. `file` is the PDF the browser would have made, or null for none */
async function send(session: Session, id: number, values: Record<string, string> = {}, file: Buffer | null = PDF) {
  const response = await session.request.post("/api/purchaseOrders/send.php", {
    multipart: {
      purchaseOrders_id: String(id), documents_id: String(row(id).documents_id), to: "vendor@example.com", subject: "Your order", message: "Please see attached.", ...values,
      ...(file ? { file: { name: "document.pdf", mimeType: "application/pdf", buffer: file } } : {}),
    },
  });
  const body = await response.text();
  return body.startsWith("{") ? JSON.parse(body) : { result: false, body };
}
const settings = (session: Session, values: Params) => session.api("/api/instances/editInstanceDocuments.php", values);
/** Sends it and returns the link in the email */
async function sendLink(session: Session, id: number) {
  expect(await send(session, id)).toMatchObject({ result: true });
  return smtp.mails.at(-1)!.text.match(/https?:\S+/)![0];
}
const answer = (request: APIRequestContext, link: string, form: Record<string, string>) => request.post(link, { form, maxRedirects: 0 });

test("a purchase order is emailed with its PDF, and its history, page and list say so", async ({ asA, tenants: { a } }) => {
  const { id, number } = await create(asA);
  // Without a PDF there is nothing to send, and what is sent has to be one
  expect(await send(asA, id, {}, null)).toMatchObject({ result: false, error: { code: "PDF-NEEDED" } });
  for (const notPdf of ["<html><script>alert(1)</script>", "%PDF-1.3 but it stops"]) expect(await send(asA, id, {}, Buffer.from(notPdf))).toMatchObject({ result: false, error: { message: "The file isn't a PDF" } });
  for (const [to, message] of [["", "Enter an email address"], ["nobody", '"nobody" isn\'t an email address'], [Array.from({ length: 21 }, (_, i) => `v${i}@example.com`).join(","), "up to 20 addresses"]]) {
    expect((await send(asA, id, { to })).error.message).toContain(message);
  }
  expect((await send(asA, id, { documents_id: String(a.purchaseOrderDocumentId) })).error.message).toContain("has been changed since");
  expect(smtp.mails).toEqual([]);

  // A subject can't add headers of its own
  expect(await send(asA, id, { to: "vendor@example.com; Second@example.com,vendor@example.com", cc: "boss@example.com, VENDOR@example.com", subject: "Café <order>\r\nBcc: x@example.com", message: "Line 1\n<b>Line 2</b> é" })).toMatchObject({ result: true });
  const [mail] = smtp.mails;
  expect(mail.recipients).toEqual(["vendor@example.com", "Second@example.com", "boss@example.com"]);
  expect(mail.headers).toMatchObject({ to: "vendor@example.com, Second@example.com", cc: "boss@example.com", subject: "Café <order> Bcc: x@example.com" });
  expect(mail.headers.from).toContain(a.marker);
  expect(mail.headers["reply-to"]).toContain(`<${a.users.full.email}>`);
  expect(mail.headers.bcc).toBeUndefined();
  expect(mail.text.replace(/\r/g, "").trim()).toBe("Line 1\n<b>Line 2</b> é");
  expect(mail.html).toContain("&lt;b&gt;Line 2&lt;/b&gt; é");
  expect(mail.attachments).toEqual([{ name: `${number} - Email spec.pdf`, type: "application/pdf", data: PDF }]);
  // The link to confirm it is off unless the business turns it on
  expect(mail.html + mail.text).not.toContain("/public/");

  const [email] = emails(id);
  expect(email).toMatchObject({ documents_id: row(id).documents_id, users_userid: a.users.full.id, purchaseOrderEmails_to: "vendor@example.com, Second@example.com", purchaseOrderEmails_cc: "boss@example.com", purchaseOrderEmails_tokenHash: null });
  expect(email.purchaseOrderEmails_sent).not.toBeNull();
  expect(history(id).slice(-2)).toEqual([`Generated ${number}`, `Sent ${number} to vendor@example.com, Second@example.com, cc boss@example.com`]);
  const page = (await asA.page(`/purchaseOrder.php?id=${id}`)).body;
  expect(page).toMatch(/id="poSentTo">.*Sent .* to vendor@example.com, Second@example.com</);
  expect((await asA.page("/purchaseOrders.php")).body).toMatch(new RegExp(`data-purchase-order-id="${id}"[\\s\\S]*?class="badge badge-secondary poSent" title="Sent [^"]* to vendor@example.com`));

  // The stored PDF is sent again as it is, until something changes
  expect(await send(asA, id, {}, null)).toMatchObject({ result: true });
  expect(smtp.mails[1].attachments[0].data).toEqual(PDF);
  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_terms: "Net 45" });
  expect(await send(asA, id, {}, null)).toMatchObject({ error: { code: "PDF-NEEDED" } });
  expect((await asA.page(`/purchaseOrder.php?id=${id}`)).body).toContain(`That was ${number}, not ${number} R2.`);
});

test("only someone who can issue purchase orders can send one, only their own business's, and not a draft", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const { id } = await create(asA);
  const before = [snapshot(a.instanceId), snapshot(b.instanceId)];
  const position = dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].actions;
  try {
    // Even with every other permission for purchase orders
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [`${position},PURCHASE_ORDERS:VIEW,PURCHASE_ORDERS:CREATE,PURCHASE_ORDERS:EDIT,PURCHASE_ORDERS:DELETE`, a.positions.limited]);
    expect(await send(asLimitedA, id)).toMatchObject({ result: false, body: "404" });
    expect((await asLimitedA.page(`/purchaseOrder.php?id=${id}`)).body).not.toContain("poSend");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [position, a.positions.limited]);
  }
  expect(await send(asA, b.purchaseOrderId)).toMatchObject({ result: false, body: "404" });
  expect((await send(asA, a.purchaseOrderId)).error.message).toContain("Issue the purchase order");
  expect([snapshot(a.instanceId), snapshot(b.instanceId)]).toEqual(before);
  expect(smtp.mails).toEqual([]);
});

test("with file storage off the PDF is sent without being kept", async ({ asA, request }) => {
  filesOff();
  await settings(asA, { poConfirmLink: "true" });
  const { id, number } = await create(asA);
  expect(await send(asA, id)).toMatchObject({ result: true });
  expect(smtp.mails[0].attachments[0].data).toEqual(PDF);
  expect(emails(id)[0].s3files_id).toBeNull();
  expect(dbQuery("SELECT s3files_id FROM s3files WHERE s3files_meta_type = 23 AND s3files_meta_subType = ?", [id])).toEqual([]);
  expect(history(id).at(-1)).toBe(`Sent ${number} to vendor@example.com`);
  // The page to confirm it has no PDF to download
  const link = smtp.mails[0].text.match(/https?:\S+/)![0];
  const opened = await request.get(link);
  expect(opened.status()).toBe(200);
  expect(await opened.text()).toContain("Rigger");
  expect(await opened.text()).not.toContain("Download PDF");
  expect((await request.get(`${link}&pdf=1`)).status()).toBe(404);
});

test("an email that can't be sent says why, and isn't recorded as sent", async ({ asA }) => {
  await settings(asA, { poConfirmLink: "true" });
  const { id } = await create(asA);
  smtp.refuse("550 5.1.1 No such mailbox here");
  const refused = await send(asA, id);
  expect(refused.error.code).toBe("EMAIL-FAILED");
  expect(refused.error.message).toContain("No such mailbox here");
  expect(emails(id)[0]).toMatchObject({ purchaseOrderEmails_sent: null, purchaseOrderEmails_tokenHash: null });
  expect(history(id).filter((event) => event.startsWith("Sent"))).toEqual([]);

  // Where the server can't send emails the page says so instead of offering it
  for (const [key, value, message] of [["EMAILS_SMTP_SERVER", "", "The email settings on this server"], ["EMAILS_ENABLED", "Disabled", "is turned off"]]) {
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
    expect((await send(asA, id)).error).toMatchObject({ code: "EMAIL-UNAVAILABLE", message: expect.stringContaining(message) });
    const page = (await asA.page(`/purchaseOrder.php?id=${id}`)).body;
    expect(page).toContain(message);
    expect(page).not.toContain('id="poSend"');
  }
});

test("a draft is issued and sent from its page, with the business's own wording and a PDF made there", async ({ page, asA, tenants: { a, password } }) => {
  await settings(asA, { poEmailSubject: "{business}: {number}", poEmailMessage: "Hi {contact},\n\nJob: {project}\nNeeded: {requiredBy}\n{document} for {vendor}, {total}, {documentNumber}\n{sender}", poQuoteEmailMessage: "" });
  const { id, number } = await create(asA, { purchaseOrders_payeeContact: "Sam", projects_id: a.projectId }, null);
  const quote = await create(asA, {}, "quoteRequested");
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));

  await page.goto(`/purchaseOrder.php?id=${id}`, { waitUntil: "load" });
  await page.locator("#poSend").click();
  await expect(page.locator("#poSendTo")).toHaveValue("vendor@example.com");
  const name = dbQuery<{ name: string }>("SELECT instances_name name FROM instances WHERE instances_id = ?", [a.instanceId])[0].name;
  await expect(page.locator("#poSendSubject")).toHaveValue(`${name}: ${number}`);
  // Nothing is needed by a date, so that line is left out
  await expect(page.locator("#poSendMessage")).toHaveValue(new RegExp(`^Hi Sam,\\n\\nJob: ${a.marker} project\\nLabor Purchase Order for Email spec, £900\\.00, ${number}\\n\\S.*$`));
  smtp.refuse("550 Mailbox full");
  await page.locator("#poSendSave").click();
  await expect(page.locator("#poSendError")).toContainText("The purchase order was issued, but it hasn't been sent.");
  await expect(page.locator("#poSendError")).toContainText("Mailbox full");
  smtp.refuse("");
  await Promise.all([page.waitForNavigation(), page.locator("#poSendSave").click()]);
  await expect(page.locator("#poStatus")).toHaveText("Issued");
  await expect(page.locator("#poSentTo")).toContainText("to vendor@example.com");
  expect(smtp.mails).toHaveLength(1);
  const [pdf] = smtp.mails[0].attachments;
  expect(pdf.data.subarray(0, 5).toString()).toBe("%PDF-");
  expect(pdf.data.length).toBeGreaterThan(5000);

  // A request for a quote says it is one, here in the usual wording
  await page.goto(`/purchaseOrder.php?id=${quote.id}`, { waitUntil: "load" });
  await expect(page.locator("#poSend")).toHaveText("Send request for quote");
  await page.locator("#poSend").click();
  await expect(page.locator("#poSendSubject")).toHaveValue(`Request for quote ${quote.number} from ${name}`);
  await expect(page.locator("#poSendMessage")).toHaveValue(/^Hello Email spec,[\s\S]*This is not an order\./);
  expect((await asA.page(`/purchaseOrderPdf.php?id=${quote.id}&preview=1`)).body).toContain('title: "Request for Quote"');
  expect(errors).toEqual([]);
});

test("a vendor confirms a purchase order from the link in the email", async ({ page, request, asA, tenants: { a } }) => {
  await settings(asA, { poConfirmLink: "true", poTerms: "# Rules\n- **No** substitutions\n<i>typed</i>" });
  const { id, number } = await create(asA, { purchaseOrders_vendorNotes: "Use the back door" });
  const link = await sendLink(asA, id);
  expect(link).toMatch(/\/public\/purchaseOrder\.php\?t=[0-9a-f]{64}$/);
  expect(smtp.mails[0].html).toContain(link);
  // Only its hash is kept, including in the log of sent emails
  const token = link.split("t=")[1];
  const [email] = emails(id);
  expect(email.purchaseOrderEmails_tokenHash).toBe(crypto.createHash("sha256").update(token).digest("hex"));
  expect(Math.round((Date.parse(email.purchaseOrderEmails_tokenExpires) - Date.parse(email.purchaseOrderEmails_created)) / 86400000)).toBe(60);
  expect(dbQuery("SELECT emailSent_id FROM emailSent WHERE emailSent_html LIKE ?", [`%${token}%`])).toEqual([]);

  // Nobody is logged in, on a phone
  await cacheCdn(page.context());
  await page.setViewportSize({ width: 390, height: 800 });
  const opened = (await page.goto(link))!;
  expect(opened.headers()).toMatchObject({ "referrer-policy": "no-referrer", "cache-control": "no-store", "x-frame-options": "DENY", "x-robots-tag": "noindex, nofollow" });
  for (const text of [number, "Email spec", "Rigger", "Meal break", "£900.00", "Use the back door", "No substitutions", "<i>typed</i>"]) await expect(page.locator("main")).toContainText(text);
  expect(await page.content()).not.toContain("INTERNAL");
  expect(await page.content()).not.toContain("<script");
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "the page fits a phone").toBeLessThanOrEqual(0);
  const pdf = await request.get(`${link}&pdf=1`);
  expect(pdf.headers()["content-type"]).toBe("application/pdf");
  expect(await pdf.body()).toEqual(PDF);
  // Opening it, as mail scanners do, answers nothing, and an answer needs a name
  expect((await request.get(`${link}&answer=confirmed&name=Scanner`)).status()).toBe(200);
  expect(await (await answer(request, link, { answer: "confirmed", name: " " })).text()).toContain("Please enter your name.");
  expect(row(id).purchaseOrders_status).toBe("issued");

  await page.locator("#name").fill("Jo <b>Vendor</b>");
  await page.locator("#confirm").click();
  await expect(page.locator("#answered")).toContainText("Jo <b>Vendor</b> confirmed this purchase order");
  await expect(page.locator("#confirm")).toHaveCount(0);
  expect(row(id).purchaseOrders_status).toBe("confirmed");
  expect(history(id).at(-1)).toBe("Issued to Confirmed: by Jo <b>Vendor</b> (vendor, from 127.0.0.1)");
  expect(emails(id)[0]).toMatchObject({ purchaseOrderEmails_response: "confirmed", purchaseOrderEmails_responseName: "Jo <b>Vendor</b>", purchaseOrderEmails_responseIp: "127.0.0.1" });
  // Whoever sent it is told
  expect(smtp.mails).toHaveLength(2);
  expect(smtp.mails[1].recipients).toEqual([a.users.full.email]);
  expect(smtp.mails[1].headers.subject).toContain(`confirmed ${number}`);
  expect(smtp.mails[1].html).toContain("Jo &lt;b&gt;Vendor&lt;/b&gt;");
  expect(smtp.mails[1].html).toContain(`/purchaseOrder.php?id=${id}`);
  expect((await asA.page(`/purchaseOrder.php?id=${id}`)).body).toMatch(/id="poVendorResponse">.*Jo &lt;b&gt;Vendor&lt;\/b&gt; confirmed/);

  // Confirming again changes nothing and tells nobody
  const events = history(id).length;
  expect((await answer(request, link, { answer: "confirmed", name: "Jo" })).status()).toBe(303);
  expect(history(id)).toHaveLength(events);
  expect(smtp.mails).toHaveLength(2);
});

test("a vendor can decline or ask for a change, a few times an hour", async ({ request, asA, tenants: { a } }) => {
  await settings(asA, { poConfirmLink: "true" });
  const { id, number } = await create(asA);
  const link = await sendLink(asA, id);
  for (let i = 0; i < 2; i++) expect((await answer(request, link, { answer: "declined", name: "Jo", note: "Can't do <script>Monday</script>" })).status()).toBe(303);
  expect(row(id).purchaseOrders_status).toBe("issued");
  expect(history(id).at(-1)).toBe("Declined, or change requested, by Jo (vendor, from 127.0.0.1): Can't do <script>Monday</script>");
  // Sent twice, kept and told once
  expect(history(id).filter((event) => event.startsWith("Declined"))).toHaveLength(1);
  expect(smtp.mails).toHaveLength(2);
  expect(smtp.mails[1].recipients).toEqual([a.users.full.email]);
  expect(smtp.mails[1].headers.subject).toContain(`asked for a change to ${number}`);
  expect(smtp.mails[1].html).toContain("&lt;script&gt;Monday");
  expect(await (await request.get(link)).text()).toContain("&lt;script&gt;Monday");

  for (let i = 1; i < 5; i++) expect((await answer(request, link, { answer: "declined", name: "Jo", note: `Note ${i}` })).status()).toBe(303);
  expect((await answer(request, link, { answer: "declined", name: "Jo", note: "One too many" })).status()).toBe(429);
  expect(emails(id)[0].purchaseOrderEmails_responseNote).toBe("Note 4");
  // They can still confirm it
  expect((await answer(request, link, { answer: "confirmed", name: "Jo" })).status()).toBe(303);
  expect(row(id).purchaseOrders_status).toBe("confirmed");
});

test("the link stops working when the purchase order is revised or cancelled, it expires or the page is turned off", async ({ request, asA, tenants: { a, b } }) => {
  // Off unless it is turned on, and only for an issued purchase order
  const { id } = await create(asA);
  expect(await send(asA, id)).toMatchObject({ result: true });
  expect(emails(id)[0].purchaseOrderEmails_tokenHash).toBeNull();
  await settings(asA, { poConfirmLink: "true" });
  const quote = await create(asA, {}, "quoteRequested");
  expect(await send(asA, quote.id)).toMatchObject({ result: true });
  expect(smtp.mails.map((mail) => mail.html).join()).not.toContain("/public/");

  const link = await sendLink(asA, id);
  const unknown = await request.get(`${BASE_URL}/public/purchaseOrder.php?t=${"0".repeat(64)}`);
  expect(unknown.status()).toBe(404);
  const notFound = await unknown.text();
  const works = async (url = link) => {
    const pages = [await request.get(url), await request.get(`${url}&pdf=1`), await answer(request, url, { answer: "confirmed", name: "Jo" })];
    if (pages[0].status() === 200) return true;
    // The same answer for every reason, to every request
    for (const page of pages) expect([page.status(), await page.text()]).toEqual([404, notFound]);
    return false;
  };
  expect((await request.get(link)).status()).toBe(200);

  await settings(asA, { poConfirmLink: "false" });
  expect(await works()).toBe(false);
  await settings(asA, { poConfirmLink: "true" });

  const expires = emails(id)[1].purchaseOrderEmails_tokenExpires;
  dbQuery("UPDATE purchaseOrderEmails SET purchaseOrderEmails_tokenExpires = '2020-01-01' WHERE purchaseOrderEmails_id = ?", [emails(id)[1].purchaseOrderEmails_id]);
  expect(await works()).toBe(false);
  dbQuery("UPDATE purchaseOrderEmails SET purchaseOrderEmails_tokenExpires = ? WHERE purchaseOrderEmails_id = ?", [expires, emails(id)[1].purchaseOrderEmails_id]);

  // The business is suspended
  dbQuery("UPDATE instances SET instances_suspended = 1 WHERE instances_id = ?", [a.instanceId]);
  const suspended = await works();
  dbQuery("UPDATE instances SET instances_suspended = 0 WHERE instances_id = ?", [a.instanceId]);
  expect(suspended).toBe(false);
  expect((await request.get(link)).status()).toBe(200);

  // Naming another purchase order, or business, with it changes nothing
  const other = await (await request.get(`${link}&id=${b.purchaseOrderId}&purchaseOrders_id=${b.purchaseOrderId}&instances_id=${b.instanceId}`)).text();
  expect(other).toContain("Rigger");
  expect(other).not.toContain(b.marker);
  const before = snapshot(b.instanceId);
  await answer(request, link, { answer: "declined", name: "Jo", note: "x", purchaseOrders_id: String(b.purchaseOrderId), instances_id: String(b.instanceId) });
  expect(snapshot(b.instanceId)).toEqual(before);

  await ok(asA, "edit", { purchaseOrders_id: id, purchaseOrders_terms: "Net 45" });
  expect(await works()).toBe(false);
  expect(row(id).purchaseOrders_status).toBe("issued");

  // One that was cancelled stays dead if it is reopened; a new email has a new link
  const second = await sendLink(asA, id);
  await ok(asA, "status", { purchaseOrders_id: id, status: "cancelled" });
  expect(await works(second)).toBe(false);
  await ok(asA, "status", { purchaseOrders_id: id, status: "issued" });
  expect(await works(second)).toBe(false);
  const third = await sendLink(asA, id);
  expect((await request.get(third)).status()).toBe(200);
  await ok(asA, "status", { purchaseOrders_id: id, status: "received" });
  // Once it has moved on it can be read but not answered
  const received = await answer(request, third, { answer: "confirmed", name: "Jo" });
  expect(await received.text()).toContain("be confirmed any more");
  expect(row(id).purchaseOrders_status).toBe("received");
});
