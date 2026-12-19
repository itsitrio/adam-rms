---
sidebar_position: 3
title: Assets on a Project
---

# Assets on a Project

The equipment on a project decides what you pick and send out, and most of what you charge. An asset on a project is booked for the project's **Dates assets in use**, and can't be booked on another project on the same dates.

The assets tabs only appear when the project's type uses assets.

## Adding assets

You need the **Projects - Project Assets: Create - Assign and Unassign** permission, and the project's **Dates assets in use** must be set (see [The Project Page](./overview#dates-and-pricing)).

1. On the project, click the **Add Assets** tab. The assets page opens with the project chosen in **Project to assign assets to**, so it only offers what's free on the project's dates.
2. Search for the equipment you need, as described in [Finding Assets](../assets/finding-assets).
3. Use the add button on each asset to put it on the project. For an asset type you have several of, open it to choose which ones. For an [unserialized asset](../assets/unserialized-assets), such as cable, you're asked how many units you need.
4. Click **Back to** *the project's name* at the top to return to the project.

![The assets page opened from a project, with the project already chosen in Project to assign assets to](/img/screenshots/project-add-assets.png)

Assets that are linked to the asset you add (such as a case and what's in it) are added with it, marked with a link icon.

To add every asset in the business that's free on the project's dates, click the dolly button at the top right of the overview's first card. This needs the **Projects - Project Assets: Create - Assign all Business Assets** permission.

If you belong to more than one business, you can also add another business's equipment by choosing it under **Business** on the assets page. The Assets List then has a tab for each business, and a **Total** tab.

## The Assets List

The **Assets List** tab lists the equipment on the project by category, with each type's quantity, status, weight, price and discounted price. Click a type that has several assets to see them, or click **Expand** to open them all. Each asset shows its tag, its asset type's custom fields, any flags or blocks from maintenance, and where it was last scanned.

![The Assets List of a project, grouped by category, with each line's status, mass, price and discounted price, and the buttons along the top](/img/screenshots/project-assets.png)

Above the list it says how many assets there are, their total weight, and the duration they're charged for.

### Changing assets

Tick the assets you want to change, then use the buttons along the top of the list. Hover over a button to see its name. Some only appear if you have the permission for them.

| Button | What it does | Permission |
| --- | --- | --- |
| **Set comment for assignment** (speech bubble) | Adds a note beside the selected assets on this project, such as a DMX address or a gel color. Leave it blank to remove the comment. | Projects - Project Assets: Edit - Assignment Comment |
| **Set discount** (%) | Takes a percentage off the selected assets: 20 charges 80% of the price, 100 makes them free, 0 is full price. | Projects - Project Assets: Edit - Discount |
| **Set custom price** (coins) | Charges a fixed price for the selected assets, whatever the project's duration. A custom price of 0 removes it. | Projects - Project Assets: Edit - Custom Price |
| **Update to current rates** (circular arrow) | See [below](#prices-and-rates). | Projects - Project Assets: Edit - Custom Price |
| **Place in quote section** (layers) | Puts the selected assets under one of your quote headings. See [Quote Layout](./documents#quote-layout). | Projects - Project Assets: Edit - Quote Sections and Lines |
| **Hide from quotes & invoices** (crossed-out eye) | Leaves the selected assets off quotes and invoices, or out of the totals. See [Hiding lines](./documents#hiding-lines-from-quotes-and-invoices). | Quote Sections and Lines, or Custom Price |
| **Published line item names** (mask) | Shows assets by a published name on documents. See [Published line item names](./documents#published-line-item-names). | Projects - Project Assets: Edit - Quote Sections and Lines |
| **Set status** (clipboard) | Sets the [asset status](./dispatch) of the selected assets, or of all of them if none are selected. | Projects - Project Assets: Edit - Assignment Status |
| **Swap Asset** (two arrows) | Replaces one selected asset with another of the same type that's free, chosen by tag. Useful when the warehouse picks a different unit. | Projects - Project Assets: Create - Assign and Unassign |
| **Remove assets** (bin) | Takes the selected assets off the project. | Projects - Project Assets: Create - Assign and Unassign |

The discount, price and rate buttons only appear when the project's type uses finance.

For an unserialized asset, click the number of units (such as **12x**) to change how many the project needs.

### Prices and rates

Unless it has a custom price, each asset is charged its day rate for each day and its week rate for each week of the project's **Project duration for asset pricing purposes** (on the [overview](./overview#dates-and-pricing)), less any discount. The rates come from the asset, or from its asset type if the asset has none.

An asset keeps the rates it had when it was added to the project, so changing your prices doesn't change projects you've already quoted. To re-price a project at today's rates, click **Update to current rates** on the Assets List or the Finance tab. You're shown each line whose rates have changed and the totals before and after, and nothing changes until you click **Update**. Custom prices and discounts stay as they are.
