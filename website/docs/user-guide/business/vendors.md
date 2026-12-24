---
sidebar_position: 31.5
title: Vendors
help_for: [vendors.php, vendor.php]
---

# Vendors

Vendors are the companies and people you buy from, rent from or hire labor through. They're a separate list from your [clients](./clients), because a company's billing address and contact often differ from the ones you use when it's your customer. When one company is both, you can [link the two](#link-a-vendor-and-a-client) and, if you like, keep their details the same.

Open the list from **Vendors**, under **BUSINESS** in the side menu. You need permission to view vendors to see it. Adding a vendor and editing or archiving one each need their own permission.

![The Vendors list, with columns for each vendor's name, address, contact, phone, email, website, terms, linked client and notes, and buttons to edit them](/img/screenshots/vendors-list.png)

## The vendor list

The list is in alphabetical order, 20 vendors to a page.

| Column | What it shows |
|---|---|
| **Name** | The vendor's name. Click it to open the [vendor's page](#vendor-page). A **Carrier** badge marks [carriers](#carriers), and others warn about [paperwork](#paperwork) that has expired or soon will. |
| **Address** | A map button that opens the address in Google Maps, if the vendor has one |
| **Contact** | Who you deal with there |
| **Phone**, **Email**, **Website** | Contact details |
| **Terms** | When they expect to be paid, such as "Net 30" |
| **Client** | The linked client, if there is one (and you can view clients). Click it to open the client's page. Two arrows in a circle after it mean the two are kept in sync. |
| **Notes** | Anything written about the vendor |

On a phone, each vendor is one item: the name with its buttons beside it, and the contact, phone number, email, terms and client underneath.

The **Search vendors** box finds vendors by any of these details except the client. Tick **Show archived vendors** to list archived vendors instead (on a phone, tap **Filters** to see it, then **Show results**).

## Adding or editing a vendor

1. Click **+** beside the search box to add a vendor, or the edit button (the pencil) on a vendor's row to change one.
2. Fill in the details. Only the **Name** is needed.
3. Click **Save**.

The button with an arrow beside the pencil has everything else you can do with a vendor: list their purchase orders, link them to a client, or archive them.

## A vendor's page {#vendor-page}

Click a vendor's name to open their page. It shows their details, the client or team member they're linked to, their [paperwork](#paperwork) if your business keeps it, and their latest [purchase orders](./purchase-orders) with the status and total of each. Above them is how many you still have [to receive](./purchase-orders#receiving), or have rented gear to return. Their latest [bills](./vendor-bills) and payments are listed too, with what you owe them and any credit you have with them. **New PO** starts a purchase order for them. You need permission to view purchase orders, and vendor bills, to see those.

![A vendor's page, showing contact details and terms, a table of purchase orders, and their bills with the amount owed](/img/screenshots/vendor.png)

The buttons at the top edit or archive the vendor, and link them to a client or a team member.

## Carriers {#carriers}

Tick **A carrier (can be chosen to deliver a project)** when editing a vendor, for a delivery company or courier you pay. You can then choose them as the **Carrier** on a [project](../projects/overview), beside any [clients](./clients) marked as carriers. Documents print a carrier the same way whichever it is.

## Vendor paperwork {#paperwork}

You can keep the forms your vendors give you, such as W-9s and certificates of insurance, and be warned before one expires. This is off to start with. To use it, tick **Track vendor paperwork** on the **Purchase orders** tab of the [document settings](./document-settings#vendor-paperwork).

Each vendor's page then has a **Paperwork** section. To add something:

1. Click **Add**.
2. Choose what it is: a W-9, a certificate of insurance, a contract or MSA, or something else you name.
3. Fill in when you received it and the last day it's valid, if it expires.
4. Choose the file: a PDF, a picture or a Word document. You can leave this out and add it later. It needs file storage to be set up.
5. Click **Save**.

:::caution

Don't type tax ID numbers into the notes. The form you upload is the record.

:::

The vendor's page and the list of vendors show a warning from 30 days before something expires. If you have several of the same kind, only the one that's valid longest counts, so just add the new certificate when a vendor renews their insurance.

Your business can also choose what it requires from every vendor. The vendor's page and their purchase orders then warn you if it's missing, or has expired. A warning never stops you from issuing a purchase order. You're also warned when approving or paying their [bills](./vendor-bills#paperwork), and your business can choose to stop payments.

Tax forms are private, so seeing paperwork and changing it each need their own [permission](./permissions-reference#vendors). Anyone who can view vendors sees the warnings, but not the paperwork itself.

## Freelancers who are on your team {#team-member}

If someone is both on your team and paid as a vendor, click **Team member** on the vendor's page and choose them. A team member can be linked to one vendor.

Their user page then says which vendor they're paid via. When you make a [purchase order](./purchase-orders) for them, **Use vendor record** fills in the vendor's address, terms and other details instead of the team member's.

To undo it, click the same button and then **Remove the link**. Purchase orders you've already made don't change.

## Archiving a vendor

Click the arrow beside the pencil on the vendor's row, then **Archive**, and confirm. An archived vendor isn't deleted, but it can't be chosen from lists of vendors. To bring one back, tick **Show archived vendors**, then choose **Restore** from the same menu.

## A company that's both a vendor and a client {#link-a-vendor-and-a-client}

A vendor can be linked to one client, and a client to one vendor. Each then shows the other, with a link to it.

Choose **Copy or link to a client** from the menu on a vendor's row, or click the link button (the chain) on a client's row, or **Client** or **Vendor** at the top of either one's page. Then either:

- Click **Copy to client** (or **Copy to vendor**) to create the other record. It gets the same name, address, phone, email and website, and the two are linked. This needs permission to create clients (or vendors).
- Choose one you already have and click **Link**. Neither one's details change. This needs permission to edit vendors and view clients.

To undo it, click the same button and then **Remove the link**. Both records stay as they are.

### Keeping their details in sync {#sync}

A linked vendor and client are edited separately unless you choose to keep them in sync. While they are, saving a change to the name, address, phone, email or website of either one changes both. This happens whoever saves it, even someone who can only edit one of the two. Notes, and a vendor's contact and terms, are never copied.

- When you copy a record, **Keep these details in sync** is ticked to start with. Untick it to keep the two separate.
- For a pair that's already linked, edit the one whose details are right, tick **Keep details in sync with the linked client** (or **vendor**) and save.
- To stop, untick it on either one, or remove the link.

:::caution

Turning sync on replaces the other record's name, address, phone, email and website with those of the one you're editing.

:::

Turning sync on or off needs permission to edit both clients and vendors.

## What you paid in a year {#year-end}

Two [reports](./reports#vendor-spend) help at the end of the year: **Vendor spend by year** has what each vendor was paid and billed, and **1099 candidates** (**Vendor payments report** outside the US, unless your business [named it](./business-settings#vendor-payments) something else) lists who to look at for a 1099 or a similar tax form, with whether their W-9 is on file.

## Related pages

- [Clients](./clients), who you rent equipment to
- [Purchase orders](./purchase-orders), what you've ordered from them
- [Vendor bills](./vendor-bills), what they've asked you to pay
- [Permissions reference](./permissions-reference#vendors)
