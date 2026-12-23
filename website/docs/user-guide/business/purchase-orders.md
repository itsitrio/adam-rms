---
sidebar_position: 31.6
title: Purchase orders
help_for: [purchaseOrders.php, purchaseOrder.php]
---

# Purchase orders

A purchase order says what you've agreed to buy, rent or hire from someone, and at what price. Each has its own number, a status, and a PDF you can send.

Open the list from **Purchase Orders**, under **BUSINESS** in the side menu. You need permission to view purchase orders to see it. Creating, editing, issuing and deleting them each need their own [permission](./permissions-reference#purchase-orders).

## The list

The newest purchase order is first, 20 to a page. Search by number, or by the name or contact of who it's for, and filter by status, type, vendor or project (on a phone, tap **Filters** first). Click a number to open it, or tap anywhere on it on a phone.

A project's purchase orders are also on its [Documents tab](../projects/documents), where **New PO** starts one for that project. A [vendor's page](./vendors#vendor-page) lists theirs.

## Creating a purchase order

1. Click **+** beside the search box, or **New PO** on a project.
2. Choose the **Type**: **Labor**, **Subrental**, **Service** or **Goods**. It decides the number's prefix and the columns on the PDF. You can change it until the purchase order is issued.
3. Choose who it's **For**:
    - **Vendor**: one from your list of vendors
    - **Team member**: someone in your business
    - **Other name**: type a name, such as a freelancer you don't want to add as a vendor
4. Fill in the rest. The contact, address, email, phone and terms you leave empty are copied from the vendor or team member.
5. Add the [lines](#lines) and click **Create**.

If the vendor and a team member are [the same person](./vendors#team-member), a button under who it's for switches between the two. If your business requires [paperwork](./vendors#paperwork) from vendors, a warning there says what is missing or has expired. You can still issue the purchase order.

The details of who it's for are kept on the purchase order as they were when you chose them. Editing the vendor later doesn't change purchase orders you've already made.

**Ship to, or venue** is where the goods go or the work is. Use **Copy from** to fill it in from your own addresses or [locations](./locations). A new purchase order for a project starts with the project's venue. **Internal notes** are never printed.

## Lines {#lines}

Click **Add line** for each thing you're ordering. The arrows move a line up or down, and the bin deletes it.

- **Qty**: how many. Quantities can have up to three decimal places.
- **Time qty** (labor only): how many hours or days each one works. The rate is multiplied by it.
- **Rate**: the price of one, or of one **Unit** of time.
- **Starts** and **Ends** (labor only): the shift, printed under the line.
- **Part no.** (goods only): the vendor's part number.

**Add a row under it** adds a note under a line, such as "1 Hr. walkaway meal". It has no price.

### How the total is worked out

| Amount | How |
|---|---|
| Cost | Rate × time qty, or just the rate if there's no time qty |
| Extended | Cost × qty |
| Subtotal | All the extended amounts |
| Sales tax | A percentage of the subtotal, or an amount you type |
| Total | Subtotal + sales tax + shipping |

Each amount is rounded to the nearest cent before it's used in the next, so the amounts on the PDF always add up. Shipping isn't taxed.

## Statuses {#statuses}

The buttons at the top move a purchase order to its next status. You can add a note each time, which is kept in the **History**.

| Status | Meaning | Can move to |
|---|---|---|
| **Draft** | Being written | Quote requested, Tentative, Issued, Cancelled |
| **Quote requested** | Waiting for a price | Draft, Tentative, Issued, Cancelled |
| **Tentative** | Planned, not committed to | Draft, Quote requested, Issued, Cancelled |
| **Issued** | Sent to the vendor | Confirmed, Part received, Received, Closed, Cancelled |
| **Confirmed** | The vendor has agreed | Issued, Part received, Received, Closed, Cancelled |
| **Part received** | Some of it has come | Confirmed, Received, Closed |
| **Received** | All of it has come | Confirmed, Part received, Closed |
| **Closed** | Finished with | Only back to the status it had before |
| **Cancelled** | Called off | Only back to the status it had before |

Issuing needs its own permission and at least one line. If there's no order date, it's set to the day you issue it.

## Changing an issued purchase order {#revisions}

You can edit a purchase order freely until it's issued. After that, saving a change to anything the vendor sees makes a new revision: LPO-1042 becomes LPO-1042 R2. This needs permission to issue purchase orders. Changing the internal notes, project or account manager doesn't make a revision.

**Revisions** lists each one with its latest PDF.

:::tip

Generate a PDF each time you issue or revise a purchase order. Only the PDF keeps a copy of what an earlier revision said.

:::

## The PDF

- **Preview** opens the PDF without keeping it.
- **Generate PDF** makes it and keeps it under **Documents**, if you can edit purchase orders and your business has file storage. Otherwise it's downloaded.

Drafts and cancelled purchase orders have a watermark. The [document settings](./document-settings#purchase-orders) decide the design, the number prefixes, the terms printed at the end and the signature lines.

## Deleting a purchase order

You can delete one that was never issued, or that has been cancelled. Its number isn't used again.

## Related pages

- [Vendors](./vendors), who you buy from
- [Document settings](./document-settings)
- [Permissions reference](./permissions-reference#purchase-orders)
