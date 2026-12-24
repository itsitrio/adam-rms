---
sidebar_position: 31.7
title: Documents
help_for: [documents.php]
---

# Documents

The **Documents** page lists every numbered document your business has made, whichever project it belongs to: quotes, change orders, invoices, delivery notes and purchase orders. It also lists the [bills vendors send you](./vendor-bills). Use it to find one from its number, or to answer questions such as "which invoices did we send this client last spring?".

Open it from **Documents**, under **BUSINESS** in the side menu.

## Find a document by its number {#number}

Type the number into the **Search** box at the top of any page, or into the box on the Documents page, and press Enter. However you type it, the document comes first:

- With or without what's printed before it: `INV-12`, `inv12`, `#12` and `12` all find invoice 12. Every document you make has a different number, so the number is enough
- With a revision: `Q-18 R2` or `q18r2` finds that revision. Without one you get the newest
- With a prefix you [used to use](./document-settings#numbers). The list shows the number as it's printed on the document

A [vendor bill](./vendor-bills) has the vendor's own number, so type it as it's written on the bill. Any part of it finds the bill too, but only the whole number puts it first. A bill can have the same number as one of your documents, or as another vendor's bill; you then get them all.

When only one document has that number, the top bar's results have an **Open** button that goes straight to it.

## Search for anything else

The box also finds words in:

- The project's, client's, vendor's or payee's name
- The descriptions of the document's lines, and a purchase order's part numbers and line notes
- Who accepted a quote or change order, and the note about it
- A purchase order's contact and ship-to name

Vendor bills are only searched by their number and who they're from.

If you type several words, only documents that match all of them are listed. A very long document is searched by its first few hundred lines. Quotes and invoices from before the app kept a copy of their lines can't be found by those lines.

## Filter and sort

On a phone, tap **Filters** first.

- **Type**: tick as many as you like
- **Status**: such as **Sent**, **Part paid**, **Void** or **Cancelled**. **No status** is for documents that don't have one, such as delivery notes
- **Project**, **Client** and **Vendor**. A vendor bill is found by the projects its lines are for, but not by client
- **From** and **To**: when the document, or that revision of it, was made, or the date on a vendor bill
- **Smallest total** and **Largest total**
- **Imported, not yet locked**: only [imported documents](#imported) that someone still has to check. It's there while your business has any
- **Has revisions**: only documents that have been revised
- **Current revision only**: on unless you untick it. Earlier revisions are then listed too, as **Superseded**

Click **Number**, **Date** or **Total** at the top of the list to sort by it, and again to reverse the order. The newest is first to start with, 25 to a page.

## What's in the list

Click a number to go to the document: a purchase order's or vendor bill's page, or its project's [Documents tab](../projects/documents) with the document highlighted. The file icon at the end of the row opens the PDF: for a vendor bill, the newest one attached to it. If a document has been revised, **earlier** under its number opens the revisions before it.

Purchase orders from before this page was added have no total against their earlier revisions.

## Imported documents {#imported}

Quotes, invoices and delivery notes from before documents had numbers aren't listed until the people who run your server import them for your business. Ask them if you'd like that. Imported documents are marked **Imported**, and **Not locked** until someone has checked them. If they were imported without numbers, they're listed as "Imported" with their date, and can't be found by number.

Click **Edit** under one to enter what its PDF says, and **Confirm and lock** when it's right. Until then it counts nowhere. If you'd rather make it again, click **Delete**: its PDF stays on the project. See [Old documents that were imported](../projects/documents#imported).

## Download the list

**CSV** downloads every document that matches your search and filters, not only the page you're on, for a spreadsheet.

## Who sees what {#permissions}

You only find documents you could open where they live:

| Document | Needs [permission](./permissions-reference) to |
|----------|-----------------------|
| Quotes and change orders | View projects, and view quotes |
| Invoices | View projects, and view their payments |
| Delivery notes | View projects |
| Purchase orders | View purchase orders |
| Vendor bills | View vendor bills |

Documents of deleted projects aren't listed. Projects of a type with finance turned off don't show totals.

## Related pages

- [Quotes, invoices and files](../projects/documents)
- [Purchase orders](./purchase-orders)
- [Vendor bills](./vendor-bills)
- [Document numbers](./document-settings#numbers)
- [Search](../search/search)
