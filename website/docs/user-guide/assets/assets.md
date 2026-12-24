---
sidebar_position: 1
title: Assets
help_for: [asset.php]
---

# Assets

Assets are the equipment your business owns and hires out, from moving lights and mixing desks to cables and sandbags. This page explains how AnthroRMS organizes them and what you can do on an asset's page.

## Asset types and assets {#key-concepts}

AnthroRMS tracks equipment on two levels:

- An **asset type** is a kind of equipment, such as "Robin T1 Profile". It holds what every unit of that kind has in common: name, manufacturer, category, description, product link, mass, value, day and week rates, thumbnails, files such as manuals, and up to 10 custom fields (for example "Serial number" or "Length").
- An **asset** is one item you own of that type. It has its own **asset tag** (such as `A-0088`), notes, values for the type's custom fields, a home location, barcodes, files, bookings and maintenance history.

So a business with 30 five-meter XLR cables has one asset type and 30 assets. Stock that isn't worth tracking item by item can be one [unserialized asset](./unserialized-assets) that holds a quantity of identical units.

Every asset type has a **category** (such as "Moving Lights" in the "Lighting" group) and a **manufacturer**. Categories are managed under **Settings → Assets → Categories** (see [Business Settings](../business/business-settings)) and manufacturers on the [Manufacturers](./manufacturers) page.

Masses are shown and entered in the business's mass unit, kilograms or pounds, chosen in the business profile settings.

## Opening an asset

Find the asset on the **Assets** page (see [Finding Assets](./finding-assets)) and click its info button. If the type has more than one asset, this opens the asset type page; click an asset there to open it.

## The asset type page

![The Robin T1 Profile asset type page, with its details card on the left and the Assets tab listing each asset with its serial number, value and rates](/img/screenshots/asset-type.png)

The card on the left shows the type's pictures and details. The tabs on the right are:

- **Assets**: every asset of this type in your business, with its tag, custom fields, notes, value, rates, revenue, and icons for files, flags and blocks. Each row has **Archive**, **Delete** and **View** buttons. Archived assets are hidden here.
- The calendar icon: when each asset is booked (shown when there is more than one asset).
- **Edit Type**: change the type, if you're allowed to edit asset types. It has three tabs:
  - **Details**: Name, Description, Product Link, Mass, Value, Day Rate, Weekly Rate, Category and Manufacturer. As a guide, a day rate is often about 2% of the value and a weekly rate about 6%.
  - **Custom Fields**: the names of up to 10 definable fields. Each asset of the type then has a box for each field. Clear a name to remove that field.
  - **Thumbnails**: upload or paste pictures of the type.
