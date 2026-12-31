import fs from "fs";
import os from "os";
import path from "path";
import vm from "vm";
import { dbQuery, expect, type Session } from "./tenants";

/** The rows of text of a document's tables, and its other text, by running the script that makes the PDF without making one */
export async function printed(session: Session, project: number, type: string, options = "") {
  const page = await session.page(`/project/projectInvoice.php?id=${project}&type=${type}${options}`);
  expect(page.status).toBe(200);
  return printedPage(page.body);
}

/** The same, for a page that has already been opened */
export function printedPage(body: string) {
  const script = [...body.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]).find((code) => code.includes("docDefinition"));
  if (!script) throw new Error(`No document was made: ${body.slice(0, 1000)}`);
  let definition: any;
  vm.runInNewContext(script, {
    window: { addEventListener: (_: string, run: () => void) => run() }, alert: (message: string) => { throw new Error(message); },
    pdfMake: { createPdf: (made: any) => { definition = made; return { download: () => {}, getBlob: () => {} }; } },
  });
  const text = (node: any): string => {
    if (node === null || node === undefined) return "";
    if (Array.isArray(node)) return node.map(text).filter(Boolean).join(" ");
    if (typeof node === "object") return [node.text, node.stack, node.columns, node.ul, node.ol, node.table?.body].map(text).filter(Boolean).join(" ");
    return String(node);
  };
  const rows: string[] = [];
  const walk = (node: any) => {
    if (Array.isArray(node)) node.forEach(walk);
    else if (node && typeof node === "object") {
      // As one line for each row, without the table that holds a whole document's pages (docSetup.part)
      if (node.layout !== "documentPart") for (const row of node.table?.body ?? []) rows.push(row.map(text).filter(Boolean).join(" | "));
      Object.values(node).forEach(walk);
    }
  };
  walk(definition.content);
  return { rows, text: text(definition.content), definition };
}

/** Keeps files in a folder made for the test while it runs, so documents are stored and numbered. Returns what puts it back */
export function storeFiles() {
  const folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-documents-"));
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled'), ('FILES_STORAGE_DRIVER', 'Local'), ('FILES_LOCAL_PATH', ?)", [folder]);
  return () => {
    dbQuery("DELETE FROM config WHERE config_key IN ('FILES_ENABLED', 'FILES_STORAGE_DRIVER', 'FILES_LOCAL_PATH')");
    dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
    fs.rmSync(folder, { recursive: true, force: true });
  };
}

type Made = { body: string; fields: Record<string, string> };
/** Opens the page that makes a document to store, without storing it: what it would send with the PDF */
export async function make(session: Session, project: number, type: string, options = ""): Promise<Made> {
  const page = await session.page(`/project/projectInvoice.php?id=${project}&type=${type}&upload=true${options}`);
  expect(page.status).toBe(200);
  return { body: page.body, fields: Object.fromEntries([...page.body.matchAll(/formData\.append\("(\w+)", "([^"]*)"\)/g)].map(([, name, value]) => [name, JSON.parse(`"${value}"`)])) };
}
export async function store(session: Session, made: Made) {
  const response = await session.request.post("/api/s3files/uploadProjectInvoice.php", { multipart: { file: { name: "document.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF-e2e") }, ...made.fields } });
  return response.json();
}
/** Makes and stores a document, as the generate dialog does. Returns its documents_id ("" for a call sheet) and its file */
export async function generate(session: Session, project: number, type: string, options = "") {
  const made = await make(session, project, type, options);
  const stored = await store(session, made);
  expect(stored, `storing the ${type}`).toMatchObject({ result: true });
  return { id: Number(made.fields.documents_id), file: stored.response.id as number, body: made.body };
}
