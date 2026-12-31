---
sidebar_position: 4
title: Dispatching Assets
---

# Dispatching Assets

Each asset on a project has an **asset status** that tracks where it's up to, such as picked, tested, packed, dispatched or returned. Your business chooses the statuses and their order under [asset statuses](../business/business-settings), and says which one means the equipment **leaves the warehouse** and which means it's back.

You can set statuses from the Assets List (the **Set status** button, see [Assets on a Project](./assets#changing-assets)), but the **Asset Dispatch** tab is made for it. To change a status you need the **Projects - Project Assets: Edit - Assignment Status** permission.

## The Asset Dispatch tab

Statuses are grouped into the parts of the equipment's journey: **In the warehouse** until the status that sends it out, then **Out on the job**, then **Back in the warehouse** from the status that brings it back. (A status that moves equipment to one of your locations starts a part named after that location.) The buttons at the top of the tab show how many assets are in each part. Click one to see its statuses; the tab opens on the first part that has assets in it.

![The Asset Dispatch tab as a board: the In the warehouse, Out on the job and Back in the warehouse buttons, the scan box, and a column for each warehouse status with a card for each asset](/img/screenshots/project-dispatch.png)

Assets that haven't been given a status yet are at the first status. **Search tag or name** narrows what's shown to the assets you type.

An asset shows its tag (click it to open the asset) and, if the asset is held, a badge: an orange flag for a hold that warns, a red no-entry sign for one that blocks. Hover over the badge to see why, or click it to open the maintenance job.

If the project has equipment from more than one business, each business has its own tab.

### Board and List

On a computer or tablet, **Board** and **List** at the top right switch between two views. Your choice is remembered on that device.

- **Board** has a column for each status in the part you're looking at. A status with nothing at it is a narrow strip, and a dashed strip at the right is the first status of the next part. Drag a card to another column or strip to move it there, or click **›** on the card to send it to the next status. Click the dashed strip to go to that part.
- **List** has a row for each asset, with its status, how far through the statuses it is, any holds, and a button named after the next status. Click a status above the list to see only the assets at it.

A phone always shows the list, with the assets under a heading for each status.

A next-status button is filled in when it takes the asset into the next part of the journey, for example out of the warehouse.

### Moving several assets at once

1. Tick the assets. On the board the tick box appears when you point at a card. **Select all** ticks every asset shown.
2. In the bar at the bottom, choose where they go in **Move to**. If the assets you ticked are all at the same status, the next one is already chosen.
3. Click **Move assets**.

This is also how to move an asset back a status in the list.

## Scanning assets

Scanning sets each asset you scan to the status you choose, so you can work through a pile of equipment without finding each one on the screen.

On a computer or tablet, use the scan box at the top of the tab:

1. Choose the status after **moves it to**.
2. Click in **Scan or type a tag**, then scan a barcode with a USB or Bluetooth scanner, or type an asset's tag or barcode and press Enter. Repeat for each asset.

The line under the box says what the scan did. Click **Undo** on it to put the asset back where it was.

To scan with the device's camera, click **Use camera** (on a phone, **Scan assets** at the bottom of the screen):

1. Choose the status under **Each scan moves the asset to**. The line below says how many of the project's assets have got that far.
2. Click **Start Camera Scanning** and point the camera at each barcode, or use the text box.
3. Each scan is listed, newest first, with **Undo**. Click **Done** when you've finished.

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
