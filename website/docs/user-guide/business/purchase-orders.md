---
sidebar_position: 31.6
title: Purchase orders
help_for: [purchaseOrders.php, purchaseOrder.php]
---

# Purchase orders

A purchase order says what you've agreed to buy, rent or hire from someone, and at what price. Each has its own number, a status, and a PDF you can send.

Open the list from **Purchase Orders**, under **BUSINESS** in the side menu. You need permission to view purchase orders to see it. Creating, editing, issuing, receiving and deleting them each need their own [permission](./permissions-reference#purchase-orders).

## The list

The newest purchase order is first, 20 to a page. Search by number, or by the name or contact of who it's for, and filter by status, type, vendor or project (on a phone, tap **Filters** first). **To do** narrows the list to what is still **To receive**, **Subrentals to return**, **Overdue subrentals** or **Old drafts** (older than the number of days in the [document settings](./document-settings#purchase-orders)). **Outstanding** is what the lines that are still to come cost, before sales tax and shipping. **Sent** beside the status means it has been [emailed](#sending); point at it to see when and to whom. Click a number to open it, or tap anywhere on it on a phone.

To find a purchase order by what its lines say, by date or by total, or to download a list, use the [Documents](./documents) page. A project's purchase orders are also on its [Documents tab](../projects/documents), where **New PO** starts one for that project. A [vendor's page](./vendors#vendor-page) lists theirs.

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

## Duplicating one {#duplicating}

**Duplicate**, on a purchase order's page, makes a new draft with the next number. It is for the same vendor and has the same lines, terms, sales tax, shipping, ship-to address and notes to the vendor. What was received and billed, the internal notes, files and emails stay with the first one.

- **Project**: the new one isn't for a project unless you choose one.
- **Move its dates to start on** moves the date it's required by and its lines' dates by the same number of days, so that the first of them is on the day you choose. Leave it empty to leave the dates out.

Lines that came [from a project's lines](#from-lines) are copied as ordinary lines, which you can change. They don't follow the project, as a project's line can only be on one purchase order. To order a project's own lines, start from the project instead.

You need permission to create purchase orders.

## Templates {#templates}

Save a purchase order you make often as a template: open it, choose **Save as template** and give it a name. It keeps the lines, terms, sales tax, shipping, ship-to address and notes to the vendor, and who it's for unless you untick **Always for**. It doesn't keep dates or a project.

**Templates**, at the top of the list of purchase orders, has your business's templates. **Use** opens a new purchase order filled in from one. Nothing is made until you save it. **Rename** and **Delete** need permission to edit purchase orders. Deleting a template leaves the purchase orders made from it.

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

A line you typed onto a purchase order isn't on the project, and doesn't follow it, until you [add it there](#add-to-project).

### Adding a purchase order's lines to the project {#add-to-project}

If you started with the purchase order, you can still charge the client for what's on it. Any line you typed can go on the project's quote and invoice, whatever type of purchase order it's on.

1. Choose the purchase order's **Project**, and save.
2. Click **Add to project as…** under a line. Or click **Add lines to project as…** to add several at once, then untick any you don't want.
3. Under **Add as**, choose where the client sees them: with your subrentals, as a **Sale** (consumables, or anything you buy and bill on), or as **Labor**, with the staff.
4. To print them under one of the project's own [quote headings](../projects/documents#quote-layout), choose it under **Quote heading**.
5. Under **Client price**, enter a markup over what the lines cost you, or an amount for each. The price starts empty. A line without one goes on the project with a price of 0, and is printed that way until you give it a price on the **Finance** tab.
6. Click **Add to project**.

The project's line has the same description, quantity and cost, and the purchase order's vendor. If the purchase order's line has a **Time qty**, the cost of one is the rate for all of that time. If your business has new lines [start muted](./document-settings#start-muted), these do too, so the client isn't charged until you unmute them.

From then on it's as if the purchase order had been [made from that line](#keeping-up-with-the-project): the line links to the project, follows it until the purchase order is issued, and shows when they differ after that. You can add lines to the project after issuing as well. That doesn't make a revision, as nothing on the purchase order changes.

Lines on a project have whole quantities, so a line for 2.5 of something can't be added until you change its quantity. You don't need to add a line just to count what it costs: [Budget vs actual](../projects/finance#budget) includes the project's purchase orders once they are issued, whether or not the client pays for what's on them.

You need permission to edit purchase orders (and to issue them, once it has been issued), to add project payments, and to see the payments ledger. Choosing a heading also needs permission to edit quote sections and lines.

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
- **Starts** and **Due back** (subrental only): when you have the gear, printed under the line. On a purchase order made from a project's lines they start as the project's dates.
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

[Receiving](#receiving) sets **Part received** and **Received** for you. If everything received is reversed, the purchase order goes back to **Confirmed**.

Issuing needs its own permission and at least one line. If there's no order date, it's set to the day you issue it.

## Receiving {#receiving}

Record what has come once a purchase order has been issued. You need permission to receive purchase orders.

1. Open the purchase order and click **Receive**.
2. Enter how much of each line you're receiving now, or click **Receive all remaining**. Leave a line empty if none of it has come.
3. Check the **Date received**. Add a note, and the packing slip or timesheet if your business has file storage.
4. Click **Receive**.

The **Received** card shows what was ordered, received and is outstanding on each line, and what it all cost. **Receipts** lists each delivery with who recorded it.

You can receive more than you ordered. You're asked to confirm it, and the line and the receipt are marked **more than ordered**.

### Actual hours {#actual-hours}

Labor lines ask how long people really worked. The purchase order keeps the time you ordered and shows the **Actual time** and **Actual cost** beside it, which is what the vendor's bill should come to.

For crew from a project, enter the whole shift as one number. Overtime, weekly overtime and minimum calls are worked out from it by the [same rules](../projects/crew#overtime) as their cost. Overtime you didn't order is shown as its own line, marked **Not ordered**.

Tick **Update the crew entry to actual hours** to change the project too:

- **Cost only: the client price stays as quoted** changes what the person costs you. The crew list then shows both times, such as "10 hours quoted / 11.5 hours actual".
- **Cost and price: the client pays for actual hours** changes the time on the entry itself, and with it the client's price.

It's ticked with **Cost and price** for crew marked [Estimate - client pays actuals](../projects/crew#client-documents), and otherwise not ticked. You need permission to edit the crew and their costs or prices.

Because you made the change by receiving, the purchase order isn't marked as different from the project. It's still marked if something else changes, such as the rate, or if someone's longer day turns a later shift you haven't received yet into weekly overtime.

### Adding goods to your assets {#to-assets}

On a goods purchase order, tick **Add to assets** under a line as you receive it. You need permission to create assets.

Choose the asset type or create a new one, how many to add, and whether to add **An asset each** or **One asset with a quantity**. Their purchase cost is the line's rate and their purchase date is the date received. The purchase order links to the assets, and each asset's page says which purchase order it was **Purchased on**.

Leave it unticked for things you don't track, such as tape and batteries.

If the purchase order is for a project, you can also tick **Assign to** followed by the project's name. Each new asset then goes on the project's **Assets List**, just as if you had [added it from the project](../projects/assets), and counts in the project's totals. With **One asset with a quantity**, all the units you add are assigned.

- The price comes from the asset type's day and week rates, not from what you paid. An asset type you create while receiving has no rates yet, so its assets are assigned at zero. Set its rates, then update the rates on the project.
- You need permission to assign assets to projects. The option isn't shown if you don't have it, if the project is archived, or if its project type doesn't use assets.
- If something can't be assigned, for example because the project has no dates, the receipt and the new assets are still saved. You're told which assets weren't assigned and why, so you can assign them from the project later.

### Returning rented gear {#returning}

On a subrental, receiving records that the gear has arrived. When it goes back, click **Return to vendor** and enter how much, the date and a note.

Each line shows how much is out and when it's **Due back**, and is marked **Overdue** from the day after. The list of purchase orders has the same badge. AnthroRMS doesn't send reminders, so check the **Overdue subrentals** filter.

### Reversing a receipt {#reversing}

If something was recorded by mistake, click **Reverse** beside the receipt or return and say why. It stays in the list, crossed out, but no longer counts.

- A crew entry the receipt changed gets its earlier time back, unless someone has changed the time since. You're told if it couldn't be put back.
- Assets added from the receipt are **not** deleted. They're listed so you can archive them yourself. If they were assigned to the project, they stay on it until you remove them there.
- If the gear has been returned to the vendor, reverse the return first.

Reopen a closed purchase order to receive, return or reverse anything on it.

## The vendor's invoices {#vendor-invoices}

When the vendor sends an invoice, click **Add a bill** on the **Vendor's invoices** card. It starts a [vendor bill](./vendor-bills) for what was received and hasn't been billed yet. The card lists every bill that covers this purchase order, with its status. You need permission to view vendor bills to see it.

Below them you see how much has been billed of what was received, and whether they match. What was received is the actual cost of the lines, plus sales tax and shipping. A sales tax percentage is of what has come; a typed sales tax amount and the shipping count in full.

When everything has been received, billed and paid, and nothing rented is still out, the card offers to close the purchase order. Your business can have that [done automatically](./document-settings#vendor-bill-settings).

A purchase order with bills can't be canceled until they're void.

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

## Sending it by email {#sending}

You need permission to issue purchase orders to send one.

1. Open the purchase order and click **Send**. On a draft or tentative one the button is **Issue and send**, which issues it first. On one with a quote requested it's **Send request for quote**.
2. Check who it goes **To**. It starts with the email address on the purchase order. Separate several addresses with commas, and use **Cc** for copies.
3. Change the subject and message if you like. Their usual wording is in the [document settings](./document-settings#purchase-order-emails).
4. Click **Send**.

The PDF of the current revision is attached. If there isn't one, or something has changed since it was made, a new one is made and kept under **Documents**. Without file storage it's sent but not kept. A request for a quote is titled "Request for Quote" instead of "Purchase Order".

The email comes from your business's name, at the address your server sends all its emails from. Replies go to you.

The page then shows when it was sent and to whom, and points out if you've revised it since. The **History** has every email. If an email can't be sent, you're told why and nothing is recorded as sent. "Sent" means your mail server accepted it, so watch for a reply saying it couldn't be delivered.

If there's no **Send** button and the page says purchase orders can't be emailed, whoever runs your server needs to [set up email](../../hosting/email).

## Letting the vendor confirm it {#vendor-confirmation}

If your business [turns this on](./document-settings#purchase-order-emails), the email of an issued purchase order has a link to a page showing that purchase order. The vendor doesn't need an account. They type their name and choose:

- **Confirm purchase order**: it moves to **Confirmed**.
- **Decline or request a change**: its status stays the same, and you get their note.

Either way it's added to the **History** with their name, the time and their IP address, and whoever sent the email is notified by email. If they have left your business, the account manager is told instead. You can turn that email off under [Notifications](../account#notifications).

The page shows what the PDF shows, and never your internal notes. Anyone with the link can open it and answer, so a typed name isn't proof of who confirmed it.

The link works for 60 days. It stops earlier if you revise or cancel the purchase order, or turn the page off. Send it again to give the vendor a new link. Once you've marked the purchase order as received or closed, the vendor can still read it but can't answer.

## Deleting a purchase order

You can delete one that was never issued, or that has been cancelled. Its number isn't used again.

## Related pages

- [Vendors](./vendors), who you buy from
- [Vendor bills](./vendor-bills), what they ask you to pay
- [Document settings](./document-settings)
- [Permissions reference](./permissions-reference#purchase-orders)
