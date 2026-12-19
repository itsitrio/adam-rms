---
sidebar_position: 36
title: Locations
help_for: [location/index.php, location/barcode.php]
---

# Locations

Locations are the places your business works with: your warehouses and the shelves or rooms inside them, and the venues you send equipment to. An asset's storage location says where it lives when it's not out, a project can name the venue it's at, and the barcode scanner uses locations to record where assets are.

Open **Locations** from the **ASSETS** section of the side menu. You need permission to view locations. Adding locations and editing them each need their own permission.

![The Locations page, listing locations with their notes, address and client, sub-locations indented under their parent](/img/screenshots/locations.png)

## The list

Each location shows its **Name**, **Notes**, **Address** and **Client**. Sub-locations are listed indented under the location they're part of. Click a location's name to see its projects, or its client to see the client's projects.

The buttons on each row:

- **Map** (beside the address) opens it in Google Maps.
- **Paperclip** opens the location's files, such as floor plans, risk assessments or access instructions. The number is how many it has. This needs file storage and permission to view location files.
- **Barcode** opens the location's barcode label, ready to print. Needs permission to view location barcodes.
- **Boxes** lists the assets stored there.
- **Calendar** shows the [business calendar](./business-utilities#calendar) with only this location's projects.
- **Edit**, **Archive** and **Delete**, with permission to edit locations.

**Search** finds locations by name, address or notes. **Show Archived Locations** lists archived ones instead, and **Show Locations** goes back.

## Adding a location

1. Click **+** at the top right of the list.
2. Fill in the **Name** and, if you like, the **Address** and **Notes**.
3. If it's a client's venue, choose the **Client**.
4. To put it inside another location, such as a shelf in a warehouse, choose that location under **Sub Location of**.
5. Click **Save**.

You can also add a location from a project's page with **Create Location**.

To change a location, click its edit button, change the details in **Edit Location**, and click **Save**.

## Location barcodes

Every location is given a barcode (a QR code) when it's added. Its barcode page prints a label with your logo, business name, the barcode, the location's name and its client.

In the **Barcode Scanner**, scan a location's barcode to set where you are; assets you scan after that are recorded there. See [Asset barcodes](../assets/asset-barcodes).

## Archiving and deleting

- **Archive** hides a location from the list, and it can't be chosen as a new storage location. Its details are kept, and you can restore it from **Show Archived Locations**.
- **Delete** removes it from AnthroRMS.

Archiving or deleting a location doesn't move the assets stored there. Give them a new storage location first.

## Related pages

- [Asset barcodes](../assets/asset-barcodes)
- [Clients](./clients), whose venues can be locations
- [Asset statuses](./business-settings#asset-statuses), which can move assets to a location
