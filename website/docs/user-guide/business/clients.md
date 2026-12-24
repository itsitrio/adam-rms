---
sidebar_position: 31
title: Clients
help_for: [clients.php, client.php]
---

# Clients

Clients are the people and organizations you hire equipment to. Each project can have a client, and the client list keeps a running total of what each one has paid and still owes. Open it from **Clients**, under **BUSINESS** in the side menu.

You need permission to view clients to see the list. Adding a client and editing or archiving one each need their own permission.

![The Clients list, with columns for each client's name, address, phone, email, website, notes, total paid and amount to pay, a Vendor badge on one that is also a vendor, and buttons to link, edit and archive them](/img/screenshots/clients-list.png)

## The client list

The list is in alphabetical order, 20 clients to a page.

| Column | What it shows |
|---|---|
| **Name** | The client's name. Click it to see the client's projects (if you can view projects). A **Carrier** badge marks clients that deliver projects. The chart button next to the name opens the [client's page](#a-clients-page). A **Vendor** badge links to the client's [vendor](#vendors), if it has one. |
| **Address** | A map button that opens the address in Google Maps, if the client has one |
| **Phone**, **Email**, **Website** | Contact details. The website is a link if it's a web address, such as `https://example.com` or `example.com` |
| **Notes** | Anything written about the client |
| **Total Paid** | Payments received on the client's projects |
| **To Pay** | What the client still owes |

On a phone, each client is one item: the name with the map, edit and archive buttons beside it, and the phone number, email and amount to pay underneath. Tap the item to see the client's projects.

The **Search clients** box above the list finds clients by name, address, email, website, phone number or notes. The tick boxes under it change what's shown, as soon as you tick one (on a phone, tap **Filters** to see them, then **Show results**):

- **Include future projects** counts projects that haven't ended yet in the totals. By default only projects that have ended are counted.
- **Include projects where assets are released** counts projects whose status releases their assets (such as Cancelled) in **To Pay**. By default they're left out.
- **Show archived clients** lists archived clients instead. Untick it to go back.

On a phone, each box that's ticked is shown as a chip under the search box: tap its **×** to untick it.

Only projects whose [project type](./business-settings#project-types) has Finance turned on count towards the totals.

## Adding a client

1. Click **+** beside the search box.
2. Type the client's name and click **OK**.
3. To add their address and contact details, click the edit button on their row.

You can also add one from a project's page: **Create Client** beside its client list adds a client and gives it to the project.

## Editing a client

Click the edit button (the pencil) at the end of the client's row. You can change the **Name**, **Address**, **Website**, **Phone**, **Email** and **Notes**, and tick **A carrier (can be chosen to deliver a project)** for a delivery company or courier. Click **Save changes**.

## Archiving a client

Click the orange archive button on the client's row and confirm. An archived client isn't deleted and its projects aren't changed, but it can't be chosen for new projects. To bring one back, tick **Show archived clients**, then click the green button on its row.

## Clients you also buy from {#vendors}

If a client is also one of your [vendors](./vendors), click the link button (the chain) on their row, or **Vendor** at the top of their page. **Copy to vendor** creates a vendor with the client's name, address, phone, email and website, linked to the client. You can also link a vendor you already have.

A linked client and vendor can be kept in sync, so that changing those details on one changes them on the other: tick **Keep details in sync with the linked vendor** when editing the client. See [keeping their details in sync](./vendors#sync).

## A client's page {#a-clients-page}

Click the chart button next to a client's name to open their page. It shows their contact details and totals across all their projects: **Projects**, **Assets supplied**, **Total** (what they were charged for equipment, sales, staff and subrentals), **Total paid** and **To pay**. **Projects** at the top right lists their projects.

![A client's page, showing contact details, the vendor they're linked to, totals for the client's projects and an Event brands table](/img/screenshots/client.png)

### Event brands

Some clients run the same event again and again, such as a yearly convention, or run several different events. Give the client an event brand for each one, and tag each project with its brand, to see how each event does over the years.

The **Event brands** table has a row for each brand, with how many projects it has, the dates of the **First event** and **Latest event**, the **Assets supplied** and the **Total**. Click the arrow at the end of a row to see the brand's projects. Projects without a brand are in the **No brand** row.

With permission to edit clients you can:

- Click **Add brand** to add one, giving it a **Name** and, if you like, **Notes**.
- Click the edit button on a brand's row to rename it, or the delete button to delete it. Its projects move to **No brand**.

To tag a project, choose its brand from the **Event brand** list on the project's page, under the client. The list has the client's own brands and any shared brands. A shared brand can be used by any client's projects: create one with **New shared brand** beside the list. Shared brands are marked **Shared** on a client's page. Changing a project's client removes a brand that belonged to the old client, but keeps a shared one.

## Related pages

- [Vendors](./vendors), who you buy from
- [Payments](./ledger), every payment received
- [Receivables](./receivables), what clients owe on finished work
- [Reports](./reports), including a client statement and a client league table
- [Project finance](../projects/finance), where quotes, invoices and payments are made
