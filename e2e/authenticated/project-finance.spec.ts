import { assign, documentSummary, expectFinances, type Finances, newAsset, newProject } from "../projects";
import { BASE_URL } from "../env";
import { dbQuery, expect, formData, newSession, type Session, test } from "../tenants";

/**
 * A project's money is worked out twice: projects/data.php (behind the project page, quotes and invoices)
 * adds everything up from scratch, while every endpoint that changes a price, discount, date or payment
 * nudges a running total kept in projectsFinanceCache (behind project lists, the dashboard and stats) by the
 * difference. If an endpoint gets its nudge wrong the two drift apart, and data.php logs a "Project finance
 * cache mismatch" warning when it next notices. So one project is walked through each kind of change, and
 * after every step the test checks both the numbers data.php works out and that the running total
 * already agreed with them before data.php looked.
 *
 * The seeded asset type costs £10.00 a day or £30.00 a week, and each asset is worth £100.00 and weighs 1kg.
 * Amounts are in pence.
 */

async function ok(response: Promise<{ json: any }>, what: string) {
  expect((await response).json, what).toMatchObject({ result: true });
}

test("a project's finances add up, and its running totals keep up, through every kind of change", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });

  const created = await api("/api/projects/new.php", { projects_name: "Finance test", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId });
  const project: number = created.json.response.projects_id;
  // Three days: 1st 09:00 to 3rd 18:00 counts as the 1st, 2nd and 3rd
  await ok(api("/api/projects/changeProjectDeliverDates.php", {
    projects_id: project, projects_dates_deliver_start: "2036-01-01 09:00:00", projects_dates_deliver_end: "2036-01-03 18:00:00",
  }), "setting the dates");
  const zero: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };
  // Opening the project creates its running totals
  await expectFinances(asA, a, project, zero);

  const assets: number[] = [];
  for (let i = 0; i < 2; i++) {
    const asset = await api("/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: a.assetTypeId }) });
    assets.push(asset.json.response.assets_id);
    await ok(api("/api/projects/assets/assign.php", { projects_id: project, assets_id: assets[i] }), "assigning an asset");
  }
  const [first, second] = dbQuery<{ id: number }>(
    "SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? ORDER BY assets_id", [project],
  ).map((row) => row.id);
  // 2 assets x 3 days x £10.00
  let now: Finances = { ...zero, subTotal: 6000, total: 6000, grandTotal: 6000, value: 20000, mass: 2 };
  await expectFinances(asA, a, project, now);

  await test.step("50% discount on the first asset", async () => {
    await ok(api("/api/projects/assets/setDiscount.php", { assetsAssignments: [first], assetsAssignments_discount: 50 }), "setting a discount");
    now = { ...now, discounts: 1500, total: 4500, grandTotal: 4500 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("custom price of £20.00 on the second asset", async () => {
    await ok(api("/api/projects/assets/setPrice.php", { assetsAssignments: [second], assetsAssignments_customPrice: "20.00" }), "setting a custom price");
    now = { ...now, subTotal: 5000, total: 3500, grandTotal: 3500 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("dates moved to seven days: the first asset's price (and discount) follow, the custom price doesn't", async () => {
    await ok(api("/api/projects/changeProjectDeliverDates.php", {
      projects_id: project, projects_dates_deliver_start: "2036-01-01 09:00:00", projects_dates_deliver_end: "2036-01-07 18:00:00",
    }), "changing the dates");
    now = { ...now, subTotal: 9000, discounts: 3500, total: 5500, grandTotal: 5500 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("charged as 1 week and 2 days instead of by the dates", async () => {
    await ok(api("/api/projects/changeProjectFinanceDurationMaths.php", {
      projects_id: project, projects_dates_finances_days: 2, projects_dates_finances_weeks: 1,
    }), "setting custom days and weeks");
    // First asset: £30.00 + 2 x £10.00 = £50.00, half off
    now = { ...now, subTotal: 7000, discounts: 2500, total: 4500, grandTotal: 4500 };
    await expectFinances(asA, a, project, now);
  });

  const payments: Record<string, number> = {};
  await test.step("payments of each type", async () => {
    const pay = async (name: string, type: number, amount: string, quantity: number) => {
      await ok(api("/api/projects/newPayment.php", { formData: formData({
        projects_id: project, payments_type: type, payments_amount: amount, payments_quantity: quantity,
        payments_date: "2036-01-01", payments_reference: `e2e ${name}`, payments_method: "", payments_supplier: "", payments_comment: "",
      }) }), `adding a ${name} payment`);
      payments[name] = dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [project])[0].id;
    };
    await pay("received", 1, "10.00", 1);
    await pay("sales", 2, "5.00", 2);
    await pay("sub-hire", 3, "7.00", 1);
    await pay("staff", 4, "3.00", 1);
    // 45.00 + 10.00 + 7.00 + 3.00 - 10.00
    now = { ...now, received: 1000, sales: 1000, subHire: 700, staff: 300, grandTotal: 5500 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("the invoice and quote show the same totals", async () => {
    expect(await documentSummary(asA, project, "invoice")).toEqual({
      "Equipment SubTotal": "£70.00", "Sales": "£10.00", "Discounts": "-£25.00", "Staffing": "£3.00", "Equipment Total": "£45.00",
      "Subrentals": "£7.00", "SubTotal": "£65.00", "Payments Received to Date": "-£10.00", "Grand Total Outstanding": "£55.00",
    });
    // The quote's Grand Total is for everything on it: payments received are only taken off when it's asked to show them
    expect(await documentSummary(asA, project, "quote")).toEqual({
      "Equipment SubTotal": "£70.00", "Sales": "£10.00", "Discounts": "-£25.00", "Staffing": "£3.00", "Equipment Total": "£45.00",
      "Subrentals": "£7.00", "Grand Total": "£65.00",
    });
    expect(await documentSummary(asA, project, "quote", "&paymentsReceived=on")).toEqual(await documentSummary(asA, project, "invoice"));
  });

  await test.step("payments edited", async () => {
    const edit = (id: number, fields: Record<string, string | number>) => ok(api("/api/projects/editPayment.php", { formData: formData({ payments_id: id, ...fields }) }), "editing a payment");
    // Staff: 1 x £3.00 becomes 5 x £3.50
    await edit(payments["staff"], { payments_quantity: 5, payments_amount: "3.50", payments_supplier: "Crew Co", payments_comment: "DJ Hire", payments_cost: "2.00" });
    expect(dbQuery("SELECT payments_quantity q, payments_amount a, payments_supplier s, payments_comment c, payments_cost cost, payments_type t FROM payments WHERE payments_id = ?", [payments["staff"]])[0])
      .toEqual({ q: 5, a: 350, s: "Crew Co", c: "DJ Hire", cost: 200, t: 4 });
    // Received: £10.00 becomes £24.50 - the same £14.50 more, so what's outstanding stays the same. It stays a single payment
    await edit(payments["received"], { payments_amount: "24.50", payments_quantity: 3, payments_reference: "e2e edited", payments_date: "2036-01-02", payments_method: "Cash", payments_comment: "" });
    now = { ...now, received: 2450, staff: 1750 };
    await expectFinances(asA, a, project, now);
    // A payment that isn't a number is refused, and changes nothing
    expect((await api("/api/projects/editPayment.php", { formData: formData({ payments_id: payments["staff"], payments_amount: "lots" }) })).json).toMatchObject({ result: false });
    await expectFinances(asA, a, project, now);
  });

  await test.step("a line muted, given a vendor and a new cost while it is, and unmuted", async () => {
    const mute = (muted: number) => ok(api("/api/projects/setMuted.php", { projects_id: project, sources: JSON.stringify([`payment:${payments["sub-hire"]}`]), muted }), "muting a line");
    await mute(1);
    await expectFinances(asA, a, project, { ...now, subHire: 0, grandTotal: now.grandTotal - 700 });
    await ok(api("/api/projects/editPayment.php", { formData: formData({ payments_id: payments["sub-hire"], payments_amount: "7.00", vendors_id: a.vendorId }) }), "choosing a vendor");
    await ok(api("/api/projects/changePaymentCost.php", { payments_id: payments["sub-hire"], payments_cost: "6.00" }), "changing the cost");
    await expectFinances(asA, a, project, { ...now, subHire: 0, grandTotal: now.grandTotal - 700 });
    await mute(0);
    await expectFinances(asA, a, project, now);
  });

  await test.step("a line of a purchase order added, and taken off again", async () => {
    const order = await asA.api("/api/purchaseOrders/new.php", { purchaseOrders_type: "goods", purchaseOrders_payeeName: "Tape Shop", projects_id: project, lines: JSON.stringify([{ description: "Tape", quantity: "3", rate: "4.00" }]) });
    const id = order.json.response.purchaseOrders_id;
    const [{ line }] = dbQuery<{ line: number }>("SELECT purchaseOrderLines_id line FROM purchaseOrderLines WHERE purchaseOrders_id = ?", [id]);
    const added = await asA.api("/api/purchaseOrders/addToProject.php", { purchaseOrders_id: id, type: "sale", lines: JSON.stringify([{ id: line, markup: "25" }]) });
    await expectFinances(asA, a, project, { ...now, sales: now.sales + 1500, grandTotal: now.grandTotal + 1500 }); // Three at £4.00 and 25%
    await ok(api("/api/projects/deletePayment.php", { payments_id: added.json.response.payments[line] }), "deleting the line");
    await expectFinances(asA, a, project, now);
  });

  await test.step("a payment deleted", async () => {
    await ok(api("/api/projects/deletePayment.php", { payments_id: payments["sales"] }), "deleting a payment");
    now = { ...now, sales: 0, grandTotal: 4500 };
    await expectFinances(asA, a, project, now);
    // Deleting it again (a double click, or a second window) used to take it off the running totals a second time
    expect((await api("/api/projects/deletePayment.php", { payments_id: payments["sales"] })).json).toMatchObject({ result: false });
    await expectFinances(asA, a, project, now);
  });

  await test.step("the first asset's own day rate changed to £20.00: the project keeps the rate it was added at", async () => {
    await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: assets[0], assets_dayRate: "20.00" }) }), "editing the asset");
    await expectFinances(asA, a, project, now);
  });

  await test.step("the discounted asset unassigned", async () => {
    await ok(api("/api/projects/assets/unassign.php", { assetsAssignments: [first] }), "unassigning an asset");
    // Only the £20.00 custom-priced asset is left
    now = { ...now, subTotal: 2000, discounts: 0, total: 2000, grandTotal: 2000, value: 10000, mass: 1 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("the remaining asset deleted", async () => {
    await ok(api("/api/assets/delete.php", { assets_id: assets[1] }), "deleting the asset");
    now = { ...now, subTotal: 0, total: 0, grandTotal: 0, value: 0, mass: 0 };
    await expectFinances(asA, a, project, now);
  });

  await test.step("back to charging by the dates", async () => {
    await ok(api("/api/projects/changeProjectFinanceDurationMaths.php", {
      projects_id: project, projects_dates_finances_days: -1, projects_dates_finances_weeks: -1,
    }), "removing custom days and weeks");
    // Nothing is left to charge by the day, so nothing changes
    await expectFinances(asA, a, project, now);
  });
});

test("deleting an asset with a custom price and a discount takes both off the projects it's on", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-05-01 09:00:00", end: "2036-05-03 18:00:00" });
  const asset = await newAsset(asA, a);
  expect(await assign(asA, a, project, asset)).toMatchObject({ json: { result: true } });
  const [{ id }] = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ?", [project, asset]);
  await ok(api("/api/projects/assets/setPrice.php", { assetsAssignments: [id], assetsAssignments_customPrice: "20.00" }), "setting a custom price");
  await ok(api("/api/projects/assets/setDiscount.php", { assetsAssignments: [id], assetsAssignments_discount: 50 }), "setting a discount");
  const none = { received: 0, sales: 0, subHire: 0, staff: 0 };
  // £20.00, half off
  await expectFinances(asA, a, project, { ...none, subTotal: 2000, discounts: 1000, total: 1000, grandTotal: 1000, value: 10000, mass: 1 });

  await ok(api("/api/assets/delete.php", { assets_id: asset }), "deleting the asset");
  await expectFinances(asA, a, project, { ...none, subTotal: 0, discounts: 0, total: 0, grandTotal: 0, value: 0, mass: 0 });
});

test("a discount on a subrental and a sale comes off them everywhere, and the running totals keep up", async ({ asA, asLimitedA, playwright, tenants: { a, b, password } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-09-01 09:00:00", end: "2036-09-02 18:00:00" });
  const none: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };
  const check = (sales: number, subHire: number, staff = 0) => expectFinances(asA, a, project, { ...none, sales, subHire, staff, grandTotal: sales + subHire + staff });
  await check(0, 0);
  const add = (type: number, amount: string, quantity: number, more: Record<string, string> = {}) => api("/api/projects/newPayment.php", { formData: formData({
    projects_id: project, payments_type: type, payments_amount: amount, payments_quantity: quantity, payments_date: "2036-09-01", payments_comment: "Line", ...more,
  }) });
  const last = () => dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [project])[0].id;
  const edit = (session: Session, id: number, more: Record<string, string>) => session.api("/api/projects/editPayment.php", { formData: formData({ payments_id: id, payments_amount: "100.00", payments_quantity: 3, payments_comment: "Line", ...more }) });
  const stored = (id: number) => dbQuery<{ discount: string | null }>("SELECT payments_discount discount FROM payments WHERE payments_id = ?", [id])[0].discount;

  await ok(add(3, "100.00", 3, { payments_discount: "12.5" }), "a discounted subrental");
  const rental = last();
  await check(0, 26250);
  // Of £9.99 it is 333.33 pence: rounded once, on the line's total
  await ok(add(2, "3.33", 3, { payments_discount: "33.37" }), "a discounted sale");
  const sale = last();
  await check(666, 26250);

  // The full price is still there, with what comes off it
  const { payments } = (await api("/api/projects/data.php", { id: project })).json.response.FINANCIALS;
  expect(payments.subHire).toMatchObject({ total: { amount: "26250" }, discounts: { amount: "3750" }, ledger: [{ payments_amount: { amount: "10000" }, payments_amountTotal: { amount: "30000" }, payments_discountPrice: { amount: "26250" } }] });

  // Left alone by an app that doesn't know of it, then changed, muted, unmuted and cleared
  await ok(edit(asA, rental, {}), "editing without a discount");
  await check(666, 26250);
  await ok(edit(asA, rental, { payments_discount: "50" }), "changing it");
  await check(666, 15000);
  const mute = (muted: number) => ok(api("/api/projects/setMuted.php", { projects_id: project, sources: JSON.stringify([`payment:${rental}`]), muted }), "muting it");
  await mute(1);
  await check(666, 0);
  await ok(edit(asA, rental, { payments_discount: "20" }), "changing it while it's muted");
  await check(666, 0);
  await mute(0);
  await check(666, 24000);
  await ok(edit(asA, rental, { payments_discount: "100" }), "all of it");
  await check(666, 0);
  for (const cleared of ["", "0"]) {
    await ok(edit(asA, rental, { payments_discount: "10" }), "setting it");
    await ok(edit(asA, rental, { payments_discount: cleared }), "clearing it");
    expect(stored(rental)).toBeNull();
    await check(666, 30000);
  }
  await ok(edit(asA, rental, { payments_discount: "25" }), "setting it again");

  // Not outside 0 to 100, not for a payment, and not by those who can't edit the line
  for (const discount of ["-1", "100.01", "101", "1e1", "12.345", "ten"]) {
    expect((await edit(asA, rental, { payments_discount: discount })).json, discount).toMatchObject({ result: false });
    expect((await add(3, "1.00", 1, { payments_discount: discount })).json, discount).toMatchObject({ result: false });
  }
  expect((await add(1, "1.00", 1, { payments_discount: "10" })).json).toMatchObject({ result: false });
  expect((await edit(asLimitedA, rental, { payments_discount: "50" })).json?.result).not.toBe(true);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(request, b.users.full.email, password);
  expect((await asB.api("/api/projects/editPayment.php", { instances_id: b.instanceId, formData: formData({ payments_id: rental, payments_amount: "100.00", payments_discount: "50" }) })).json).toMatchObject({ result: false });
  await request.dispose();
  await check(666, 22500);
  await ok(add(4, "5.00", 1, { payments_discount: "" }), "a staff line without one");
  const staff = last();
  await check(666, 22500, 500);
  // Staff can have one too
  await ok(api("/api/projects/editPayment.php", { formData: formData({ payments_id: staff, payments_amount: "5.00", payments_discount: "10" }) }), "discounting the staff line");
  await check(666, 22500, 450);

  for (const id of [rental, sale]) await ok(api("/api/projects/deletePayment.php", { payments_id: id }), "deleting it");
  await check(0, 0, 450);
});

test("discounts on crew and on the whole project, and a subrental's weight, come through everywhere and the running totals keep up", async ({ asA, asLimitedA, playwright, tenants: { a, b, password } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-10-01 09:00:00", end: "2036-10-02 18:00:00" });
  const none: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };
  const check = (lines: Partial<Finances>, projectDiscounts = 0) => {
    const charged = (lines.sales ?? 0) + (lines.subHire ?? 0) + (lines.staff ?? 0);
    return expectFinances(asA, a, project, { ...none, ...lines, projectDiscounts, grandTotal: charged - projectDiscounts - (lines.received ?? 0) });
  };
  const line = (fields: Record<string, string | number>) => ({ formData: formData({ projects_id: project, payments_quantity: 1, payments_date: "2036-10-01", payments_comment: "Line", ...fields }) });
  const add = (fields: Record<string, string | number>) => api("/api/projects/newPayment.php", line(fields));
  const edit = (session: Session, id: number, fields: Record<string, string | number>) => session.api("/api/projects/editPayment.php", { instances_id: a.instanceId, formData: formData({ payments_id: id, ...fields }) });
  const last = () => dbQuery<{ id: number }>("SELECT MAX(payments_id) id FROM payments WHERE projects_id = ?", [project])[0].id;
  await check({});

  await test.step("a subrental line's weight is for each of them, and counts while the line is charged", async () => {
    await ok(add({ payments_type: 3, payments_amount: "100.00", payments_quantity: 3, payments_mass: "2.5" }), "a subrental that weighs 2.5kg each");
    const rental = last();
    await check({ subHire: 30000, mass: 7.5 });
    const mute = (muted: number) => ok(api("/api/projects/setMuted.php", { projects_id: project, sources: JSON.stringify([`payment:${rental}`]), muted }), "muting it");
    await mute(1);
    await check({});
    await mute(0);
    await check({ subHire: 30000, mass: 7.5 });
    await ok(edit(asA, rental, { payments_amount: "100.00", payments_quantity: 2, payments_comment: "Line", payments_mass: "4" }), "two of them at 4kg");
    await check({ subHire: 20000, mass: 8 });
    // Pounds are kept as kilograms
    await ok(edit(asA, rental, { payments_amount: "100.00", payments_quantity: 2, payments_comment: "Line", payments_mass: "10", massUnit: "lb" }), "10lb each");
    expect(Number(dbQuery<{ mass: string }>("SELECT payments_mass mass FROM payments WHERE payments_id = ?", [rental])[0].mass)).toBeCloseTo(4.53592, 4);
    // Left alone by an app that doesn't send it, cleared by an empty one, and only for subrentals
    await ok(edit(asA, rental, { payments_amount: "100.00", payments_quantity: 2, payments_comment: "Line", payments_mass: "1.5" }), "1.5kg each");
    await ok(edit(asA, rental, { payments_amount: "100.00", payments_quantity: 2, payments_comment: "Line" }), "editing without a weight");
    await check({ subHire: 20000, mass: 3 });
    for (const mass of ["-1", "heavy"]) expect((await edit(asA, rental, { payments_amount: "100.00", payments_mass: mass })).json, mass).toMatchObject({ result: false });
    expect((await add({ payments_type: 2, payments_amount: "1.00", payments_mass: "1" })).json, "a weight on a sale").toMatchObject({ result: false });
    const { subHire } = (await api("/api/projects/data.php", { id: project })).json.response.FINANCIALS.payments;
    expect(subHire.ledger[0]).toMatchObject({ mass: 3 });
    await ok(api("/api/projects/deletePayment.php", { payments_id: rental }), "deleting it");
    await check({});
  });

  let crew: number;
  await test.step("a discount on crew comes off their Staff line", async () => {
    // £28.00 an hour plus 25% for 7.5 hours is £262.50; 20% off that is £210.00
    const added = await api("/api/projects/crew/assign.php", { formData: formData({
      projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", crewAssignments_start: "2036-10-01T08:00", crewAssignments_quantity: "7.5", crewAssignments_rateUnit: "hour",
      crewAssignments_cost: "28.00", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "25", crewAssignments_discount: "20",
    }), users: ["Discounted Person"] });
    expect(added.json, "adding crew").toMatchObject({ result: true });
    [crew] = added.json.response.crewAssignments;
    const owned = () => dbQuery<{ amount: number; discount: string | null }>(
      "SELECT payments_amount amount, payments_discount discount FROM payments JOIN crewAssignments ON crewAssignments.payments_id = payments.payments_id WHERE crewAssignments_id = ? AND payments_deleted = 0", [crew])[0];
    expect(owned()).toMatchObject({ amount: 26250 });
    expect(Number(owned().discount)).toBe(20);
    await check({ staff: 21000 });
    await ok(api("/api/projects/crew/edit.php", { crewAssignments_id: crew, crewAssignments_discount: "50" }), "half off");
    await check({ staff: 13125 });
    for (const discount of ["101", "-5", "lots"]) expect((await api("/api/projects/crew/edit.php", { crewAssignments_id: crew, crewAssignments_discount: discount })).json, discount).toMatchObject({ result: false });
    await ok(api("/api/projects/crew/edit.php", { crewAssignments_id: crew, crewAssignments_discount: "" }), "none");
    expect(owned().discount).toBeNull();
    await check({ staff: 26250 });
    await ok(api("/api/projects/crew/edit.php", { crewAssignments_id: crew, crewAssignments_discount: "20" }), "20% again");
    await check({ staff: 21000 });
  });

  await test.step("a discount on the whole project is an amount or a percentage of everything charged, and follows what is charged", async () => {
    await ok(add({ payments_type: 5, payments_amount: "50.00", payments_comment: "Loyalty discount" }), "£50.00 off");
    const fixed = last();
    await check({ staff: 21000 }, 5000);
    await ok(add({ payments_type: 5, payments_discount: "10", payments_comment: "Trade discount" }), "10% off");
    const percent = last();
    await check({ staff: 21000 }, 7100);
    // Something else charged: the percentage is of it too
    await ok(add({ payments_type: 2, payments_amount: "90.00" }), "a sale");
    const sale = last();
    await check({ staff: 21000, sales: 9000 }, 8000);
    await ok(api("/api/projects/crew/edit.php", { crewAssignments_id: crew, crewAssignments_discount: "" }), "the crew's discount cleared");
    await check({ staff: 26250, sales: 9000 }, 8525);
    await ok(add({ payments_type: 1, payments_amount: "100.00", payments_method: "Cash" }), "a payment received");
    const payment = last();
    await check({ staff: 26250, sales: 9000, received: 10000 }, 8525);

    // Listed apart from the lines, with what each takes off
    const { payments } = (await api("/api/projects/data.php", { id: project })).json.response.FINANCIALS;
    expect(payments).toMatchObject({ beforeDiscount: { amount: "35250" }, subTotal: { amount: "26725" }, total: { amount: "16725" } });
    expect(payments.discount.ledger).toMatchObject([
      { payments_id: fixed, label: "Loyalty discount", payments_discountPrice: { amount: "5000" } },
      { payments_id: percent, label: "Trade discount (10%)", payments_discountPrice: { amount: "3525" } },
    ]);
    expect(payments.sales.ledger).toHaveLength(1);

    // On the documents, between what everything comes to and the total
    for (const type of ["invoice", "quote"] as const) {
      const summary = await documentSummary(asA, project, type, "&staff=1&sales=1");
      expect(summary, type).toMatchObject({ SubTotal: "£352.50", "Loyalty discount": "-£50.00", "Trade discount (10%)": "-£35.25" });
      expect(summary[type == "invoice" ? "Total" : "Grand Total"], type).toBe("£267.25");
    }

    // Edited, and never more than there is to take off
    await ok(edit(asA, fixed, { payments_amount: "20.00", payments_comment: "Loyalty discount" }), "£20.00 off instead");
    await check({ staff: 26250, sales: 9000, received: 10000 }, 5525);
    await ok(edit(asA, fixed, { payments_amount: "", payments_discount: "95", payments_comment: "Loyalty discount" }), "95% off instead");
    await check({ staff: 26250, sales: 9000, received: 10000 }, 35250);
    await ok(edit(asA, fixed, { payments_amount: "20.00", payments_discount: "", payments_comment: "Loyalty discount" }), "£20.00 off again");
    await check({ staff: 26250, sales: 9000, received: 10000 }, 5525);

    // One or the other, no cost, and not by those who can't add lines or from another business
    expect((await add({ payments_type: 5, payments_amount: "5.00", payments_discount: "10" })).json, "both").toMatchObject({ result: false });
    expect((await add({ payments_type: 5, payments_amount: "" })).json, "neither").toMatchObject({ result: false });
    expect((await edit(asA, fixed, { payments_amount: "5.00", payments_discount: "10" })).json, "both").toMatchObject({ result: false });
    expect((await api("/api/projects/changePaymentCost.php", { payments_id: fixed, payments_cost: "1.00" })).json, "a cost").toMatchObject({ result: false });
    expect((await edit(asLimitedA, fixed, { payments_amount: "500.00" })).json?.result).not.toBe(true);
    expect((await asLimitedA.api("/api/projects/newPayment.php", { instances_id: a.instanceId, ...line({ payments_type: 5, payments_amount: "5.00" }) })).json?.result).not.toBe(true);
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    const asB = await newSession(request, b.users.full.email, password);
    expect((await asB.api("/api/projects/editPayment.php", { instances_id: b.instanceId, formData: formData({ payments_id: fixed, payments_amount: "500.00" }) })).json).toMatchObject({ result: false });
    expect((await asB.api("/api/projects/deletePayment.php", { instances_id: b.instanceId, payments_id: fixed })).json).toMatchObject({ result: false });
    await request.dispose();
    await check({ staff: 26250, sales: 9000, received: 10000 }, 5525);

    for (const id of [sale, percent, payment]) await ok(api("/api/projects/deletePayment.php", { payments_id: id }), "deleting it");
    await check({ staff: 26250 }, 2000);
    await ok(api("/api/projects/deletePayment.php", { payments_id: fixed }), "deleting the discount");
    await check({ staff: 26250 });
  });
});

test("a document can list subrentals without saying that they are", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-11-01 09:00:00", end: "2036-11-02 18:00:00" });
  await ok(assign(asA, a, project, await newAsset(asA, a)), "an asset: £20.00");
  await ok(api("/api/projects/newPayment.php", { formData: formData({
    projects_id: project, payments_type: 3, payments_amount: "100.00", payments_quantity: 2, payments_date: "2036-11-01", payments_comment: "Borrowed projector", payments_supplier: "Rival Rentals", payments_discount: "50",
  }) }), "a subrental from a supplier, half off");
  const document = async (options: string) => {
    const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=quote&finance=1&prices=1&discounts=1&assets=1&subHires=1&supplierNames=show${options}`);
    expect(page.status).toBe(200);
    // As it reads, rather than as the script that draws it spells it
    return page.body.replace(/\\u([0-9A-Fa-f]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16)));
  };
  // As it was: under its own heading with who supplied it, and on its own row of the totals
  const named = await document("");
  for (const text of ["Subrental Items", "Rival Rentals", "Borrowed projector"]) expect(named).toContain(text);
  expect(await documentSummary(asA, project, "quote", "&subHires=1")).toMatchObject({ "Equipment Total": "£20.00", "Subrentals (less £100.00)": "£100.00", "Grand Total": "£120.00" });
  // Without saying so: the line is there, and what it comes to is with the equipment
  const whiteLabel = await document("&subHiresAsEquipment=1");
  expect(whiteLabel).toContain("Borrowed projector");
  for (const text of ["Subrental", "Rival Rentals"]) expect(whiteLabel).not.toContain(text);
  const summary = await documentSummary(asA, project, "quote", "&subHires=1&subHiresAsEquipment=1");
  expect(summary).toMatchObject({ "Equipment SubTotal": "£220.00", Discounts: "-£100.00", "Equipment Total": "£120.00", "Grand Total": "£120.00" });
  expect(Object.keys(summary).join()).not.toContain("Subrental");
});

test("setting a custom price of 0 puts an asset back to its rates in the running totals too", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-10-01 09:00:00", end: "2036-10-02 18:00:00" });
  expect(await assign(asA, a, project, await newAsset(asA, a))).toMatchObject({ json: { result: true } });
  const [{ id }] = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ?", [project]);
  const priced = (total: number) => expectFinances(asA, a, project, { subTotal: total, discounts: 0, total, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: total, value: 10000, mass: 1 });
  for (const [price, total] of [["5.00", 500], ["0", 2000]] as const) {
    await ok(asA.api("/api/projects/assets/setPrice.php", { assetsAssignments: [id], assetsAssignments_customPrice: price }), "setting a price");
    await priced(total);
  }
});

test("crew with a price are charged as Staff lines that follow them, and the running totals keep up", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-06-01 09:00:00", end: "2036-06-02 18:00:00" });
  const staff = async (total: number) => expectFinances(asA, a, project, { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: total, grandTotal: total, value: 0, mass: 0 });
  await staff(0);
  const lines = () => dbQuery<{ id: number; amount: number; cost: number | null; quantity: number; comment: string; date: string }>(
    `SELECT payments.payments_id id, payments_amount amount, payments_cost cost, payments_quantity quantity, payments_comment comment, DATE(payments_date) date
     FROM payments JOIN crewAssignments ON crewAssignments.payments_id = payments.payments_id
     WHERE payments.projects_id = ? AND payments_type = 4 AND payments_deleted = 0 AND crewAssignments_deleted = 0 ORDER BY crewAssignments_id`, [project]);
  const add = async (users: string[], fields: Record<string, string>) => {
    const added = await api("/api/projects/crew/assign.php", { formData: formData({ projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", ...fields }), users });
    expect(added.json, "adding crew").toMatchObject({ result: true });
    return added.json.response.crewAssignments as number[];
  };
  const edit = (id: number, fields: Record<string, string>) => ok(api("/api/projects/crew/edit.php", { crewAssignments_id: id, ...fields }), "editing crew");

  // Without a price, crew cost the client nothing
  await add(["Unpriced Person"], {});
  expect(lines()).toEqual([]);
  // Two people in one go, at £28.00 an hour plus 25%, for 7.5 hours: £35.00 x 7.5 each, and £28.00 x 7.5 to us
  const [first, second] = await add(["Named One", "Named Two"], {
    crewAssignments_start: "2036-06-01T08:00", crewAssignments_quantity: "7.5", crewAssignments_rateUnit: "hour",
    crewAssignments_cost: "28.00", crewAssignments_priceMode: "percent", crewAssignments_markupPercent: "25",
  });
  const line = { amount: 26250, cost: 21000, quantity: 1, comment: "Rigger - 7.5 hours @ £35.00", date: "2036-06-01" };
  expect(lines()).toMatchObject([line, line]);
  await staff(52500);

  // A marked-up price follows its cost, and the line follows the role
  await edit(first, { crewAssignments_cost: "30.00", crewAssignments_role: "Head rigger" });
  expect(lines()[0]).toMatchObject({ amount: 28125, cost: 22500, comment: "Head rigger - 7.5 hours @ £37.50" });
  await staff(54375);
  // £30.00 plus £5.55, for 2 days
  await edit(first, { crewAssignments_quantity: "2", crewAssignments_rateUnit: "day", crewAssignments_priceMode: "amount", crewAssignments_markupAmount: "5.55" });
  expect(lines()[0]).toMatchObject({ amount: 7110, cost: 6000, comment: "Head rigger - 2 days @ £35.55" });
  await staff(33360);
  await edit(first, { crewAssignments_quantity: "1.5", crewAssignments_rateUnit: "week" });
  expect(lines()[0]).toMatchObject({ amount: 5333, cost: 4500, comment: "Head rigger - 1.5 weeks @ £35.55" });
  await staff(31583);
  // A flat rate is charged once, and a price set by hand stays put when the cost changes
  await edit(first, { crewAssignments_rateUnit: "flat", crewAssignments_price: "300" });
  await edit(first, { crewAssignments_cost: "100" });
  expect(lines()[0]).toMatchObject({ amount: 30000, cost: 10000, comment: "Head rigger - flat rate" });
  await staff(56250);
  // Mistakes change nothing
  for (const mistake of [{ crewAssignments_quantity: "lots" }, { crewAssignments_quantity: "0" }, { crewAssignments_price: "-5" }, { crewAssignments_rateUnit: "month" }, { crewAssignments_end: "2036-05-01T08:00" }]) {
    expect((await api("/api/projects/crew/edit.php", { crewAssignments_id: second, ...mistake } as Record<string, string>)).json, JSON.stringify(mistake)).toMatchObject({ result: false });
  }
  await staff(56250);

  // The line can only be changed by changing the crew
  const owned = lines()[0].id;
  for (const [endpoint, params] of [
    ["editPayment.php", { formData: formData({ payments_id: owned, payments_amount: "1.00" }) }],
    ["changePaymentCost.php", { payments_id: owned, payments_cost: "1.00" }],
    ["deletePayment.php", { payments_id: owned }],
  ] as const) {
    const refused = await api(`/api/projects/${endpoint}`, params);
    expect(refused.json, endpoint).toMatchObject({ result: false, error: { code: "CREW-LINE" } });
    expect(refused.json.error.message).toContain("Crew tab");
  }
  expect(lines()[0]).toMatchObject({ amount: 30000, cost: 10000 });

  // Taking the price off, or the person, takes the line with it. Putting a price back adds a new one
  await edit(first, { crewAssignments_price: "" });
  expect(lines()).toHaveLength(1);
  await staff(26250);
  await edit(first, { crewAssignments_price: "12.34" });
  await staff(27484);
  await ok(api("/api/projects/crew/unassign.php", { crewAssignments_id: second }), "removing crew");
  expect((await api("/api/projects/crew/unassign.php", { crewAssignments_id: second })).json, "removing them again").toMatchObject({ result: false });
  await staff(1234);
  await ok(api("/api/projects/crew/unassign.php", { crewAssignments_id: first }), "removing crew");
  expect(lines()).toEqual([]);
  await staff(0);

  await test.step("the business's default markup prices new crew that have a cost", async () => {
    const setDefault = (value: string) => ok(api("/api/instances/editInstance.php", { formData: formData({ instances_config_laborMarkupPercent: value }) }), "setting the default markup");
    await setDefault("20");
    try {
      const [marked] = await add(["Default Markup"], { crewAssignments_quantity: "3", crewAssignments_cost: "10.01" });
      // £10.01 plus 20% is £12.012 an hour, rounded to £12.01
      expect(dbQuery("SELECT crewAssignments_price price, crewAssignments_priceMode mode, crewAssignments_markupPercent markup, crewAssignments_rateUnit unit FROM crewAssignments WHERE crewAssignments_id = ?", [marked]))
        .toEqual([{ price: 1201, mode: "percent", markup: "20.00", unit: "hour" }]);
      await staff(3603);
      expect((await api("/api/instances/editInstance.php", { formData: formData({ instances_config_laborMarkupPercent: "lots" }) })).json).toMatchObject({ result: false });
    } finally {
      await setDefault("");
    }
    // Without a default, a cost on its own isn't charged for
    await add(["No Markup"], { crewAssignments_quantity: "3", crewAssignments_cost: "10.00" });
    await staff(3603);
  });
});

test("overtime, a minimum call and meal penalties are in the Staff line, and the running totals keep up", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-01 09:00:00", end: "2036-07-02 18:00:00" });
  const staff = async (total: number) => expectFinances(asA, a, project, { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: total, grandTotal: total, value: 0, mass: 0 });
  const line = () => dbQuery("SELECT payments_amount amount, payments_cost cost, payments_comment comment FROM payments WHERE projects_id = ? AND payments_type = 4 AND payments_deleted = 0", [project])[0];
  const rules = (overtime: Record<string, string>) => ok(api("/api/instances/crewRates/overtime.php", { overtime: JSON.stringify(overtime) }), "setting overtime rules");
  try {
    await rules({ dailyAfter: "10", dailyMultiplier: "1.5", doubleAfter: "12", doubleMultiplier: "2", minimumHours: "5", mealCost: "20", mealPrice: "30" });
    const added = await api("/api/projects/crew/assign.php", { users: ["Overtime Person"], formData: formData({
      projects_id: project, crewAssignments_role: "Rigger", crewAssignments_comment: "", crewAssignments_quantity: "13", crewAssignments_cost: "20", crewAssignments_price: "30",
    }) });
    const crew = added.json.response.crewAssignments[0] as number;
    const edit = (fields: Record<string, string>) => ok(api("/api/projects/crew/edit.php", { crewAssignments_id: crew, ...fields }), "editing crew");
    // 10 hours at £30, 2 at £45 and 1 at £60; to us, £20, £30 and £40
    expect(line()).toEqual({ amount: 45000, cost: 30000, comment: "Rigger - 13 hours @ £30.00 with overtime" });
    await staff(45000);
    await edit({ crewAssignments_mealPenalties: "2" });
    expect(line()).toEqual({ amount: 51000, cost: 34000, comment: "Rigger - 13 hours @ £30.00 with overtime and meal penalties" });
    await staff(51000);
    await edit({ crewAssignments_quantity: "3", crewAssignments_mealPenalties: "0" });
    expect(line()).toEqual({ amount: 15000, cost: 10000, comment: "Rigger - 3 hours @ £30.00 with a minimum call" });
    await staff(15000);

    // New rules leave them alone until they're next saved
    await rules({ minimumHours: "8" });
    await staff(15000);
    await edit({ crewAssignments_comment: "Only a comment" });
    await staff(15000);
    await edit({ crewAssignments_price: "31" });
    await staff(24800);
    await ok(api("/api/projects/crew/unassign.php", { crewAssignments_id: crew }), "removing crew");
    await staff(0);
  } finally {
    await rules({});
  }
});

test("custom days and weeks can't be negative,and -1 for both goes back to charging by the dates", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const created = await api("/api/projects/new.php", { projects_name: "Duration test", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId });
  const project: number = created.json.response.projects_id;
  await ok(api("/api/projects/changeProjectDeliverDates.php", {
    projects_id: project, projects_dates_deliver_start: "2036-02-01 09:00:00", projects_dates_deliver_end: "2036-02-03 18:00:00",
  }), "setting the dates");
  const duration = () => dbQuery<{ days: number | null; weeks: number | null }>(
    "SELECT projects_dates_finances_days days, projects_dates_finances_weeks weeks FROM projects WHERE projects_id = ?", [project],
  )[0];

  await ok(api("/api/projects/changeProjectFinanceDurationMaths.php", { projects_id: project, projects_dates_finances_days: 2, projects_dates_finances_weeks: 1 }), "setting days and weeks");
  expect(duration()).toEqual({ days: 2, weeks: 1 });

  // -1 days alone used to clear both, whatever the weeks were
  const negative = await api("/api/projects/changeProjectFinanceDurationMaths.php", { projects_id: project, projects_dates_finances_days: -1, projects_dates_finances_weeks: 3 });
  expect(negative.json).toMatchObject({ result: false });
  expect(duration()).toEqual({ days: 2, weeks: 1 });

  await ok(api("/api/projects/changeProjectFinanceDurationMaths.php", { projects_id: project, projects_dates_finances_days: -1, projects_dates_finances_weeks: -1 }), "going back to the dates");
  expect(duration()).toEqual({ days: null, weeks: null });
});

test("a project keeps the rates its assets were added at when an asset or its type is repriced, until it's updated to the current rates", async ({ asA, tenants: { a } }) => {
  const api = (endpoint: string, params: Parameters<Session["api"]>[1]) => asA.api(endpoint, { instances_id: a.instanceId, ...params });
  const type = { manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: "Rate change test type" };
  const createdType = await api("/api/assets/newAssetType.php", { formData: formData({
    ...type, assetTypes_dayRate: "5.00", assetTypes_weekRate: "15.00", assetTypes_value: "50.00", assetTypes_mass: 2,
  }) });
  const typeId: number = createdType.json.response.assetTypes_id;
  const newAsset = async () => (await api("/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: typeId }) })).json.response.assets_id as number;
  const byType = await newAsset();
  const ownRate = await newAsset();
  const customPriced = await newAsset();
  await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: ownRate, assets_dayRate: "8.00" }) }), "giving an asset its own rate");

  const none = { received: 0, sales: 0, subHire: 0, staff: 0 };
  const zero: Finances = { ...none, subTotal: 0, discounts: 0, total: 0, grandTotal: 0, value: 0, mass: 0 };
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-03-01 09:00:00", end: "2036-03-03 18:00:00" });
  await expectFinances(asA, a, project, zero);
  for (const asset of [byType, ownRate, customPriced]) await ok(api("/api/projects/assets/assign.php", { projects_id: project, assets_id: asset }), "assigning");
  const assignment = (asset: number, onProject = project) => dbQuery<{ id: number; dayRate: number | null; weekRate: number | null; customPrice: number | null }>(
    `SELECT assetsAssignments_id id, assetsAssignments_dayRate dayRate, assetsAssignments_weekRate weekRate, assetsAssignments_customPrice customPrice
     FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0`, [onProject, asset])[0];
  await ok(api("/api/projects/assets/setDiscount.php", { assetsAssignments: [assignment(byType).id], assetsAssignments_discount: 50 }), "discounting");
  await ok(api("/api/projects/assets/setPrice.php", { assetsAssignments: [assignment(customPriced).id], assetsAssignments_customPrice: "20.00" }), "setting a custom price");
  // 3 x £5.00 (half off) + 3 x £8.00 + £20.00
  const atOldRates: Finances = { ...none, subTotal: 5900, discounts: 750, total: 5150, grandTotal: 5150, value: 15000, mass: 6 };
  await expectFinances(asA, a, project, atOldRates);
  // The rates in effect when each asset was added are kept with the assignment
  expect(assignment(byType), "the rates saved for the asset priced by its type").toMatchObject({ dayRate: 500, weekRate: 1500 });
  expect(assignment(ownRate), "the rates saved for the asset with its own day rate").toMatchObject({ dayRate: 800, weekRate: 1500 });

  await ok(api("/api/assets/editAssetType.php", { formData: formData({
    ...type, assetTypes_id: typeId, assetTypes_dayRate: "10.00", assetTypes_weekRate: "15.00", assetTypes_value: "60.00", assetTypes_mass: 3,
  }) }), "editing the asset type");
  await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: ownRate, assets_dayRate: "9.00" }) }), "changing the asset's own rate");
  // The prices on the project stay as quoted; what the kit is worth and weighs still follows the assets
  const repriced: Finances = { ...atOldRates, value: 18000, mass: 9 };
  await expectFinances(asA, a, project, repriced);

  await test.step("a new project gets the new rates", async () => {
    const later = await newProject(asA, a, a.users.full.id, { start: "2036-03-10 09:00:00", end: "2036-03-12 18:00:00" });
    await expectFinances(asA, a, later, zero);
    for (const asset of [byType, ownRate]) await ok(api("/api/projects/assets/assign.php", { projects_id: later, assets_id: asset }), "assigning");
    // 3 x £10.00 + 3 x £9.00
    await expectFinances(asA, a, later, { ...none, subTotal: 5700, discounts: 0, total: 5700, grandTotal: 5700, value: 12000, mass: 6 });
  });

  await test.step("updating the first project to the current rates", async () => {
    // A dry run says what the update would do, and changes nothing
    const preview = await api("/api/projects/assets/refreshRates.php", { projects_id: project, dryRun: 1 });
    expect(preview.json).toMatchObject({ result: true, response: { changed: false, before: { total: { amount: "5150" } }, after: { total: { amount: "6200" } } } });
    // Line by line: the custom-priced asset gets the new rates saved too, but keeps its price
    const lines = Object.fromEntries(preview.json.response.lines.map((line: any) => [line.assetsAssignments_id, { dayRate: line.dayRate, price: line.price, unchangedBecause: line.priceUnchangedBecause }]));
    expect(lines).toEqual({
      [assignment(byType).id]: { dayRate: { before: "£5.00", after: "£10.00" }, price: { before: "£7.50", after: "£15.00" }, unchangedBecause: null },
      [assignment(ownRate).id]: { dayRate: { before: "£8.00", after: "£9.00" }, price: { before: "£24.00", after: "£27.00" }, unchangedBecause: null },
      [assignment(customPriced).id]: { dayRate: { before: "£5.00", after: "£10.00" }, price: { before: "£20.00", after: "£20.00" }, unchangedBecause: "CUSTOM_PRICE" },
    });
    expect(preview.json.response.before).toMatchObject({ formattedSubTotal: "£59.00", formattedDiscounts: "£7.50", formattedTotal: "£51.50" });
    expect(preview.json.response.after).toMatchObject({ formattedSubTotal: "£77.00", formattedDiscounts: "£15.00", formattedTotal: "£62.00" });
    await expectFinances(asA, a, project, repriced);

    const refreshed = await api("/api/projects/assets/refreshRates.php", { projects_id: project });
    expect(refreshed.json).toMatchObject({ result: true, response: { changed: true, before: { total: { amount: "5150" } }, after: { total: { amount: "6200" } } } });
    // 3 x £10.00 (half off) + 3 x £9.00 + £20.00: the custom price stands
    await expectFinances(asA, a, project, { ...repriced, subTotal: 7700, discounts: 1500, total: 6200, grandTotal: 6200 });
    expect(assignment(byType)).toMatchObject({ dayRate: 1000, weekRate: 1500 });
    expect(assignment(ownRate)).toMatchObject({ dayRate: 900, weekRate: 1500 });
    expect(assignment(customPriced).customPrice, "the custom price is kept").toBe(2000);
    expect(dbQuery("SELECT auditLog_id FROM auditLog WHERE auditLog_actionType = 'REFRESH-RATES' AND projects_id = ?", [project]), "an audit log entry").toHaveLength(1);
  });

  await test.step("an asset swapped for another comes off at its saved rates, and the new one goes on at its current rates", async () => {
    await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: ownRate, assets_dayRate: "12.00" }) }), "repricing the asset again");
    const spare = await newAsset();
    await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: spare, assets_dayRate: "4.00" }) }), "giving the spare its own rate");
    await ok(api("/api/projects/assets/swap.php", { assetsAssignments_id: assignment(ownRate).id, assets_id: spare }), "swapping");
    expect(assignment(spare)).toMatchObject({ dayRate: 400, weekRate: 1500 });
    // 3 x £10.00 (half off) + 3 x £4.00 + £20.00
    await expectFinances(asA, a, project, { ...repriced, subTotal: 6200, discounts: 1500, total: 4700, grandTotal: 4700 });

    await ok(api("/api/assets/editAsset.php", { formData: formData({ assets_id: spare, assets_dayRate: "6.00" }) }), "repricing the spare");
    await ok(api("/api/assets/delete.php", { assets_id: spare }), "deleting it");
    // It comes off at the £4.00 it was charged at
    await expectFinances(asA, a, project, { ...repriced, subTotal: 5000, discounts: 1500, total: 3500, grandTotal: 3500, value: 12000, mass: 6 });
  });
});

// transfer.php copies the asset into the other business as a new asset and archives the original, which stays on the
// projects it was booked on, priced as before. (So the item can then be booked in the other business on the same dates.)
test("transferring an asset that's on a project to another business leaves that project's finances as they were", async ({ playwright, seeded, tenants: { a, b, sharedUser } }) => {
  const context = await playwright.request.newContext({ baseURL: BASE_URL });
  const asShared = await newSession(context, sharedUser.email, seeded.password);
  const inA = (endpoint: string, params: Parameters<Session["api"]>[1]) => asShared.api(endpoint, { instances_id: a.instanceId, ...params });
  // B has its own type for the asset to become, at a different rate
  const typeInB = await asShared.api("/api/assets/newAssetType.php", { instances_id: b.instanceId, formData: formData({
    manufacturers_id: b.manufacturerId, assetCategories_id: b.categoryId, assetTypes_name: "Transfer test type",
    assetTypes_dayRate: "20.00", assetTypes_weekRate: "60.00", assetTypes_value: "300.00", assetTypes_mass: 5,
  }) });
  const bTypeId: number = typeInB.json.response.assetTypes_id;

  const asset: number = (await inA("/api/assets/newAssetFromType.php", { formData: formData({ assetTypes_id: a.assetTypeId }) })).json.response.assets_id;
  const project: number = (await inA("/api/projects/new.php", { projects_name: "Transfer test", projects_manager: sharedUser.id, projectsType_id: a.projectTypeId })).json.response.projects_id;
  await ok(inA("/api/projects/changeProjectDeliverDates.php", {
    projects_id: project, projects_dates_deliver_start: "2036-04-01 09:00:00", projects_dates_deliver_end: "2036-04-03 18:00:00",
  }), "setting the dates");
  const none = { discounts: 0, received: 0, sales: 0, subHire: 0, staff: 0 };
  await expectFinances(asShared, a, project, { ...none, subTotal: 0, total: 0, grandTotal: 0, value: 0, mass: 0 });
  await ok(inA("/api/projects/assets/assign.php", { projects_id: project, assets_id: asset }), "assigning");
  await expectFinances(asShared, a, project, { ...none, subTotal: 3000, total: 3000, grandTotal: 3000, value: 10000, mass: 1 });

  await ok(inA("/api/assets/transfer.php", { assets_id: asset, new_instances_id: b.instanceId, assetTypes_id: bTypeId }), "transferring");
  expect(dbQuery("SELECT assetTypes_id FROM assets WHERE instances_id = ? AND assets_id > ? AND assetTypes_id = ?", [b.instanceId, asset, bTypeId])).toHaveLength(1);
  expect(dbQuery<{ archived: string | null }>("SELECT assets_archived archived FROM assets WHERE assets_id = ?", [asset])[0].archived).not.toBeNull();
  await expectFinances(asShared, a, project, { ...none, subTotal: 3000, total: 3000, grandTotal: 3000, value: 10000, mass: 1 });
  await context.dispose();
});

test("the totals come after the equipment list on quotes and invoices", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-09-01 09:00:00", end: "2036-09-02 18:00:00" });
  expect(await assign(asA, a, project, await newAsset(asA, a))).toMatchObject({ json: { result: true } });
  for (const [type, label] of [["quote", "Grand Total"], ["invoice", "Grand Total Outstanding"]] as const) {
    const page = await asA.page(`/project/projectInvoice.php?id=${project}&type=${type}&finance=1&assets=1&prices=1`);
    expect(page.status, `opening the ${type}`).toBe(200);
    const totals = page.body.indexOf(`text: "${label}"`);
    // The PDF is built in the browser from a script, where Twig's JS escaping writes spaces as "\u0020"
    const equipment = page.body.lastIndexOf(`${a.marker} asset type`.replace(/[^A-Za-z0-9,._]/g, (c) => `\\u${c.charCodeAt(0).toString(16).toUpperCase().padStart(4, "0")}`));
    expect(totals, `the ${type} has its totals`).toBeGreaterThan(-1);
    expect(equipment, `the ${type} lists the asset's type`).toBeGreaterThan(-1);
    // Nothing the client is charged for should come after the figure they're asked to pay
    expect(totals, `the ${type}'s totals come after its equipment list`).toBeGreaterThan(equipment);
  }
});
