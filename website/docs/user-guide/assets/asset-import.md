---
sidebar_position: 6
title: Asset Import
help_for: [instances/importAssets.php]
---

# Asset Import

To add a lot of equipment at once, such as when you start using AnthroRMS, import it from a CSV file. Open **Import Assets** under **ASSETS** in the side menu. You need permission to import assets, which comes with permission to create assets, asset types and manufacturers.

![The Import Assets page, with the Download a template button, the CSV file picker and the list of asset categories](/img/screenshots/asset-import.png)

## Importing assets

1. Click **Download a template** to get a CSV file with the right headings.
2. Fill in one row for each asset, in a spreadsheet program. Use the **Asset Categories** list on the page for the category names.
3. Save the file as CSV (comma-delimited).
4. Choose it under **CSV File** and click **Import**.

The page then lists:

- **Created Asset Types**: the asset types the import added.
- **Uploaded Assets**: each asset added, with its row, asset tag and asset type.
- **Failed Assets**: each row that wasn't imported, with its asset tag and the reason.

Fix the failed rows and import just those again. Rows that were imported fail the second time because their tags already exist, so nothing is added twice.

## The columns

The first row of the file must be the template's headings, exactly as they are, in the same order, or the file is refused. Every cell except **assetTypes_name** can be left blank.

| Column | What to put in it |
| --- | --- |
| assetTypes_name | The asset type's name, such as "Robin T1 Profile". Required. |
| assetTypes_description | The type's description |
| assetTypes_productLink | A link to the product's web page |
| assetTypes_mass | The type's mass, in kilograms |
| assetTypes_dayRate | The type's day rate |
| assetTypes_weekRate | The type's week rate |
| assetTypes_value | The type's value |
| assetCategories_name | The type's category. It must already exist (see below). |
| manufacturers_name | The type's manufacturer |
| assets_tag | The asset's tag. Leave it blank to have one made for you. |
| assets_notes | Notes about the asset |
| assets_storageLocation | Not used at the moment. Set the home location on each asset afterwards. |
| assets_dayRate | A day rate for this asset alone, instead of the type's |
| assets_WeekRate | A week rate for this asset alone |
| assets_value | A value for this asset alone |
| assets_mass | A mass for this asset alone, in kilograms |
| assetType_definableFieldsName_1 to assetType_definableFieldsName_10 | The names of the type's custom fields, such as "Serial number" |
| asset_definableFields_1 to asset_definableFields_10 | This asset's value for each custom field |

Money columns can include a currency sign, such as `$1,200.00`. Files saved by older Windows programs, which aren't in UTF-8, are converted.

## How rows are matched

- **Asset type**: if a type with the same name already exists in your business, or is shared by all businesses, the asset is added to it, and the row's type columns are ignored. Otherwise a new type is made from the row.
- **Manufacturer**: when a new type is made, a manufacturer with that name is used, or added if there isn't one. A blank manufacturer becomes "Unknown/Generic".
- **Category**: the category must already exist; the import won't add one. If two categories have the same name, write the group and the category, separated by a spaced hyphen, such as `Lighting - Moving Lights`. Manage categories under **Settings → Assets → Categories**.
- **Asset tag**: a row whose tag is already used in your business fails, so existing assets are never changed.

If your business has a limit on how many assets it can have, rows after the limit is reached fail.

## After importing

- Imported assets are always serialized. To make one [unserialized](./unserialized-assets), tick **Unserialized asset** on it afterwards.
- Imported assets don't get a barcode. Printing labels in the [barcode generator](./asset-barcodes#printing-barcodes) gives them one.
- Masses are read as kilograms, even if your business shows masses in pounds.

:::caution
At the moment the import reads the custom field names one column out: the first name is dropped and the value of the first custom field is used as the tenth name. After importing types with custom fields, check their names on the type's **Edit Type** → **Custom Fields** tab and correct them. The values on each asset are imported in the right order.
:::
