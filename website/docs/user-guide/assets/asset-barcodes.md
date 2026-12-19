---
sidebar_position: 7
title: Asset Barcodes
help_for: [maintenance/barcode.php, maintenance/barcodeGenerator.php, maintenance/barcodePrint.php]
---

# Asset Barcodes

Barcodes let you find an asset, record where it is and send it out on a project by scanning its label. An asset can have several barcodes, such as your own label and the manufacturer's serial number barcode, and scanning any of them finds it.

New assets get a QR code barcode whose value is their tag. You can print labels for them in the [barcode generator](#printing-barcodes), and attach any other barcode by [scanning it](#unknown).

AnthroRMS reads these barcode types: QR Code, Code 128, Code 39, Code 93, EAN 8, EAN 13, UPC A and UPC E. EAN and UPC barcodes can only hold digits, so they can't hold a tag such as `A-0088`; use QR Code or Code 128 for your own labels.

You need permission to view asset barcodes to use the pages below.

## An asset's barcodes

The **Barcodes** tab on an asset's page lists its barcodes, with each one's value, type, notes, who added it and when it was last scanned. The **Generate/Export Barcodes** button opens the barcode generator with the asset selected.

To remove a barcode, click its delete button and confirm. Its scan history is lost. You need permission to delete asset barcodes.

## Scanning {#scanning-barcodes}

Open **Barcode Scanner** under **ASSETS** in the side menu to record where assets are by scanning them.

![The Barcode Scanner page, with the camera scanner, the box for a USB or Bluetooth scanner, the location being scanned into and the list of assets scanned](/img/screenshots/barcode-scanner.png)

You can scan in two ways:

- **Camera Scanner**: click **Start Scanning to Set Location** (or **Start Camera Scanning**) and hold the barcode in front of the camera. If your device has more than one camera, choose which to use.
- **USB/Bluetooth Scanner**: click in the **Scan or type barcode value** box and scan with a handheld scanner, or type a barcode's value and press Enter.

:::note
Browsers only allow camera scanning on a secure connection. Use AnthroRMS over HTTPS (or on `localhost`).
:::

### Recording where assets are

1. Under **Set Location to begin scanning**, scan a location's barcode (see [Locations](../business/locations)), or scan an asset to say you're putting things inside it, such as a flight case. You can also type a place under **Enter Location** and click **Set Location**.
2. Scan each asset. It's added to the **Assets Scanned** list and its location is recorded on its **Location** tab.
3. To move somewhere else, click **Change location**, or just scan another location's barcode and confirm.

Each asset in the **Assets Scanned** list has **View Asset** and **Delete Barcode** buttons.

### Barcodes AnthroRMS doesn't know {#unknown}

If you scan a barcode that isn't attached to an asset in your business, and you're allowed to associate barcodes with assets, you're asked whether to attach it to one:

- If an asset's tag is the same as the barcode's value, you're offered that asset.
- Otherwise, choose the asset in **Associate Barcode with Asset** and click **Associate**. If you can edit assets, you're also asked whether to change the asset's tag to the barcode's value.

This is how to use pre-printed labels, [blank labels](#blanks) or a manufacturer's barcode.

### Scanning on projects

You can also scan assets out and back in on a project's dispatch page (see [Assets in Projects](../projects/assets)).

## Printing barcodes {#printing-barcodes}

The barcode generator prints labels for your assets. Open it from the **Generate/Export Barcodes** button on the Barcode Scanner page, an asset's page or an asset type's page.

![The Generate Asset Barcodes page, with boxes to choose assets, groups and blank labels, and the barcode and sticker settings](/img/screenshots/barcode-generator.png)

1. Choose what to print:
   - **Assets**: search for assets by tag or name.
   - **Groups**: every asset in the chosen [groups](./asset-groups).
   - **Blanks**: a number of blank labels, up to 500.
2. Choose the **Barcode Type**. QR Code is the default.
3. Click **Generate Table of Barcodes** for a plain list of barcodes, or set up the sticker options and click **Generate Sticker Printout**.

An asset that doesn't have a barcode of the chosen type with its tag as the value is given one, so the printed label scans straight away.

### Sticker options

Under **Sticker Printout Settings**, choose what's printed on each sticker:

- **Tag**, **Type** (the asset type's name), **Mass** and the **1st Definable Field** of the asset type: **Show** or **Hide**.
- **Length Colours**: color the sticker by the cable's length. The type's first custom field must be its length. The colors are set under **Settings → Assets → Cable colours**, where each length has a color.
- **Show Business Name**: your business's name, other text, or **Hide**.
- Your business's logo and the AnthroRMS logo: **Show** or **Hide**.
- **Paper Size**: A4.
- **Stickers Per Sheet**: **8 - Standard**, or **8 - Cable Style** for labels that wrap around a cable.

### Blank labels {#blanks}

Blank labels have a barcode but no asset. Stick one on a new item, then attach it when you first [scan it](#unknown). Blank barcodes aren't saved until they're attached to an asset.
