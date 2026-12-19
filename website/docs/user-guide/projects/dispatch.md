---
sidebar_position: 4
title: Dispatching Assets
---

# Dispatching Assets

Each asset on a project has an **asset status** that tracks where it's up to, such as picked, tested, packed, dispatched or returned. Your business chooses the statuses and their order under [asset statuses](../business/business-settings), and says which one means the equipment **leaves the warehouse** and which means it's back.

You can set statuses from the Assets List (the **Set status** button, see [Assets on a Project](./assets#changing-assets)), but the **Asset Dispatch** tab is made for it. To change a status you need the **Projects - Project Assets: Edit - Assignment Status** permission.

## The dispatch board

The **Asset Dispatch** tab shows a column for each status, with the project's assets in the column of the status they're at. Assets that haven't been given a status yet are in the first column.

![The Asset Dispatch board, with columns from Pending pick through Picked, Prepping, Tested, Packed and Dispatched, and a card for each asset with « and » buttons](/img/screenshots/project-dispatch.png)

To move an asset on, click **»** on its card, or **«** to move it back. You can also drag a card to another column.

A card shows the asset's tag (click it to open the asset) and, if the asset is held, a badge: an orange flag for a hold that warns, a red no-entry sign for one that blocks. Hover over the badge to see why, or click it to open the maintenance job.

If the project has equipment from more than one business, each business has its own tab and board.

## Quick Dispatch

For setting many assets at once by their tag:

1. Click the truck button beside the business's tab (**Quick Dispatch**).
2. Choose the status under **Set Asset Status to**.
3. Type an **Asset Tag** and press Enter. Repeat for each asset.

## Barcode Dispatch

1. Click the barcode button beside the business's tab (**Barcode Dispatch**).
2. Choose the status under **Set Asset Status to**.
3. Scan each asset's barcode with your device's camera, or with a USB or Bluetooth scanner (or type the barcode in). Each asset you scan is moved to that status.

See [Asset Barcodes](../assets/asset-barcodes) for the ways to scan.

If you scan an asset that isn't on the project, you're asked whether to add it. Click **OK** to add it and set its status in one go, which lets you pick straight from the shelves without adding everything to the project first. Adding it needs the **Projects - Project Assets: Create - Assign and Unassign** permission as well.

## Sending out held assets

An asset can be held by a [maintenance job](../assets/maintenance), or by a hold put on the asset itself, so that it shouldn't go out until it's fixed or checked. When you move held assets to a status that leaves the warehouse:

- a hold that **warns** asks **Send out held assets?**, listing the holds. Click **Send anyway** to send them.
- a hold that **blocks** asks **Sign off sending out held assets?**. Only send them if you're happy they're fine to go, for example because you've just tested them, then click **Send anyway**.
- a block that can't be overridden stops the change, and says why.

When you send held assets anyway, the project's history records who sent them and which holds they were told about.

## Skipping the send-out status

If you move assets past the status that sends them out of the warehouse (for example straight from Packed to Returned), you're asked **Did they go out?**:

- **Yes, they went out**, if the equipment really did go out and you're catching the statuses up.
- **No, they stayed in the warehouse**, if you're only tidying the statuses up.

Your answer is recorded in the project's history, so the asset's movements stay right.
