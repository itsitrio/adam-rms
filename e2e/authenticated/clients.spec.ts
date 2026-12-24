import { newProject } from "../projects";
import { dbQuery, expect, formData, mentions, succeeded, test, type Params, type Session } from "../tenants";

/**
 * Clients (clients.php and client.php): what the edit endpoint saves, website links, the audit log and the search.
 * All through the API and the pages' HTML. Linking a client to a vendor is in vendors.spec.ts.
 */

const PREFIX = "Client spec";
/** The clients these tests create are put away afterwards, so the clients page's first page stays the seeded ones */
test.afterEach(() => { dbQuery(`UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE '${PREFIX}%'`); });

const clientRow = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM clients WHERE clients_id = ?", [id])[0];

async function ok(session: Session, endpoint: string, params: Params) {
  const response = await session.api(endpoint, params);
  expect(response.json, `${endpoint}: ${response.body.slice(0, 300)}`).toMatchObject({ result: true });
  return response.json.response;
}
async function newClient(asA: Session, label: string) {
  const name = `${PREFIX} ${label} ${Date.now()}`;
  return { name, id: (await ok(asA, "/api/clients/new.php", { clients_name: name })).clients_id as number };
}

test("editing a client saves the fields on its form and no others", async ({ asA }) => {
  const { id, name } = await newClient(asA, "Edit");
  const before = clientRow(id);
  const fields = {
    clients_name: `${name} renamed`, clients_address: "1 High Street\nLeeds", clients_website: "https://example.com", clients_phone: "555-0100",
    clients_email: "client@example.com", clients_notes: "Pays on time",
  };
  // As the form sends it: the carrier checkbox follows a hidden 0, and the ticked box wins
  await ok(asA, "/api/clients/edit.php", { formData: [
    ...formData({ clients_id: id, ...fields, clients_isCarrier: 0 }),
    ...formData({ clients_isCarrier: 1, clients_deleted: 1, clients_archived: 1 }),
  ] });
  expect(clientRow(id)).toEqual({ ...before, ...fields, clients_isCarrier: 1 });

  // With nothing to save it's refused, and nothing is logged
  const logged = () => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM auditLog WHERE auditLog_actionTable = 'clients'")[0].n;
  const logs = logged();
  for (const nothing of [{}, { clients_deleted: 1 }]) {
    expect((await asA.api("/api/clients/edit.php", { formData: formData({ clients_id: id, ...nothing }) })).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
  }
  expect(succeeded(await asA.api("/api/clients/edit.php"))).toBe(false);
  expect(clientRow(id).clients_deleted).toBe(0);
  expect(logged()).toBe(logs);
});

test("a client's website is a link only if it's a web address", async ({ asA, tenants: { a } }) => {
  const { id, name } = await newClient(asA, "Website");
  const project = await newProject(asA, a, a.users.full.id, { start: "2031-03-01 09:00:00", end: "2031-03-02 17:00:00" });
  await ok(asA, "/api/projects/changeClient.php", { projects_id: project, clients_id: id });
  const pages = [`/clients.php?q=${encodeURIComponent(name)}`, `/client.php?id=${id}`, `/project/?id=${project}`];
  const cases: [website: string, href: string | null][] = [
    ["HTTP://plain.example.com/a?b=1", "HTTP://plain.example.com/a?b=1"],
    ["bare.example.com/shop", "https://bare.example.com/shop"],
    ["javascript:alert(document.domain)", null],
    ["javascript://example.com/%0Aalert(1)", null],
    ["ask@example.com", null],
    ["not known", null],
  ];
  for (const [website, href] of cases) {
    dbQuery("UPDATE clients SET clients_website = ? WHERE clients_id = ?", [website, id]);
    for (const url of pages) {
      const response = await asA.page(url);
      expect(mentions(response, website), `${url} shows ${website}`).toBe(true);
      const links = [...response.body.matchAll(/<a\b[^>]*\bhref="([^"]*)"[^>]*>([^<]*)<\/a>/g)].filter((link) => link[2].trim() === website).map((link) => link[1]);
      expect(links, `${website} on ${url}`).toEqual(href ? [href] : []);
    }
  }
});

test("adding, archiving and restoring a client are logged against the client", async ({ asA }) => {
  const { id } = await newClient(asA, "Archive");
  for (const [endpoint, action] of [["new", "INSERT"], ["archive", "ARCHIVE"], ["unarchive", "UNARCHIVE"]]) {
    if (endpoint !== "new") await ok(asA, `/api/clients/${endpoint}.php`, { clients_id: id });
    const [entry] = dbQuery("SELECT * FROM auditLog WHERE auditLog_actionTable = 'clients' AND auditLog_actionType = ? ORDER BY auditLog_id DESC LIMIT 1", [action]);
    expect(entry, endpoint).toMatchObject({ auditLog_targetID: id, projects_id: null });
  }
});

test("the client search finds names containing &, < and >", async ({ asA }) => {
  const { id, name } = await newClient(asA, "Smith & <Sons>");
  const response = await asA.page(`/clients.php?q=${encodeURIComponent(name)}`);
  expect(mentions(response, `client.php?id=${id}"`)).toBe(true);
  // The search text is shown as it was typed, and escaped once
  expect(mentions(response, `value="${name.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")}" enterkeyhint="search"`)).toBe(true);
});

test("the search page's next and previous arrows go through the results a page at a time", async ({ asA }) => {
  const word = "Quizzaciously";
  for (let i = 1; i <= 5; i++) await newClient(asA, `${word} ${i}`);

  /** Follows an arrow from `url` until there isn't one, returning each page's offset and results */
  const follow = async (url: string, arrow: "&laquo;" | "&raquo;") => {
    const pages: { offset: number; found: string[]; url: string }[] = [];
    for (let next: string | undefined = url; next && pages.length < 20; ) {
      const { body } = await asA.page(next);
      pages.push({
        offset: Number(new URL(next, "http://localhost").searchParams.get("offset")), url: next,
        found: [...body.matchAll(/class="stretched-link">([^<]*)</g)].map((match) => match[1]),
      });
      next = body.match(new RegExp(`<a class="page-link" href="([^"]*)">${arrow}</a>`))?.[1].replace(/&amp;/g, "&");
    }
    return pages;
  };

  const forward = await follow(`/search.php?term=${word}&limit=2&offset=0`, "&raquo;");
  expect(forward.map((page) => page.offset), "next").toEqual(forward.map((_, i) => i * 2));
  expect(forward.length).toBeGreaterThanOrEqual(3);
  expect(forward.flatMap((page) => page.found).filter((name) => name.includes(word))).toHaveLength(5);

  const back = await follow(forward[forward.length - 1].url, "&laquo;");
  expect(back.map((page) => page.offset), "previous").toEqual(forward.map((page) => page.offset).reverse());
});

test("the search page's pager keeps a term containing & on later pages", async ({ asA }) => {
  const term = "Vexquil & Grumbolt";
  for (let i = 1; i <= 3; i++) await newClient(asA, `${term} ${i}`);
  const found = (body: string) => [...body.matchAll(/class="stretched-link">([^<]*)</g)].map((match) => match[1]).filter((name) => name.includes("Grumbolt"));

  const first = await asA.page(`/search.php?term=${encodeURIComponent(term)}&limit=2&offset=0`);
  const links = [...first.body.matchAll(/<a class="page-link" href="([^"]*)">/g)].map((match) => match[1].replace(/&amp;/g, "&"));
  expect(links.length).toBeGreaterThanOrEqual(2);
  for (const link of links) expect(new URL(link, "http://localhost").searchParams.get("term"), link).toBe(term);

  // The second page is a search for the same term, and carries on where the first stopped
  const next = first.body.match(/<a class="page-link" href="([^"]*)">&raquo;<\/a>/)![1].replace(/&amp;/g, "&");
  const second = await asA.page(next);
  expect(mentions(second, `name="term" type="search" placeholder="Type your keywords here" value="${term.replace("&", "&amp;")}"`)).toBe(true);
  expect(found(first.body)).toHaveLength(2);
  expect(found(second.body)).toHaveLength(1);
  expect(found(first.body)).not.toContain(found(second.body)[0]);
});

test("the search page has no pager when every result fits on one page", async ({ asA }) => {
  const word = "Plumbiferous";
  await newClient(asA, word);
  const { body } = await asA.page(`/search.php?term=${word}&limit=1000&offset=0`);
  expect(Number(body.match(/of (\d+) results? found/)?.[1])).toBeGreaterThan(0);
  expect(body).toContain(word);
  expect(body.includes('class="pagination'), "a pager is drawn").toBe(false);
});
