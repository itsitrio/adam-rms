import { cacheCdn } from "../cdn";
import { loggedInState } from "../fixtures";
import { expect, test } from "../tenants";

/**
 * The Assets, Clients and Projects lists on a phone and a tablet: a search box at the top, the filters in use as
 * chips, and the other filters in a sheet that slides up from the bottom of a phone's screen (static-assets/js/
 * searchFilters.js) or in a column beside the results on a tablet.
 */

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };
const tablet = { viewport: { width: 820, height: 1180 }, hasTouch: true };
let state: Awaited<ReturnType<typeof loggedInState>>;

test.beforeAll(async ({ browser, tenants: { a, password } }) => {
  state = await loggedInState(browser, a.users.full.email, password);
});

test.describe("on a phone", () => {
  test.use(phone);

  test("the first asset is on the first screen, and the filters open in a sheet and show as chips", async ({ page, tenants: { a } }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
    const keyword = `${a.marker} asset type`;
    await page.goto(`/assets.php?keyword[]=${encodeURIComponent(keyword)}`);

    // Results straight after the search box, not two screens down
    const firstName = page.locator(".assetCardGrid .assetCardName").first();
    await expect(firstName).toContainText(keyword);
    const box = (await firstName.boundingBox())!;
    expect(box.y + box.height).toBeLessThanOrEqual(844);
    await expect(page.locator("#assetSearchKeyword")).toHaveValue(keyword);

    // The filters are out of the way until "Filters" is tapped
    const sheet = page.locator("#assetFilterSheet");
    const toggle = page.locator(".filterChip-toggle");
    await expect(sheet).toBeHidden();
    await expect(toggle).toHaveText("Filters");
    await toggle.tap();
    await expect(sheet).toBeVisible();
    await expect(sheet).toHaveAttribute("role", "dialog");
    expect(await sheet.evaluate((el) => el.contains(document.activeElement))).toBe(true);
    await page.keyboard.press("Escape");
    await expect(sheet).toBeHidden();
    await expect(toggle).toBeFocused();

    // A choice in a Select2 list opens above the sheet, and each filter chosen becomes a chip
    await toggle.tap();
    await sheet.locator("#assetSearchSort + .select2 .select2-selection").tap();
    await page.locator(".select2-container--open .select2-results__option", { hasText: "Alphabetical (Z-A)" }).tap();
    await sheet.getByText("Hide asset images").tap();
    await sheet.getByRole("button", { name: "Show results" }).tap();
    await page.waitForURL(/hideimages=1/);
    expect(new URL(page.url()).searchParams.getAll("keyword[]")).toEqual([keyword]);
    await expect(toggle).toHaveText("Filters · 2");
    const chips = page.locator(".filterChip:not(.filterChip-toggle)");
    await expect(chips).toHaveText(["Sort: Alphabetical (Z-A)", "Images hidden"]);
    await expect(sheet).toBeHidden();

    // Tapping a chip clears that filter only
    await page.getByRole("button", { name: "Remove filter: Images hidden" }).tap();
    await page.waitForURL((url) => !url.searchParams.has("hideimages"));
    expect(new URL(page.url()).searchParams.get("sort")).toBe("alphabet-d");
    await expect(chips).toHaveText(["Sort: Alphabetical (Z-A)"]);
    await expect(page.locator(".assetCardGrid .assetCardName").first()).toBeVisible();
  });

  test("the clients and projects lists keep their search box and filters within the screen", async ({ page, tenants: { a } }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);

    await page.goto("/clients.php?archive=1");
    await expect(page.locator("#clientFilterSheet")).toBeHidden();
    await expect(page.locator(".filterChip-toggle")).toHaveText("Filters · 1");
    await page.locator(".filterChip-toggle").tap();
    await expect(page.locator("#clientsShowArchived")).toBeChecked();
    await page.locator("#clientFilterSheet .filterSheet-close").tap();
    await expect(page.locator("#clientFilterSheet")).toBeHidden();
    await page.getByRole("button", { name: "Remove filter: Archived clients" }).tap();
    await page.waitForURL((url) => !url.searchParams.has("archive"));
    await expect(page.getByRole("link", { name: `${a.marker} client` }).first()).toBeVisible();

    await page.goto(`/project/list.php?client=${a.clientId}`);
    const search = page.getByRole("searchbox", { name: "Search projects by name, client or number" });
    // The whole row bar its 44px button (tap-targets.spec.ts)
    expect((await search.boundingBox())!.width).toBeGreaterThan(220);
    await page.getByRole("link", { name: `Remove filter: Client: ${a.marker} client` }).tap();
    await page.waitForURL((url) => !url.searchParams.has("client"));
    await expect(page.getByRole("link", { name: /^Remove filter/ })).toHaveCount(0);
    // The other filters are in the sheet, and choosing one there waits for "Show results"
    await page.locator(".filterChip-toggle").tap();
    const sheet = page.locator("#projectsFilterSheet");
    await sheet.getByRole("combobox", { name: "Manager" }).selectOption(String(a.users.full.id));
    await sheet.getByRole("button", { name: "Show results" }).tap();
    await page.waitForURL((url) => url.searchParams.get("manager") === String(a.users.full.id));
    await expect(page.getByRole("link", { name: /^Remove filter: Manager/ })).toBeVisible();
  });
});

test.describe("on a tablet", () => {
  test.use(tablet);

  test("the asset filters are a column beside the results", async ({ page, tenants: { a } }) => {
    await cacheCdn(page.context());
    await page.context().addCookies(state.cookies);
    await page.goto(`/assets.php?keyword[]=${encodeURIComponent(`${a.marker} asset type`)}&view=table`);
    const sheet = page.locator("#assetFilterSheet");
    await expect(sheet).toBeVisible();
    await expect(page.locator(".filterChip-toggle")).toBeHidden();
    const filters = (await sheet.boundingBox())!;
    const results = (await page.locator("#assetSearchTable").boundingBox())!;
    const bar = (await page.locator(".searchLayout-bar").boundingBox())!;
    expect(filters.x + filters.width).toBeLessThanOrEqual(results.x);
    expect(filters.x + filters.width).toBeLessThanOrEqual(bar.x);
    expect(Math.abs(filters.y - bar.y)).toBeLessThan(2);
    // The results start straight after the search box, not after the (taller) filters
    expect(results.y).toBeLessThan(filters.y + filters.height);

    // Words separated by commas are searched for separately, as the keyword box before it did
    await page.locator("#assetSearchKeyword").fill(`${a.marker} asset type, no such asset ${Date.now()}`);
    await page.locator("#assetSearchKeyword").press("Enter");
    await page.waitForURL((url) => url.searchParams.getAll("keyword[]").length === 2);
    expect(new URL(page.url()).searchParams.get("view")).toBe("table");
    await expect(page.locator("#assetSearchTable tbody tr", { hasText: `${a.marker} asset type` })).toHaveCount(1);
  });
});
