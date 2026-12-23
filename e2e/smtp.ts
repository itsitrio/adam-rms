import net from "net";
import type { AddressInfo } from "net";
import { dbQuery } from "./tenants";

/**
 * A mail server that keeps what it is sent, to test the emails the app sends: `config()` points the app at it, as an
 * administrator would with SMTP settings, so the app needs no test mode of its own.
 */
export type Mail = {
  /** Every address it was sent to, whether To or Cc */
  recipients: string[];
  headers: Record<string, string>;
  text: string;
  html: string;
  attachments: { name: string; type: string; data: Buffer }[];
};

const CONFIG = { EMAILS_ENABLED: "Enabled", EMAILS_PROVIDER: "SMTP", EMAILS_FROMEMAIL: "mail@example.com", EMAILS_SMTP_SERVER: "127.0.0.1", EMAILS_SMTP_ENCRYPTION: "None" };

export async function startSmtp() {
  const mails: Mail[] = [];
  const state = { refuse: "" };
  const server = net.createServer((socket) => {
    let buffer = "", data = false, recipients: string[] = [];
    socket.setEncoding("latin1");
    socket.on("error", () => {});
    const say = (line: string) => socket.write(`${line}\r\n`);
    say("220 e2e");
    socket.on("data", (chunk) => {
      buffer += chunk;
      for (;;) {
        const end = buffer.indexOf(data ? "\r\n.\r\n" : "\r\n");
        if (end === -1) return;
        const line = buffer.slice(0, end);
        buffer = buffer.slice(end + (data ? 5 : 2));
        if (data) {
          data = false;
          mails.push(parse(line.replace(/^\.\./gm, "."), recipients));
          recipients = [];
          say("250 kept");
        } else if (/^(EHLO|HELO|RSET|NOOP|MAIL)/i.test(line)) say("250 ok");
        else if (/^RCPT/i.test(line)) {
          if (state.refuse) say(state.refuse);
          else {
            recipients.push(line.match(/<(.*)>/)![1]);
            say("250 ok");
          }
        } else if (/^DATA/i.test(line)) {
          data = true;
          say("354 go on");
        } else if (/^QUIT/i.test(line)) {
          say("221 bye");
          socket.end();
        } else say("500 what?");
      }
    });
  });
  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
  const config = () => {
    for (const [key, value] of Object.entries({ ...CONFIG, EMAILS_SMTP_PORT: String((server.address() as AddressInfo).port) })) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
  };
  const unconfig = () => {
    for (const key of [...Object.keys(CONFIG), "EMAILS_SMTP_PORT"]) dbQuery("DELETE FROM config WHERE config_key = ?", [key]);
  };
  return {
    mails,
    config,
    unconfig,
    /** What it answers each recipient with from now on, such as "550 No such user", or "" to accept them */
    refuse: (answer: string) => { state.refuse = answer; },
    stop: () => new Promise((resolve) => server.close(resolve)),
  };
}

/** Encoded words in a header: =?utf-8?Q?...?= */
const decodeHeader = (value: string) => value.replace(/\?=\s+=\?/g, "?==?").replace(/=\?utf-8\?([QB])\?(.*?)\?=/gi, (_, encoding, text) =>
  encoding.toUpperCase() === "B" ? Buffer.from(text, "base64").toString("utf8") : quotedPrintable(text.replace(/_/g, " ")).toString("utf8"));
const quotedPrintable = (text: string) => Buffer.from(text.replace(/=\r\n/g, "").replace(/=([0-9A-F]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16))), "latin1");

function part(raw: string) {
  const split = raw.indexOf("\r\n\r\n");
  const headers: Record<string, string> = {};
  for (const line of raw.slice(0, split).replace(/\r\n[ \t]+/g, " ").split("\r\n")) headers[line.slice(0, line.indexOf(":")).toLowerCase()] = decodeHeader(line.slice(line.indexOf(":") + 1).trim());
  return { headers, body: raw.slice(split + 4) };
}

function parse(raw: string, recipients: string[]): Mail {
  const mail: Mail = { recipients, headers: part(raw).headers, text: "", html: "", attachments: [] };
  const add = (text: string) => {
    const { headers, body } = part(text);
    const type = headers["content-type"] ?? "text/plain";
    const boundary = type.match(/boundary="?([^";]+)"?/)?.[1];
    if (boundary) return `\r\n${body}`.split(`\r\n--${boundary}`).slice(1, -1).forEach((inner) => add(inner.replace(/^\r\n/, "")));
    const encoding = (headers["content-transfer-encoding"] ?? "").toLowerCase();
    const data = encoding === "base64" ? Buffer.from(body, "base64") : encoding === "quoted-printable" ? quotedPrintable(body) : Buffer.from(body, "latin1");
    if (headers["content-disposition"]?.startsWith("attachment")) mail.attachments.push({ name: headers["content-disposition"].match(/filename="?([^";]+)"?/)![1], type: type.split(";")[0], data });
    else mail[type.startsWith("text/html") ? "html" : "text"] = data.toString("utf8");
  };
  add(raw);
  return mail;
}
