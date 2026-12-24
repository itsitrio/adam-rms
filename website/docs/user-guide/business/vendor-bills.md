---
sidebar_position: 31.7
title: Vendor bills
help_for: [vendorBills.php, vendorBill.php]
---

# Vendor bills

A vendor bill is what a vendor asks you to pay: their invoice for a [purchase order](./purchase-orders), or for something you never ordered on one, such as a repair. AnthroRMS checks it against what you ordered and received, has someone approve it, and keeps track of what has been paid. It doesn't send money anywhere: pay the vendor as you do now, then record it here.

Open the list from **Vendor Bills**, under **BUSINESS** in the side menu. Seeing bills, entering, editing, approving and paying them each need their own [permission](./permissions-reference#vendor-bills). What you owe altogether, and when, is on the [Payables](./payables) page.

## The list

The **Bills** tab lists every bill, newest first. Search by its number or who it's from, and filter by status, when it's due, vendor or project (on a phone, tap **Filters** first). Bills are also on the [Documents](./documents) page, with your own documents. The status **Anything owed** shows everything still to be paid.

**Received, not billed** lists the purchase orders with more received than their vendors have billed you for, and how much. **Bill** starts a bill for one.

**Payments** lists what you've paid, and the credits vendors have given you.

**Export** saves what's listed as a spreadsheet (CSV): bills, or on the **Payments** tab, payments.

## Entering a bill {#entering}

1. Click **New bill**, or **Add a bill** on a purchase order's **Vendor's invoices** card, which fills in most of it.
2. Choose who it's **From**: a vendor, a team member, or a name you type.
3. Enter its number, date and **Total**, and the sales tax and shipping included in it if it lists them.
4. Check the **Terms**. They start as the purchase order's or the vendor's. Terms such as "Net 30" or "Due in 15 days" work out when it's **Due**; for others, enter the date yourself.
5. Say what it's for (below), and attach the bill if you have it as a file.
6. Click **Submit for approval**, or **Save as a draft** to finish it later.

### What it's for {#lines}

Add a line for each thing the bill covers:

- **Purchase order**: one of theirs that has been issued. One bill can cover several, and a purchase order can have several bills. To bill only one line of what was received, choose it under **Received**, with the quantity billed.
- **Expense**: anything that isn't on a purchase order. Describe it, and choose a **Project** if it was for one.

With one line, you can leave its amount empty for the whole bill. Otherwise the lines, sales tax and shipping have to add up to the total before you can submit it. Sales tax and shipping are shared between the lines in proportion to their amounts.

### Bills and what projects cost {#project-costs}

An expense with a project is added to what that project costs you, with its share of the sales tax and shipping, once the bill is approved. It's under the overview of the project's [Finance tab](../projects/finance) and in the [reports](./reports).

- If the project already has a line for it, untick **Add it to what the project costs**, or it would count twice.
- Purchase order lines on a bill never add to a project's costs, as the project's own lines have them.
- Voiding the bill takes the cost off again.
- An expense without a project counts as an [overhead](./reports#overheads-no-project) in the reports.

### The same bill twice {#duplicates}

A vendor can't have two bills with the same number, unless one is void. You're warned, but not stopped, if the number is nearly the same as another ("INV-0077" and "INV 77"), or if another has the same date and total.

## Ordered, received and billed {#match}

A bill for a purchase order shows what was ordered, what was received, what other bills have charged for it, and what this one does. All of them include sales tax and shipping. **Received** is the [actual cost](./purchase-orders#receiving) of what came, less what was sent back. **Check this** appears, with the reason, if:

- nothing has been received yet
- the bills come to more than what was received, or more than what was ordered
- the bill charges for more of a received line than came, or at a higher price (when the bill's line says which one it's for)
- it looks like another bill

Your business can choose [how much of a difference to allow](./document-settings#vendor-bill-settings). None of this stops anyone from approving the bill.

## Approving {#approving}

| Status | Meaning |
|---|---|
| **Draft** | Not finished. Nothing is owed on it yet |
| **Awaiting approval** | Waiting for someone to approve it |
| **Approved** | Ready to pay |
| **Part paid** | Some of it is paid |
| **Paid** | All of it is paid |
| **Disputed** | You don't agree with it. It can't be paid until the dispute is resolved |
| **Void** | Entered by mistake, or canceled by the vendor. Nothing is owed on it |

The buttons at the top of a bill change its status. Disputing and voiding ask for the reason. A bill is never deleted: void it, and it stays in the list with its history. Void is final.

What a bill says can be changed until it's approved. After that, only its note and due date can. To correct anything else, take back its approval first, which needs voiding any payment of it.

Your business can choose to have bills that match approved automatically, or not to let people approve bills they entered. See the [settings](./document-settings#vendor-bill-settings).

**History** at the bottom lists who entered, changed, approved and paid it, and when.

## Recording a payment {#paying}

Click **Record payment** on a bill. To pay several of a vendor's bills with one check or transfer, tick them on the list and click **Pay ticked bills**, or use **Pay** on the [Payables](./payables) page.

1. Tick the bills it's for. **Pay** is how much of each; change it to pay part of a bill.
2. Check the amount and date. Choose how it was paid, or type another way, and enter the check number or reference.
3. Click **Record payment**.

- **Discounts for paying early**: with terms such as "2/10 Net 30", the discount is filled in under **Discount** if you're in time. You can change it, or enter one the vendor agreed to. The bill counts as paid when the payment and the discount cover it.
- **Paying too much**: what isn't for any bill is kept as credit with that vendor.

### Credits {#credits}

When a vendor gives you a credit note or refund to use later, click **Record a credit** on their [page](./vendors#vendor-page), or on one of their bills, and enter it. A credit, or what you paid too much, can be used on any of the vendor's approved bills: open the bill and click **Use credit**.

A credit lowers what you owe. Once it's used on a bill, it also lowers what the projects on that bill cost, on their [Finance tab](../projects/finance#budget) and in the [reports](./reports). If the bill is for more than one project, the credit is shared between them in proportion to what each has on the bill. If you're credited for more than a project was charged, its cost can show as less than nothing.

A credit that hasn't been used on a bill yet doesn't change any project's cost, and voiding a credit puts the cost back.

### Voiding a payment {#voiding}

If a check is lost or something was entered wrong, click **Void** beside the payment and say why. Everything it paid is owed again. It stays in the list, marked **Void**.

## Missing paperwork {#paperwork}

If your business requires [paperwork](./vendors#paperwork) from vendors, you're warned when approving or paying a bill from one whose W-9 or insurance is missing or has expired. Your business can choose to [stop payments](./document-settings#vendor-bill-settings) to them until it's in.

## For your accounting software {#accounting}

The [accounting export](./reports#accounting-export) has bills and payments, and your invoices, as a CSV file to import.

## Related pages

- [Payables](./payables), what you owe and when
- [Purchase orders](./purchase-orders), what you've ordered and received
- [Vendors](./vendors)
- [Permissions reference](./permissions-reference#vendor-bills)
