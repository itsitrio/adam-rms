---
sidebar_position: 4
title: Unserialized Assets
---

# Unserialized Assets

Most assets in AnthroRMS are **serialized**: one asset stands for one physical item, with its own tag, barcode and history. That suits a moving light or a mixing desk, where it matters which one went out on which job.

Some stock isn't worth tracking that way. Gel frames, cable ties, safety bonds and sandbags are interchangeable, and nobody needs to know which one came back. For those, make an **unserialized** asset: one asset that holds a quantity of identical units. Projects take as many units as they need, and the rest stay available.

![An unserialized asset holding 24 units, with its booking calendar showing how many units each project takes](/img/screenshots/asset-unserialised.png)

## Making an unserialized asset

1. On the [New Asset](./new-assets) page, choose the asset type as usual.
2. Tick **Unserialized asset**.
3. Enter the **Quantity Held**: how many units your business owns.
4. Click **Save**.

To change an existing asset, open it and go to **Edit** → **Details**: the same option and quantity are there. You need permission to edit assets.

An unserialized asset still has a tag and a barcode, so you can label the box or shelf the units are kept in.

## Units on projects

When you add an unserialized asset to a project, you're asked how many units the project needs. You need permission to assign assets to projects.

Availability is counted by the unit. If you hold 50 gel frames and two projects at the same time have taken 30 and 15, then 5 are left, and a third project that asks for 10 is told only 5 are available. Projects whose status releases their assets don't hold any.

The asset appears on a project once, however many units it takes, with the number of units next to its tag (such as `12x`). Click the number to change how many units the project needs (see [Assets in Projects](../projects/assets)).

Mass, value and hire prices are **per unit** and multiplied by the number of units taken. A project with 12 units of a 0.2 kg item carries 2.4 kg for it. That's true of a custom price on the project too: enter the price of one unit.

## Units out of order

A [maintenance job](./maintenance) on an unserialized asset can take just some of its units out of service, such as 3 broken sandbags out of 50. On the job, click the edit icon next to the asset's unit count and enter how many are out of order, or leave it empty for all of them. You need permission to edit asset blocks on maintenance jobs.

If the job blocks its assets, those units can't be added to projects until the job is closed or stops blocking them; the rest stay available. The asset's page shows how many units are out of order, with a link to the job. A job that takes only some of the units warns before the asset is sent out rather than blocking it.

## Changing the quantity held

You can't reduce the quantity held below the number of units that current projects have taken at the same time, plus any units out of order on a maintenance job. Take units off those projects, or close the job, first. Projects that have already finished aren't affected.

## Purchases {#purchases}

An unserialized asset's units are often bought at different times and prices. If you can see the payments ledger, record each purchase on **Edit** → **Purchase**, under **Purchases**:

1. Enter the date it was **Bought**, the number of **Units**, the **Cost per unit** and an optional **Note**, such as the supplier or order number.
2. Click **Add purchase**.

Use the edit and trash icons on a purchase to change or remove it. The reports depreciate each purchase from its own date. Once there is a purchase, it's used instead of the asset's single purchase cost and date.

Below the list, a line compares the units in the purchases with the quantity held. Units with no purchase have no book value. If the purchases add up to more units than you hold, either change the quantity held or the purchases.

## Limitations

- Units can't be tracked one by one. The whole asset has one tag, one set of barcodes, one home location and one maintenance history.
- [Asset Import](./asset-import) always creates serialized assets. Tick **Unserialized asset** on the asset afterwards to set a quantity.
