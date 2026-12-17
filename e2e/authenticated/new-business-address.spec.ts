import { test, expect } from "../fixtures";
import { dbQuery } from "../tenants";

/**
 * Making a business keeps the address typed into the form. It used to store the business's name as its address,
 * which then printed on its quotes and invoices.
 */

type Created = { instances_id: number; instances_address: string | null };
function created(name: string) {
  return dbQuery<Created>("SELECT instances_id, instances_address FROM instances WHERE instances_name = ?", [name]);
}
function tidyUp(name: string) {
  for (const { instances_id } of created(name)) {
    // The super admin's membership of the business they made, then the business
    dbQuery("UPDATE userInstances SET userInstances_deleted = 1 WHERE instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)", [instances_id]);
    dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [instances_id]);
  }
}

test("the new business form saves the address typed", async ({ page }) => {
  const name = `E2E address business ${Date.now()}`;
  const address = "1 Stage Door Lane\nTheatreland\nAB1 2CD";
  try {
    await page.goto("/instances/new.php", { waitUntil: "domcontentloaded" });
    const form = page.locator("#createNewInstanceForm");
    await form.locator("[name=instances_name]").fill(name);
    await form.locator("[name=instances_address]").fill(address);
    await form.locator("[name=role]").fill("Manager");
    const response = page.waitForResponse((r) => r.url().includes("/api/instances/new.php"));
    await form.getByRole("button", { name: "Create" }).click();
    expect((await response).ok()).toBe(true);

    await expect.poll(() => created(name).length).toBe(1);
    const rows = created(name);
    // Browsers send a textarea's line breaks as CRLF
    expect(rows[0].instances_address?.replace(/\r\n/g, "\n")).toBe(address);
  } finally {
    tidyUp(name);
  }
});

test("a business made without an address has none, rather than its name", async ({ page }) => {
  // API callers that don't send an address can still make a business
  const name = `E2E no address business ${Date.now()}`;
  try {
    const response = await page.request.post("/api/instances/new.php", { form: { instances_name: name, role: "e2e" } });
    expect(await response.json()).toMatchObject({ result: true });
    const rows = created(name);
    expect(rows).toHaveLength(1);
    expect(rows[0].instances_address ?? "").toBe("");
  } finally {
    tidyUp(name);
  }
});
