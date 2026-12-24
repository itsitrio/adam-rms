import { expect, formData, mentions, test } from "../tenants";

/**
 * An asset type whose assets are all archived (issue #152): the assets page lists it when archived assets are shown,
 * and its links must open the type's page, not the 404 page.
 */

const notFound = "Oops! Page not found.";
/** The asset.php links in a page's HTML that name an asset type, as the browser would follow them */
const typeLinks = (html: string, typeId: number) =>
  [...html.matchAll(/href="([^"]*asset\.php\?id=(\d+)[^"]*)"/g)].filter((match) => Number(match[2]) === typeId).map((match) => match[1].replace(/&amp;/g, "&"));

test("an asset type with only archived assets opens from the assets page and from an asset's View All", async ({ asA, tenants: { a } }) => {
  const name = `Archived type ${Date.now()}`;
  const type = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: name, assetTypes_description: "", assetTypes_dayRate: "1.00", assetTypes_weekRate: "3.00",
  }) });
  expect(type.json, "creating the asset type").toMatchObject({ result: true });
  const typeId: number = type.json.response.assetTypes_id;
  const assets: { id: number; tag: string }[] = [];
  for (let i = 0; i < 2; i++) {
    const asset = await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: typeId }) });
    expect(asset.json, "adding an asset").toMatchObject({ result: true });
    assets.push({ id: asset.json.response.assets_id, tag: String(asset.json.response.assets_tag) });
  }
  // One archived, one not: the type's page leaves the archived asset out unless asked for it
  expect((await asA.api("/api/assets/archive.php", { instances_id: a.instanceId, assets_id: assets[0].id, reason: "Sold", date: "2024-02-01" })).json).toMatchObject({ result: true });
  const mixed = await asA.page(`/asset.php?id=${typeId}&instance=${a.instanceId}`);
  expect(mixed.body).toContain(`asset=${assets[1].id}`);
  expect(mixed.body).not.toContain(`asset=${assets[0].id}&`);

  expect((await asA.api("/api/assets/archive.php", { instances_id: a.instanceId, assets_id: assets[1].id, reason: "Sold", date: "2024-02-01" })).json).toMatchObject({ result: true });

  // Both views of the assets page, with archived assets shown
  for (const view of ["grid", "table"]) {
    const list = await asA.page(`/assets.php?keyword[]=${encodeURIComponent(name)}&showarchived=1&view=${view}&instance=${a.instanceId}`);
    const links = typeLinks(list.body, typeId);
    expect(links.length, `links to the type in the ${view} view`).toBeGreaterThan(0);
    for (const link of new Set(links)) {
      const opened = await asA.page(link);
      expect(mentions(opened, notFound), `${view} view link ${link}`).toBe(false);
      for (const asset of assets) expect(opened.body, link).toContain(`asset=${asset.id}&`);
    }
  }

  // "View All" on an archived asset's own page, in the side card and above the tabs
  const one = await asA.page(`/asset.php?id=${typeId}&asset=${assets[0].id}&instance=${a.instanceId}`);
  expect(one.body).toContain("Asset Archived");
  const viewAll = [...one.body.matchAll(/href="(\?id=[^"]*)"[^>]*>(?:<b>)?View All/g)].map((match) => match[1].replace(/&amp;/g, "&"));
  expect(viewAll).toHaveLength(2);
  for (const link of viewAll) {
    const opened = await asA.page(`/asset.php${link}`);
    expect(mentions(opened, notFound), `View All link ${link}`).toBe(false);
    for (const asset of assets) expect(opened.body, link).toContain(`asset=${asset.id}&`);
  }

  // A link with nothing but the type (an old bookmark, or another page's) shows the archived assets, marked as such
  const bare = await asA.page(`/asset.php?id=${typeId}`);
  expect(mentions(bare, notFound)).toBe(false);
  expect(bare.body.match(/badge-secondary">Archived</g)).toHaveLength(2);
});
