---
sidebar_position: 2
title: Finding Assets
help_for: [assets.php]
---

# Finding Assets

The **Assets** page, under **ASSETS** in the side menu, lists your business's equipment and lets you search it, check what's available on given dates, and add assets to a project.

![The Assets page in grid view, showing a card for each asset type with its picture, category, manufacturer, mass, rates and number of units](/img/screenshots/assets-list.png)

## Searching

Type in the **Search assets** box at the top of the page and press Enter (or click the magnifying glass). It matches the asset type name, its description and the manufacturer's name. Separate several words with commas to find any of them.

The other filters are in the **Filters** column to the left of the results. On a phone they're out of the way until you tap **Filters**, under the search box: a panel slides up from the bottom of the screen. Choose what you want and click **Show results**.

![The asset filters, with fields for tag, manufacturer, group, category, business, project, where it is now, sort order and results per page](/img/screenshots/assets-search.png)

| Filter | What it does |
| --- | --- |
| **Tag** | Matches asset tags, such as `A-0088`. It doesn't search barcode values; use the [barcode scanner](./asset-barcodes#scanning-barcodes) for that. |
| **Manufacturer** | Only show assets from these manufacturers. |
| **Group** | Only show assets in these [groups](./asset-groups). |
| **Category** | Only show assets in these categories. |
| **Business** | Search another business you belong to. |
| **Project to assign assets to** | Pick a project to add assets to it from the results (see [Adding assets to a project](#project)). Shown if you can assign assets to projects. |
| **Show availability between** | Pick dates to see which assets are free then. Shown instead of the project field if you can't assign assets. |
| **Where it is now** | **Anywhere**, **In the warehouse**, **Out on a project**, **In, but not in its home location** or **Not recorded**. |
| **Sort by** | Weekly price (low to high or high to low), value, name (A-Z or Z-A), mass, or date added. |
| **Number of results per page** | 10, 20, 50 or 100. |

Below the fields are three options:

- **Show assets linked to others**: include assets that are [linked](./assets.md#editing-an-asset) to another asset. These are hidden by default.
- **Show archived assets**: include assets that have been archived.
- **Hide asset images**: show category icons instead of pictures, which is quicker on a slow connection.

Each filter in use is shown as a chip under the search box, such as **In the warehouse** or **Sort: Value (high-low)**. Click a chip's **×** to take that filter off and search again. On a phone, **Filters** shows how many are in use, and you can swipe the row of chips sideways to see them all.

The line above the results says how many were found.

## Grid and table views

Use the **Grid view** and **Table view** buttons above the results to switch between cards and a table.

![The Assets page in table view, with columns for name, category, manufacturer, mass, value, day rate, week rate and units](/img/screenshots/assets-table.png)

Each result is an asset type. It shows the type's name, picture, category, manufacturer, mass, value and day and week rates, and how many units your business owns. If you've chosen dates or a project, it also shows how many are available then. When a type has only one asset, its card also shows that asset's tag, where it is now and any values set on the asset itself.

Click the info button on a result to open it (see [Assets](./assets.md)).

## Checking availability

Pick dates in **Show availability between** (or a project, which uses the project's dates) and click **Show results**. Each result shows a check mark if it's free for those dates and a cross if it isn't. For a type with several assets, click the button to see each asset's availability.

## Adding assets to a project {#project}

You can add assets to a project from the search results if you're allowed to assign assets to projects.

1. Choose the project in **Project to assign assets to** and click **Show results**.
2. Click the basket button on a result to add the asset. For a type with several assets, a list of its assets opens: add the ones you want, or click **Add all of these assets to the project**.
3. For an [unserialized asset](./unserialized-assets), enter how many units the project needs.

Click the basket button again to take an asset off the project. Some buttons are disabled, with a reason when you point at them: the asset is being archived, it's already on another project at the same time, or a [maintenance job](./maintenance) has blocked it from being assigned.

If you came from a project, a **Back to** link at the top of the page returns you to it. See [Assets in Projects](../projects/assets) for what happens next.

## Exporting

The **Excel Export** and **CSV Export** buttons on the **Assets** card download your business's asset list as a spreadsheet.

## Assets in a location

The asset list can be filtered to what's stored in one location, from that location's page (see [Locations](../business/locations)). The card then says which location it's showing; click the **×** on the **Stored at** chip to see everything again.
