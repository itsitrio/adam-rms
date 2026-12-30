---
sidebar_position: 39
title: Document settings
help_for: [instances/configuration/invoices.php]
---

# Document settings

**Settings > Documents**, in the **Money & documents** group of the settings menu, controls how your quotes, invoices, delivery notes, [change orders](../projects/documents#change-orders), [call sheets](../projects/documents#call-sheets) and [purchase orders](./purchase-orders) look and what they say. Anyone who can view the business settings can open it; saving needs permission to edit the business settings.

The settings are on eight tabs:

- **Look & layout**: what every document shares
- **Invoice**, **Quote** and **Delivery note**: what each one says
- **Change order** and **Call sheet**: the same for those
- **Purchase orders**: their number prefixes, terms, signature lines and emails, and how vendors' bills are checked
- **Wording**: the words printed on all of them

One **Save** at the bottom saves every tab.

## Previewing

**Preview**, next to **Save**, shows a document with the settings as they are on the page, saved or not, so you can try each [layout](#document-layout) before choosing one. It sits beside the settings on a wide screen, and over the page on a smaller one. Choose **Quote**, **Invoice**, **Delivery note**, **Change order**, **Call sheet** or **Purchase order** at its top; opening a document's tab chooses it for you. For a quote, invoice or delivery note, tick **Cover page** to include one.

The preview starts with your newest project, or your newest purchase order, and says which at the bottom. If the business has none yet, it starts with a sample. To see the settings on another, such as a project with a ship-to, a carrier, crew or subrentals, choose it from the box at the top of the preview: search for a project by its name or client, or for a purchase order by its number or who it's for. Archived projects aren't listed. Your choice is remembered in this browser. If the project has no accepted quote, the change order previews as if everything had been added. **Purchase order** is only there if you can view purchase orders, and shows its number with the prefix on the page, as a new one would have. If something on the page can't be saved, such as a percentage that's too high, the preview says so instead. A preview is never stored and doesn't use up a number.

### The sample project {#sample-project}

**Sample project** is first in the list of projects, and a sample purchase order of each type is first in the list of purchase orders. They are made up, with something in every part of each document, so you can see parts that your own projects may not have yet:

- A client, a ship-to, a carrier and a venue
- Equipment under more than one heading, with a discount, and a subrental, sales and a service
- Crew in several roles, one of them an estimate and one not filled yet
- On the invoice, which is for half of what is left: a deposit, a payment, what was invoiced before and what isn't invoiced yet. If you don't have permission to add project payments, it's for all that is left, and if you can't view them, those parts are left out
- On the change order: lines added, removed and repriced, and a changed date

They use your business's currency, region and wording. They are only for the preview: they aren't saved, and don't appear in your projects, purchase orders, searches or reports.

## Look & layout

### Document layout {#document-layout}

**Document layout** is the overall design of your quotes, invoices and delivery notes:

- **Current**: the design documents have always had. This is what you get until you choose another.
- **Ruled**: thin black lines around everything, and no colored fills, so it prints and photocopies well.
- **Accent**: like Ruled, with the headings filled with your accent color. Without an accent color they're dark blue.
- **Soft**: light gray headings, and no vertical lines between the columns.

Purchase orders, change orders and call sheets have no Current design, so they use Ruled until you choose another.

Ruled, Accent and Soft share the same arrangement: your logo and address at the top left, the document's name and [number](#numbers) at the top right, boxes for the client and the venue, strips for the dates, status and payment terms, then everything in one table with the totals under it. All the options for generating a document work in every layout. In these layouts:

- a delivery note has columns for asset tags and notes, boxes to tick each line **Out** and back **In**, its total number of items and total weight, and lines to sign for receiving and returning it. Turn the columns off with **Individual Items in Equipment List**, **Equipment Comments** and **Equipment Checkboxes** while generating it.
- the logo is always at the top left, so **Logo position** only changes your cover and summary pages.
- **Terms** shows your business's number of days to pay. It's left out for a project with a payment due date of its own.
- staff are listed in date order, without who supplies them.

### The rest of the page

- **Page size**: **A4** or **US Letter**.
- **Dates** and **Times**: how they're written, such as "31 Jan 2030" or "Jan 31, 2030", and 12 or 24 hour times. "As the business's region writes them" follows the business's [region](./business-settings#basic-settings), and for times its choice of 12-hour or 24-hour clock; changing the region also moves documents still using the old region's formats onto the new one's.
- **Logo position** (left, centre or right) and **Logo size** (small, medium or large). The logo is set in [Branding](./business-settings#branding).
- **Accent colour**: used for the heading bands and the rule under the title. Untick it for none.
- **Running header and footer**: the text at the **Top left of each page** (your business's name if left empty) and **Bottom right of each page**, and whether to **Show the page header and footer on the first page too**. They're on every other page, and a cover page never has them. The top right of each page has the client, the project and the document's number and revision, so a page that gets separated can be put back.
- **Cover page**: what a cover page **Shows** ("The project, who it is for, then my text", or "Only my logo and my text") and how its **Text is** aligned. Each document's own cover page text is on its tab.

### Names on quotes and invoices {#names}

- **Show crew names on client documents**: prints the names of the [crew](../projects/crew#client-documents) you charge for under their lines. It's off to begin with. You can choose differently for one person on the project's Crew tab.
- **Show supplier names on client documents**: prints who supplies your subrental and sales lines, as headings over them. It's off to begin with, which keeps your suppliers to yourself. It used to be on, so if your business had already saved any document settings by then it still is until you untick it.

Either can be changed for one document when you generate it. Who supplies staff is never printed for the client. Delivery notes aren't affected: they print suppliers but not crew names.

## Invoice, Quote and Delivery note

Each document's tab has:

- **Called**: what the document is called, such as "Estimate" instead of "Quotation", or "Manifest" instead of "Delivery Note". The name is used on the PDF and on the buttons that create it.
- **Number prefix**: what's printed before the document's [number](#numbers), such as "INV-". It can be empty, and up to 20 characters.
- **Reference**: your own pattern to print as its reference. `{prefix}` and `{number}` are the document's own, `{project}` is the project's number and `{version}` counts up each time the document is generated, so `{prefix}{number}-{version}` gives "INV-1042-2". Leave it empty to print the version in the Current layout, and only the document's number in the others.
- **Signature line**: a line to sign and date at the end, with the label you give it, such as "Accepted by". Leave it empty for none. A quote also has lines for the signer's printed name and title.
- **Parties printed at the top**: which of **Bill to**, **Ship to** and **Carrier** are named at the top. See [below](#parties) for what each prints.
- **Opening text**: printed at the start of the document.
- **Footer**: printed at the end. On quotes and invoices it's printed when payment terms are ticked while generating the document. The preview shows the quote and invoice footers as they were last saved.
- **Cover page text**: printed on the cover page, when one is ticked while generating the document.

### Parties printed at the top {#parties}

What each box prints depends on the project, so ticking one can make no difference:

- **Bill to**: the project's client.
- **Ship to**: the project's ship-to client, or its venue if the project delivers there. If it has neither, the client is printed in its place. The client is never printed twice, so if **Bill to** is ticked as well, **Ship to** adds nothing.
- **Carrier**: the project's carrier. Nothing is printed if it has none.

The project's venue is printed separately, whatever is ticked here. On quotes, invoices and delivery notes, turn it on or off with **Venue** when you generate the document. In the Ruled, Accent and Soft layouts it has a box beside the parties, headed "Deliver To" on a delivery note without a ship-to. A change order always prints it.

### Change order and Call sheet {#change-order-and-call-sheet}

These have the same settings, apart from:

- **Change order**: has **Terms**, printed at the end, in place of the footer. It always has a line to sign, "Approved by" unless you give it another label, and no cover page.
- **Call sheet**: has no number, so no prefix or reference, and no parties to choose or cover page.

### Start muted {#start-muted}

The **Quote** tab also has **New crew and finance lines start muted**. Tick it to keep new lines off quotes and invoices, and out of their totals, until someone [unmutes them](../projects/finance#muted). You can still choose for each line as you add it.

### Mail payments to {#mail-payments-to}

The **Invoice** tab also has **Mail payments to**: which of your addresses invoices print under the totals, headed "Mail payments to". Choose **Main address**, another of your addresses, or **Don't say where to mail payments**. Add addresses in the [business profile](./business-settings#basic-settings).

### Formatting the text

The opening text, footers and cover page text are written in Markdown. Click **Formatting help** beside a box for a reminder:

- `# Heading`, `## Smaller heading` and so on down to `###### Smallest heading`. A heading is never left at the bottom of a page without the text under it.
- `**bold**`, `*italic*` and `[a link](https://example.com)`
- `- list item` or `1. numbered item`. A numbered list starts from the number you give its first item. Start a line with three spaces to put it inside the item above, as a list within a list or more text.
- `> a quote`
- `---` for a line, and `===` to start a new page
- an empty line between paragraphs. A new line in a paragraph is a new line on the page.
- a run of underscores, such as `Signed: ________`, is a blank to fill in

For a table, write a line for each row with `|` between its cells, and a line of dashes under the headings:

```
| Item        | Qty | Notes |
|:------------|:---:|------:|
| Radio       |  4  |       |
|             |     |       |
```

The more dashes a column has in that line, the wider it is. The colons set which side each column's text is on: `:--` for left, `:-:` for center and `--:` for right. Leave cells empty for a form to fill in by hand, and leave every heading empty for a table without a heading row. A row is never split over two pages, and the headings are repeated at the top of each page the table runs onto.

These are replaced with the project's details, anywhere in the text: `{project}`, `{client}`, `{business}`, `{manager}`, `{managerEmail}`, `{document}`, `{date}`, `{number}` (the project's number), `{documentNumber}` and `{reference}`.

### Pages after the first {#continuation}

When a document runs onto more pages, each later page starts with a line saying what it carries on: the document's number and revision with "(continued)", the project, the client and the date. The headings of its columns are printed again above the lines on each page. Lines to sign stay on the same page as the totals or the text they sign for.

## Purchase orders {#purchase-orders}

The **Purchase orders** tab has:

- **Number prefixes** for each type of purchase order: "LPO-" for labor, "SPO-" for subrentals, "SVPO-" for services and "PO-" for goods to start with. Changing one affects purchase orders made from then on.
- **Terms and instructions**: printed at the end of every purchase order, such as where to send invoices. It can be [formatted](#formatting-the-text) like the other text.
- **Signature lines**: the labels of a line for your business and one for the vendor to sign and date. Leave one empty to leave it out.
- **Track vendor paperwork**: see below.
- **Vendor bills**: how the bills vendors send you are [checked](#vendor-bill-settings).

### Vendor paperwork {#vendor-paperwork}

Tick **Track vendor paperwork** to keep W-9s, certificates of insurance and contracts on each [vendor's page](./vendors#paperwork). It's off to start with. Turning it off again hides the paperwork, but doesn't delete it.

Under **Required from every vendor**, choose any that a vendor should always have given you. Purchase orders for a vendor without one show a warning, but can still be issued. None are required to start with.

### Vendor bills {#vendor-bill-settings}

- **Point out a bill that is more than what was received by over**: an amount, a percentage or both. If you enter both, whichever comes to more is allowed. Empty to start with, so [any difference](./vendor-bills#match) is pointed out.
- **Approve bills that match automatically**: a submitted bill is approved if all of it is for purchase orders and nothing about it is pointed out.
- **Bills can't be approved by who entered them**: nor by whoever last changed their amounts or lines. Leave this off if only one person looks after bills.
- **Don't allow payments to vendors with missing paperwork**: recording a payment is refused until everything required is in and hasn't expired. It only matters while you track vendor paperwork.
- **Close finished purchase orders automatically**: when everything on one has been received, billed and paid. Voiding a payment later doesn't open it again.

### Budgets, reminders and accounting {#purchasing-reports}

- **Flag a project's costs once they are over plan by more than**: how far its actual cost can be over what was planned before [Budget vs actual](./reports#budget-vs-actual) flags it. 10% to start with.
- **Remind people of draft purchase orders after**: how many days until a draft purchase order counts as old, on the dashboard and in the list. 7 to start with.
- **Account codes**: the code your accounting software has for each kind of money, such as labor cost or equipment revenue. The [accounting export](./reports#accounting-export) puts them on its rows. They're all empty to start with.

These are all off to start with.

### Emails {#purchase-order-emails}

The subject and message of the email that [sends a purchase order](./purchase-orders#sending), and of the one that sends a request for a quote. Whoever sends it can still change them. Empty a box to go back to the usual wording.

These are replaced with the purchase order's details:

| Placeholder | Replaced with |
|---|---|
| `{number}` or `{documentNumber}` | Its number, such as "LPO-1042 R2" |
| `{document}` | "Labor Purchase Order", "Request for Quote" and so on |
| `{vendor}` | Who it's for |
| `{contact}` | Their contact, or who it's for if there isn't one |
| `{project}` | The project's name |
| `{total}` | The total, with sales tax and shipping |
| `{requiredBy}` | The date it's required by |
| `{date}` | Today's date |
| `{business}` | Your business's name |
| `{sender}` | Whoever is sending it |
| `{manager}`, `{managerEmail}` | The account manager |

A line is left out if everything in it that would be replaced is empty. For example, `Project: {project}` isn't sent for a purchase order without a project.

**Let vendors confirm purchase orders from the email** adds a link to a page where the vendor can [confirm it or ask for a change](./purchase-orders#vendor-confirmation) without logging in. It's off to start with. Turning it off again stops every link you've sent; turning it back on makes those that haven't expired work again.

## Document numbers {#numbers}

Each quote, invoice, delivery note and change order you generate gets a number, and each [purchase order](./purchase-orders) gets one when you create it. Your business has one count for all of them, so if a quote is Q-1042 the next new document, of any kind, is 1043.

- Generating the same kind of document again for a project keeps its number and adds a revision: "Q-1042", then "Q-1042 R2". For a quote you can also [make the same revision again or start a new number](../projects/documents#revisions).
- Call sheets aren't numbered.
- The number is printed after the **Number prefix** on the document's tab: "Q-", "INV-", "DN-" and "CO-" to start with. Changing a prefix affects documents you generate from then on.
- Previews and draft printouts don't use up a number. Neither do documents generated while your business has no file storage, as no copy is kept.
- The Ruled, Accent and Soft layouts print the number at the top. In the Current layout, add it with `{prefix}{number}` in the **Reference**.
- The number is shown beside each document on the project's [Documents tab](../projects/documents). Documents from before there were numbers don't have one.

## Wording {#wording}

Any of the words printed on the documents can be changed, such as "Our Reference", "Equipment", "Grand Total", the payment stamps ("Paid", "Part Paid", "Overdue" and so on) and "Mail payments to". Leave a box empty to keep the word as it is. "Estimate" and the note about lines marked Estimate are for [crew whose time is an estimate](../projects/crew#client-documents), on quotes and change orders only. `Revision {revision} - supersedes Revision {previous} dated {date}` is the line a [revised quote](../projects/documents#revisions) can print; the parts in braces are filled in. `Price effect of the new dates: {amount} (included in the lines below)` is for [change orders](../projects/documents#change-orders) when the project's dates have changed.

### Subrentals {#subrentals}

**Subrental Items** is the heading for equipment you hire in from another company for a project. If you give it your own wording, such as "Cross Hire", AnthroRMS uses that in place of "Subrental" everywhere: on documents, on a project's [Finance tab](../projects/finance#adding-costs) and in [reports](./reports).

## Default options when generating

When you generate a document from a project, you choose options such as whether it has a cover page. To start with the same options every time, set them while generating one and click **Save these options as my default**, or, with permission to edit the business settings, **Save these options as the default for everyone**. That includes the sections an invoice can print about [the project's other invoices](../projects/documents#invoice-sections). Defaults are kept separately for quotes, invoices and delivery notes, and your own defaults go on top of the business's. **Go back to the business's defaults** clears yours. See [Project finance](../projects/finance).
