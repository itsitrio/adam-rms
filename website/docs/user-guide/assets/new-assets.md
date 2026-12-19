---
sidebar_position: 3
title: New Assets
help_for: [newAsset.php]
---

# New Assets

To add equipment, open **New Asset** under **ASSETS** in the side menu. You need permission to create assets, and to create asset types if the kind of equipment isn't in AnthroRMS yet. To add a lot of equipment at once, use [Asset Import](./asset-import) instead.

![The Add new Asset page, with the manufacturer and asset type fields and the details of the new asset](/img/screenshots/asset-new.png)

Every asset belongs to an asset type (see [Assets](./assets.md#key-concepts)). You pick the type first, then fill in what's particular to this item.

## Adding an asset

1. Choose the **Manufacturer**. If it isn't listed, click **Add new manufacturer** to add it on the [Manufacturers](./manufacturers) page, or click **Manufacturer unknown**.
2. Search for the **Asset Type**. The list shows types from the chosen manufacturer. If the type doesn't exist yet, [add it](#new-type).
3. Fill in the asset's details:
   - **Asset Notes**, for anything about this item, such as its condition.
   - The type's custom fields, such as a serial number.
   - **Unserialized asset**: tick this if this asset stands for a number of identical units, and enter the **Quantity Held** (see [Unserialized Assets](./unserialized-assets)).
   - **Asset Groups**: [groups](./asset-groups) to add it to.
   - **Asset Tag**: leave this blank to have one made for you, such as `A-0142`, or enter your own. Tags must be unique within your business.
4. Click **Save**.

A message confirms the asset was added, with a link to it. The button changes to **Add Another**: change the details (such as the serial number) and click it to add another asset of the same type. The message counts how many you've added.

Each new asset gets a QR code barcode whose value is its tag, so you can print a label for it straight away (see [Asset Barcodes](./asset-barcodes#printing-barcodes)).

If your business has reached the number of assets it's allowed, the page says **Cannot create assets** instead.

## Adding an asset type {#new-type}

1. Choose the manufacturer as above.
2. Click **Add new type**.
3. Fill in the **Details**: **Name**, **Product Link**, **Description**, mass, value, day rate, weekly rate and **Category**, and the names of up to 10 custom fields, such as "Serial number" or "Length".
4. Click **Save**.

The new type is selected, and you carry on adding the asset. You can change the type, and add pictures and files, later on its **Edit Type** tab (see [Assets](./assets.md#the-asset-type-page)).

Masses are entered in your business's mass unit, kilograms or pounds.
