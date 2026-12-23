---
sidebar_position: 5
title: Quotes, Invoices and Files
---

# Quotes, Invoices and Files

The **Documents** tab holds the documents you send the client (invoices, quotes and delivery notes) and your team's own notes and files. Which parts you see depends on the project's type and on whether your installation stores files.

![The Documents tab, with the Notes and File Attachments cards on the left and the Invoices, Quotes and Delivery Notes cards on the right, each with a Create button](/img/screenshots/project-files-notes.png)

Your business can rename the documents (for example "Quotation" or "Estimate" instead of "Quote") under [generated documents](../business/business-settings); the buttons use your names.

## Creating a quote, invoice or delivery note

1. Click **Create Quote**, **Create Invoice** or **Create Delivery Note**.
2. Tick what the document should show. On a wide screen a preview beside the options updates as you change them.
3. Click **Generate PDF** to create the document and keep a copy on the project, or **Draft Printout** to open it without keeping it.

Every PDF you generate is kept in its card on the tab, newest first, so you can see what the client was sent and when. Each has its [number](../business/document-settings#numbers), such as "Q-1042": generating it again keeps the number and adds a revision, "Q-1042 R2". A draft printout has no number. Kept documents count towards your business's file storage.

### The options

- **Cover Page**, **Business Logo**.
- **Client details** and **Our details**: which of the **Address**, **Email**, **Phone** and **Website** to print for the client (and the ship-to and carrier) and for your business.
- **Our address on this document**: shown when your business has more than one address. It starts at the project's address and only changes this document.
- **Project Manager**, **Venue**, **Total Mass**, **Total Value**, **Invoice Notes** (the project's invoice notes, set on the [Finance tab](./finance#invoice-and-delivery-notes)).
- **Include Sub-Projects, with a Summary Page**: see [Quoting sub-projects together](#quoting-sub-projects-together).
- The equipment: **Equipment List**, **Individual Items in Equipment List** (each asset rather than one line per type), **Flags & Blocks in Equipment List**, **Equipment Checkboxes** (boxes to tick when picking or checking), **Equipment Comments**, **Equipment Masses**, **Published Line Item Names** and **Merge Lines with the Same Published Name** (see [below](#published-line-item-names)).
- The money (quotes and invoices only): **Financial Totals**, **Prices**, **Equipment Discounts**, **Rate Breakdown** (how each line's price was worked out from the day and week rates), **Subrentals**, **Sales**, **Staff**.
- **Group Identical Crew** (quotes and invoices only): prints crew with the same role, time and rate as one line with how many there are. See [crew on the quote and invoice](./crew#client-documents).
- **Crew names** and **Supplier names** (quotes and invoices only): **Show all** or **Hide all** for this document alone, whatever is set elsewhere. Otherwise crew names are as set for each person, and suppliers follow your business's [document settings](../business/document-settings#names). These two aren't kept when you save your options as a default.
- **Footer Text**: your business's terms for that kind of document, set in [business settings](../business/business-settings).
- For quotes only, **Show Payments Received**: lists the payments you've already received under the subtotal, as an invoice does, and prints what's left to pay. It starts unticked, so a quote's grand total is for everything it quotes and payments aren't mentioned. It needs **Financial Totals** ticked too.
- For invoices only:
  - **Invoice & Payment Due Dates**: prints when the invoice was issued and when it's due.
  - **Payment Status Stamp**: marks the invoice Paid, Part Paid, Overdue, No Balance Due or In Credit, from the payments received.
  - **Lock in the due date when generating the PDF**: keeps the invoice's issue date and due date on the project, so later changes to the project's dates or your payment terms don't move them. Needs the **Projects: Edit - Payment Collection** permission. It applies when you click Generate PDF, not to a draft. Once locked, it shows **Due date locked in** with the date; unlock it from the [Finance tab](./finance#payment-collection).

A delivery note never shows prices, and prints the project's delivery notes.

How the document looks is your business's [document layout](../business/document-settings#document-layout).

Your choices start from your business's defaults for that kind of document. Click **Save these options as my default** to start from your own choices next time, or **Go back to the business's defaults** to undo that. With the **Business - Business Settings: Edit** permission you can **Save these options as the default for everyone**.

## Quote Layout

By default a quote lists the equipment under its asset categories. The **Quote Layout** tab lets you use your own headings instead, such as Lighting, Sound and Video for a stage, and add note lines. The layout is used on quotes, invoices and delivery notes. You need the **Projects - Project Assets: Edit - Quote Sections and Lines** permission to change it.

![The Quote Layout tab with two headings, Lighting and Sound and radio mics, a note line with a price under the second heading, and a Delivery and pickup note line at the end of the quote](/img/screenshots/project-quote-layout.png)

- Click **+ Heading** to add a heading. Use the arrows to reorder headings, the pencil to rename one and the bin to delete it.
- To put equipment under a heading, select it on the **Assets List** and click **Place in quote section** (the layers button). If you select one asset that has several units, such as 10 microphones, you can split the units between headings, for example 6 under Sound and 4 under Video.
- Anything not under a heading is listed under its asset category, after the headings.
- Click **+ Note Line** to add a line that isn't an asset, such as transport or a subrental, under a heading or at the end of the quote. A note line can have a quantity and a price; its price is added to the project's equipment total. Leave the price empty for a plain note.

### Hiding lines from quotes and invoices

Some assets only matter for picking and checking, not to the client, such as cases and cables that come with other equipment. Select them on the Assets List and click **Hide from quotes & invoices** (the crossed-out eye) to:

- hide them from quotes and invoices. They're still on delivery notes and everywhere else on the project, marked **Hidden**. Needs the **Projects - Project Assets: Edit - Quote Sections and Lines** permission.
- leave them out of the project's totals, so they aren't charged for. They're marked **Not charged** (hover over it to see what they would have cost); their weight and value still count. Needs the **Projects - Project Assets: Edit - Custom Price** permission.

You can do either or both. A line that's hidden but still charged is included in the quote's totals without being listed, which is useful when its cost is part of what it comes with.

Crew and finance lines have one switch for both: [mute them](./finance#muted).

### Published line item names

Sometimes you want to promise the client something that does the job without saying exactly which piece of equipment they'll get. Give an asset a published line item name on its page, such as "Wireless Microphone System", and a project can show it by that name instead of its make, model, tag and custom fields.

Click **Published line item names** (the mask button) on the Assets List:

- **Use published names for every asset**, for the whole project; or
- select some lines first and choose **Use published names** for just those (or **Show what they are** to undo it).

Lines shown by a published name have it beside them on the Assets List. Assets without a published name always show as they are.

On a document, untick **Published Line Item Names** for a copy that shows what everything really is, such as a pick list for the warehouse. Tick **Merge Lines with the Same Published Name** to put lines that share a name together as one line, with their quantities and prices added up, even if they're different models.

### Quoting sub-projects together

When a project has sub-projects, such as a festival with one for each stage and shared costs on the parent, tick **Include Sub-Projects, with a Summary Page** when creating a quote or invoice for the parent, or click **Create Combined Quote** on its [Sub-Projects tab](./sub-projects). The PDF starts with a summary page listing the parent and each sub-project with its dates and totals, and a grand total, then has the parent's document and each sub-project's in turn.

## Notes

Notes are for your team, such as rig notes, plans and meeting notes. They're only on project types that use notes.

- To add one, click **Create Note** and give it a title. Then write it in the editor and click **Save**, or **Save & Print**.
- To change a note, click its pencil. To print it, click the printer.

You need the **Projects - Project Notes: Create - Notes** and **Edit - Notes** permissions.

## File attachments

The **File Attachments** card keeps files with the project, such as drawings, risk assessments and contracts. Click the button at the top right of the card to see the files and upload more. Uploading needs the **Projects - Project File Attachments: Create** permission. The card is only shown when your installation stores files, your business has file storage turned on, and the project's type uses files.

## Purchase orders

The **Purchase orders** card lists the [purchase orders](../business/purchase-orders) for the project, with their statuses and totals. **New PO** starts another one for it, and **From project lines** [makes them](../business/purchase-orders#from-lines) from its crew and finance lines. You need permission to view purchase orders to see the card.