- **Type Files**: documents for every asset of this type, such as user manuals.
- **Generate/Export Barcodes**: open the [barcode generator](./asset-barcodes#printing-barcodes) with every asset of this type selected.

Some asset types are shared between all businesses on the server. Only server administrators can edit those; anyone else sees a note that the type is maintained centrally, with a link to get in touch with support.

## The asset page

![The page for asset A-0088, a Robin T1 Profile, showing its details, a yellow flag from a maintenance job, the Holds card and the booking calendar](/img/screenshots/asset.png)

The left side shows:

- The asset's tag, notes and custom field values, and its mass, value, day rate and week rate (its own values if it has any, otherwise the type's).
- **Now**: where the asset is at the moment, and **Home Location**: where it's usually stored.
- The asset type's details, with **View All** to open the type page.
- For people who can see projects, **Revenue to date** (from past projects that were won), **Booked revenue** (upcoming won projects) and **Pipeline** (leads and opportunities). If you can see project payments, revenue to date is broken down into what has been collected, what isn't due yet, what is past due, in collections or written off.
- Yellow (flag) and red (block) alerts from [maintenance jobs](./maintenance), each linked to its job.
- The **Holds** card (see [Putting an asset on hold](#holds)).
- **Archive** and **Delete** buttons.

The tabs on the right are below. On a screen too narrow to show them all, **Asset Files**, **Location** and **Barcodes** are under **More** at the end of the row.

| Tab | What it shows |
| --- | --- |
| Calendar icon | When the asset is booked |
| **Bookings** | Projects that use the asset, under **Upcoming & current** and **Past**, with each project's status, dates, quantity and revenue. Lost and canceled projects are struck through; leads and opportunities are in italics. |
| **Edit** | Change the asset (see below) |
| **Asset Files** | Documents for this one asset, such as its order confirmation or purchase invoice |
| **Location** | Where the asset has been: its **Movements** and **Barcode scans** |
| **Barcodes** | The barcodes that identify the asset (see [Asset Barcodes](./asset-barcodes)) |
| **Maintenance** | Report a fault with **New Job**, and see the asset's **Blocks & Flags**, **Jobs Outstanding** and **Jobs Completed** |

## Editing an asset

You need permission to edit assets. Open the asset, then the **Edit** tab (on a wider screen it shows the asset's tag). Each of its tabs has its own **Save** button.

![The Edit tab of asset A-0088, open on the Details tab with the asset ID, notes, published line item name, unserialized option and storage location](/img/screenshots/asset-edit.png)

- **Details**: the **Asset ID** (tag), **Asset Notes**, a **Published Line Item Name** shown to clients on quotes and invoices instead of the make, model and tag (on projects set to use published names), the **Unserialized asset** option with its **Quantity Held** (see [Unserialized Assets](./unserialized-assets)), and the **Storage Location**, which is the asset's home location. Asset tags must be unique within your business.
- **Asset Link**: link this asset to another one, so that whenever the other asset is added to a project, this one is added too. For example, link a power supply to the light it belongs to. Pick the asset and click **Save**, or click **Remove Link**. If your business has a default discount for linked assets, they're added at that discount. Linked assets are hidden from the asset search unless you tick **Show assets linked to others**.
- **Groups**: add the asset to [groups](./asset-groups), or take it out. Changes save straight away.
- **Custom Fields**: values for the type's custom fields, if it has any.
- **Asset Type Overrides**: a **Mass**, **Value**, **Day Rate** and **Weekly Rate** for this asset alone, used instead of the type's. You need permission to edit overrides.
- **Purchase**: for people who can see the payments ledger. Record the **Purchase cost** and **Purchase date**, and how many months to **Depreciate over** (the business's default is shown if you leave it blank). The reports use these to work out the asset's book value and how far it has paid for itself. If your business records loans and finance, choose the loan that paid for it under **Paid for with a loan or finance**. Unserialized assets can record several [purchases](./unserialized-assets#purchases) instead. Assets added while [receiving a purchase order](../business/purchase-orders#to-assets) have these filled in, and their page links to it under **Purchased on**.
- **Change Type**: move the asset to a different asset type. This can change the cost of projects it's already on, and its custom field values stay in the same positions even if the new type's fields mean something else, so check them afterwards.
- **Transfer Asset**: move the asset to another business you belong to. See [Transferring an asset](#transfer).

## Putting an asset on hold {#holds}

A hold stops or warns people when they add an asset to a project or send it out. Maintenance jobs put holds on their assets (see [Maintenance](./maintenance)), and you can also put an asset on hold by hand, for example while it's waiting to be checked. You need permission to edit asset blocks on maintenance jobs.

1. Open the asset.
2. In the **Holds** card, click **Put on hold**.
3. Enter why the asset is on hold and confirm.

A new hold blocks adding the asset to a project and blocks sending it out, but whoever is sending it out can sign it off. Change the **Adding to a project** and **Sending out** columns to **Allow**, **Warn** or **Block**, and tick or untick **Sign-off**, to change that. To end the hold, click the trash icon (**Take off hold**).

Holds that come from a maintenance job are listed with a link to the job, and change when the job does. Sending out only applies when the asset is given a status that means it leaves the warehouse; that is set in the business's asset status settings (see [Business Settings](../business/business-settings)).

## Where an asset is {#location}

The **Location** tab lists the asset's **Movements**: each time it was moved, where to, how (a status was set on a project, a barcode was scanned, or the location was set by hand) and by whom. Below that are its **Barcode scans**.

If you can see locations and the asset has a barcode, you can record where it is by hand with **Manually pick location from list**, **Manually set location to be within another Asset** (for example, inside a flight case) or **Manually set Custom Location**. Scanning the asset's barcode with the [barcode scanner](./asset-barcodes#scanning-barcodes) does the same.

## Files and pictures

Upload documents to an asset on its **Asset Files** tab, and documents for every asset of a type on the type's **Type Files** tab. Pictures of the type go on its **Thumbnails** tab. Each area needs its own permission to see and upload files.

### Reprocessing a picture

You can resize a picture, or remove a plain background from it, after it has been uploaded. You need permission to delete asset files and to upload to that area.

1. Click the magic-wand button (**Reprocess: resize, or remove a plain background**) next to a JPG, PNG or WebP picture.
2. In **Reprocess picture**, choose a size: **Keep original size**, **Large** (2560 pixels), **Medium** (1600), **Small** (800), **Extra small** (400) or **Tiny** (200).
3. Tick **Remove plain background** to make a plain background transparent. Tick **Also clear enclosed gaps, such as the middle of a coiled cable** to clear the background inside the item too.
4. Click **Reprocess**.

The picture is replaced only if something changes. If the file was shared or public, it gets a new link. The same options appear when you upload pictures. To reprocess every picture in the business at once, go to **Settings → Assets → Reprocess images**.

## Archiving and deleting {#asset-lifecycle}

**Archive** an asset you no longer have, such as one that was sold or lost. Its history is kept, and it disappears from searches unless you tick **Show archived assets**.

1. Open the asset and click **Archive**.
2. Choose when it should be archived.
3. Choose a reason: **Being Sold**, **End of Life - being destroyed**, **Missing/Lost** or **Permanent Loan**.

An archived asset shows an **Asset Archived** alert with the reason and date. You need permission to archive assets.

**Delete** removes an asset that was added by mistake. It no longer counts toward the totals of projects it was on. You need permission to delete assets.

## Transferring an asset {#transfer}

If you belong to more than one business, you can move an asset to another one. You need permission to transfer assets in the business you're moving it to, and the asset mustn't be archived.

1. Open the asset, then **Edit** → **Transfer Asset**.
2. Choose the **Business to transfer asset to**.
3. Choose the asset type, manufacturer and category it should have there.
4. Click **Migrate** and confirm.

A copy is created in the other business and the asset is archived here. Its maintenance jobs, flags and blocks, files, pictures, project bookings, barcodes, scans and groups are not copied.

## Related pages

- [Finding Assets](./finding-assets): searching and browsing
- [New Assets](./new-assets): adding asset types and assets
- [Unserialized Assets](./unserialized-assets): assets held as a quantity
- [Assets in Projects](../projects/assets): adding assets to projects and sending them out
