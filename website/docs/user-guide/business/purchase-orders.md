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

A project's purchase orders are also on its [Documents tab](../projects/documents), where **New PO** starts one for that project. The purchase order button on a [vendor's](./vendors) row lists theirs.

## Creating a purchase order

1. Click **+** beside the search box, or **New PO** on a project.
2. Choose the **Type**: **Labor**, **Subrental**, **Service** or **Goods**. It decides the number's prefix and the columns on the PDF. You can change it until the purchase order is issued.
3. Choose who it's **For**:
    - **Vendor**: one from your list of vendors
    - **Team member**: someone in your business
    - **Other name**: type a name, such as a freelancer you don't want to add as a vendor
4. Fill in the rest. The contact, address, email, phone and terms you leave empty are copied from the vendor or team member.
5. Add the [lines](#lines) and click **Create**.

The details of who it's for are kept on the purchase order as they were when you chose them. Editing the vendor later doesn't change purchase orders you've already made.

**Ship to, or venue** is where the goods go or the work is. Use **Copy from** to fill it in from your own addresses or [locations](./locations). A new purchase order for a project starts with the project's venue. **Internal notes** are never printed.

## From a project's lines {#from-lines}

You don't need to type a line twice. The crew and finance lines on a project already say what you're buying and what it costs, so make the purchase order from them.

1. On the project's **Crew** or **Finance** tab, tick the crew, sales, staff or subrental lines you want. The buttons appear at the bottom of the page.
2. Click **Create purchase order**. Or click **From project lines** on the **Purchase orders** card and tick them there.
3. If a line doesn't say who it's from, choose a vendor or type a name. If you ticked sales or staff lines, choose whether they're **Goods** or **A service**.
4. Check what will be made, then click **Create**.

You get a draft for each person or company, and for each type. Crew go on a labor purchase order made out to them, or to the vendor chosen on their entry. A name you typed in works as it is: you don't need to add a vendor or a team member for it.

The purchase order has what the lines **cost** you. It never has what the client pays. Regular time, overtime, weekly overtime and meal penalties are separate lines, and crew who are the same are printed as one line with a quantity. A person's comment isn't copied, in case it's private: add a row under the line for anything they should see.

You need permission to create purchase orders and to see what the lines cost.

### Keeping up with the project

Each line shows its purchase order's number and status on the project. A line can be on one purchase order at a time, not counting [quotes](#quotes).

- **Until it's issued**, the purchase order follows the project. Change someone's hours, a cost or a quantity and its line changes too. Take a line off the project and it comes off the purchase order.
- **Once it's issued**, it's never changed for you. Both the project and the purchase order say that they differ. Click **Update PO** to make a [revision](#revisions) that matches the project, which needs permission to issue purchase orders.

On the purchase order, the quantity, description, time and rate of a line from a project can't be edited: click its link to change it on the project. Its notes and part number, the rows under it, and any other lines you add are the purchase order's own, and are kept.

Changing who the purchase order is for changes it on the project's lines as well. Cancelling or deleting the purchase order, or deleting a line from it, frees the project's lines for another.

### Comparing quotes {#quotes}

To get prices from several vendors for the same lines:

1. Tick the lines and click **Request quotes**.
2. Choose the vendors to ask, or type their names, then click **Request quotes**. Each gets a purchase order with the status **Quote requested**. It doesn't have your own costs on it.
3. When a vendor replies, open theirs and type what they **Quoted** for each line, then save.
4. Open the one you want and click **Choose this quote**. Then choose whether to keep the others or cancel them.

Choosing a quote copies its cost and vendor to the project's lines. A crew price that's a markup follows the new cost, as it does when you edit the cost yourself; other client prices stay as they are. Until you choose one, the project uses the cost you'd put in yourself.

The others are kept, marked **Alternative quote**, and don't count toward what the project costs. You can change your mind until the chosen one is issued. A quote that hasn't been chosen can't be issued.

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
