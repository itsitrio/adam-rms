---
sidebar_position: 6
title: Project Finance
---

# Project Finance

The **Finance** tab adds up what the project costs the client, records what they've paid, and tracks when the rest is due. It's only on project types that use finance, and you need the **Projects - Project Payments: View** permission to see it.

![The Finance tab, with the Overview totals, the Payment Collection card showing the payment due date, and the Invoice Notes and Delivery Notes cards](/img/screenshots/project-finance.png)

## The overview

- **Equipment SubTotal**: the assets' prices before discounts (see [Assets on a Project](./assets#prices-and-rates)), plus any priced note lines on the [quote layout](./documents#quote-layout).
- **Discounts**: what the discounts on equipment take off.
- **Equipment Total**: the equipment after discounts.
- **Sales**, **Staffing** and **Subrentals**: the other lines you've added (see below), after any [discounts on them](#line-discounts).
- **Discounts** (above SubTotal, only when there are any): what [discounts on the whole project](#project-discounts) take off.
- **SubTotal**: what the project costs the client.
- **Payments Received to Date**, and the **Grand Total Outstanding** still to pay.

**Update to current rates** re-prices the equipment at today's rates; see [Prices and rates](./assets#prices-and-rates).

## Adding costs

AnthroRMS works out the equipment from the assets on the project. To charge for anything else, click the arrow beside **Add Payment Received** and choose (sales and subrentals are only on project types that include them):

- **Add Sales Item**: something the client buys and keeps, such as gel, tape or batteries.
- **Add Subrental**: equipment you hire in from another company for the project. If your business has [its own name for these](../business/document-settings#subrentals), such as "Cross Hire", you'll see that instead of "Subrental".
- **Add Staff Cost**: crew or labor you charge for that isn't on the project's crew. For people on the Crew tab, [give them a price there](./crew#pricing) instead.

Fill in the **Quantity**, the **Supplier**, a **Description** and the **Amount** for one unit, then click **Save changes**. The line's total is the quantity times the amount. You need the **Projects - Project Payments: Create** permission.

A subrental can also have a **Weight each**, in your business's unit of weight. It's optional: use it when what you hire in matters for the truck or the rigging. The quantity times the weight counts toward the project's total weight while the line is charged (not while it's [muted](#muted)), and documents print it in the weight column.

If you can see the payments ledger (the **Finance - Payments Ledger: View** permission), you can also enter **Our cost**: what one unit costs your business, such as the supplier's price or the crew's pay. It's used by the profit reports and the client never sees it. You can set it later with the **change** link beside the line.

Lines are listed by kind under the overview, grouped by supplier.

Staff lines marked **From Crew** belong to people on the [Crew tab](./crew#pricing) who have a price. They can't be edited or deleted here: click the people button beside one to go to the Crew tab, and change or remove the person there.

Quotes and invoices list Staff together, without the supplier's name.

**Vendor** is who you're buying the line from, chosen from your [vendors](../business/vendors). It's optional, and the client doesn't see it. Tick lines to [make purchase orders from them](../business/purchase-orders#from-lines); each line then shows its purchase order's number and status. If you made the purchase order first, [add its lines to the project](../business/purchase-orders#add-to-project) from there.

If you can see costs, what all these lines and the crew cost you is under the overview. It includes expenses for the project on approved [vendor bills](../business/vendor-bills#project-costs). If you can view vendor bills too, it also says how much the project's purchase orders come to, and what vendors have billed and been paid for them.

### Discounts on sales, subrentals and staff {#line-discounts}

Enter a **Discount %** from 0 to 100 when you add or edit a sales item, subrental or staff cost, or on the [Quote Layout tab](./documents#edit-lines). Leave it empty for none. For people on the Crew tab, [set their discount there](./crew#pricing). You need the same permission as for changing the line's price, **Projects - Project Payments: Create**.

The discount is taken off the line's total, and what's left is what counts everywhere: the project's totals, quotes, change orders, invoices, what the client owes and the reports. It never changes **Our cost** or a purchase order, so the line's margin is smaller.

Quotes and invoices print the line's full price and, in the column for prices after discounts, what it comes to. The totals say how much has been taken off the subrentals, sales or staff, apart from the equipment's **Discounts**.

### A discount on the whole project {#project-discounts}

To take something off the whole job rather than one line, click the arrow beside **Add Payment Received** and choose **Add Discount**. Give it a **Description**, which is what the client sees, such as "Returning customer discount", and either:

- an **Amount**, such as 50.00, or
- a **Discount %** of everything the project charges: equipment, sales, subrentals and staff, after their own discounts. A percentage follows the project, so it's worked out again whenever a line or a price changes.

Fill in one or the other, not both. A project can have several discounts; they're listed in the **Discounts** card with what each takes off, and you can edit or delete them there. Together they never take off more than the project charges.

A discount isn't a payment: it lowers what the client owes without any money being received, so it isn't in the payments ledger or on a receipt. Quotes and invoices print the subtotal, each discount by name, then the total. Reports count it as less revenue. You need the **Projects - Project Payments: Create** permission to add or change one, and **Projects - Project Payments: Delete** to delete one.

### Muted lines {#muted}

Mute a line to keep it on the project for planning and buying, but off everything the client gets. Tick **Start muted** when you add it, or tick lines in the list and click **Mute** or **Unmute**. Crew can be muted in the same way on the [Crew tab](./crew).

A muted line is gray, with a **Muted** tag:

- **Its price never counts.** It isn't on quotes, invoices or other client documents, or in the project's totals, what the client owes, or the reports' income.
- **Its cost counts once you're buying it**, when it's on a purchase order that isn't cancelled. A quote you haven't chosen doesn't count.

A note under the overview says how many lines are muted. Your business can have [new lines start muted](../business/document-settings#start-muted). Payments received can't be muted.

For assets, use [Hide from quotes & invoices](./documents#hiding-lines-from-quotes-and-invoices) instead.

## Budget vs actual {#budget}

**Budget vs actual** compares what the project was planned to cost with what has been ordered, received, billed and paid, for labor, subrentals, sales and other expenses, and its planned margin with its actual one. Something that costs more than planned by over 10%, or the percentage your business chose, is flagged. [Reports](../business/reports#budget-vs-actual) explains each figure, and compares many projects at once.

You need permission to see what crew and lines cost, and to view vendor bills.

## Recording a payment

When the client pays:

1. Click **Add Payment Received**.
2. Enter the **Date** it was paid, a **Reference** (such as their payment reference or check number), the **Payment Method** (Credit Card, Debit Card, Bank Transfer, Cash, Cheque or Other), a **Description** if you want one, and the **Amount**.
3. Click **Save changes**.

Payments are listed under **Payments Received**. If the project has [invoices](./documents#invoices), choose which one the payment is **For**, or leave it as **The project as a whole**. A payment for the whole project is credit, and pays the oldest invoice that still has a balance. If a payment for an invoice is more than its balance, the rest is credit too. Either way the project's own totals are the same.

To change a payment or a cost line, click its pencil; to delete it, click its bin (needs the **Projects - Project Payments: Delete** permission). If your installation stores files, click a line's paperclip to see or upload files for it, such as a receipt or a supplier's invoice. That needs the **Projects - Project Payments: View - File Attachments** and **Create - File Attachments** permissions.

All the payments across your business are on the **Payments** page under Business: see [Ledger](../business/ledger).

## Payment collection

The **Payment Collection** card shows when the project's payment is due and where it's up to:

- **Paid**: nothing is owed.
- **Not yet due**: something is owed, but the due date hasn't passed.
- **Past due**: something is still owed after the due date.
- **In collections** or **Written off**: someone has marked the project so.

The payment is due a number of days after the project's latest date, set as the payment terms in your business's [finance settings](../business/business-settings). The line under the date says where it came from.

With the **Projects: Edit - Payment Collection** permission you can:

- give the project its own due date: pick a date and click **Save** (leave it blank to go back to the business's payment terms);
- mark it as **In collections** or **Written off**, or back to **Being paid as normal**, and click **Save**;
- **Unlock the invoice due date**, if it was locked in when an invoice was generated (see [the options](./documents#the-options)), so it's worked out from the project's dates again.

Only projects whose status is at the **Won** stage of the sales pipeline count as revenue; the card says so when this one isn't. Pipeline stages are set on your [project statuses](../business/business-settings).

## Invoice and delivery notes

- **Invoice Notes** are printed on quotes and invoices when the **Invoice Notes** option is ticked, for things like payment details or what's included. Click **Edit Invoice Notes** to change them (needs the **Projects: Edit - Invoice Notes** permission).
- **Delivery Notes** are printed on delivery notes, for things like where to deliver and who to ask for. Click **Edit Delivery Notes** to change them (needs the **Projects: Edit - Delivery Notes** permission).

## Receivables

The **Receivables** page, under Business in the sidebar, lists the won projects that have ended, or whose payment is already due, and still have something owing. They're grouped into not yet due, past due, in collections and written off, with a total for each. You need the **Finance - Payments Ledger: View** permission.

A project's balance there comes from the same running totals as the projects list and the clients page. A project that has never been opened hasn't had its finances worked out yet, and is listed separately until someone opens it.

On an asset's page, its revenue to date is split the same way. Because payments are made against a whole project, an asset counts as paid for in the same proportion as each project's bill: if a project is half paid, half of what each asset earned on it counts as collected.

## Related pages

- [Clients](../business/clients): what each client has paid and still owes.
- [Ledger](../business/ledger): every payment across the business.
- [Reports](../business/reports): profit and other financial reports.
