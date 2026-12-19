---
sidebar_position: 39
title: Document settings
help_for: [instances/configuration/invoices.php]
---

# Document settings

**Settings > Documents**, in the **Money & documents** group of the settings menu, controls how your quotes, invoices and delivery notes look and what they say. Anyone who can view the business settings can open it; saving needs permission to edit the business settings.

The settings are on five tabs:

- **Look & layout**: what every document shares
- **Invoice**, **Quote** and **Delivery note**: what each one says
- **Wording**: the words printed on all of them

One **Save** at the bottom saves every tab.

## Previewing

**Preview**, next to **Save**, shows one of your projects' documents with the settings as they are on the page, saved or not. It sits beside the settings on a wide screen, and over the page on a smaller one. Choose **Quote**, **Invoice** or **Delivery note** at its top, and tick **Cover page** to include one. The preview appears once the business has a project.

## Look & layout

- **Page size**: **A4** or **US Letter**.
- **Dates** and **Times**: how they're written, such as "31 Jan 2030" or "Jan 31, 2030", and 12 or 24 hour times. "As the business's region writes them" follows the business's [region](./business-settings#basic-settings); changing the region also moves documents still using the old region's formats onto the new one's.
- **Logo position** (left, centre or right) and **Logo size** (small, medium or large). The logo is set in [Branding](./business-settings#branding).
- **Accent colour**: used for the heading bands and the rule under the title. Untick it for none.
- **Running header and footer**: the text at the **Top left of each page** (your business's name if left empty) and **Bottom right of each page**, and whether to **Show the page header and footer on the first page too**.
- **Cover page**: what a cover page **Shows** ("The project, who it is for, then my text", or "Only my logo and my text") and how its **Text is** aligned. Each document's own cover page text is on its tab.

## Invoice, Quote and Delivery note

Each document's tab has:

- **Called**: what the document is called, such as "Estimate" instead of "Quotation", or "Manifest" instead of "Delivery Note". The name is used on the PDF and on the buttons that create it.
- **Reference**: what's printed as its reference. `{project}` is the project's number and `{version}` counts up each time the document is generated, so `INV-{project}-{version}` gives "INV-1042-2".
- **Signature line**: a line to sign and date at the end, with the label you give it, such as "Accepted by". Leave it empty for none.
- **Parties printed at the top**: which of **Bill to**, **Ship to** and **Carrier** are named at the top left. A project's client is who is billed; a project can also have a ship-to client and a carrier. If a project has no ship-to, the client is printed in its place.
- **Opening text**: printed at the start of the document.
- **Footer**: printed at the end. On quotes and invoices it's printed when payment terms are ticked while generating the document. The preview shows the quote and invoice footers as they were last saved.
- **Cover page text**: printed on the cover page, when one is ticked while generating the document.

### Mail payments to {#mail-payments-to}

The **Invoice** tab also has **Mail payments to**: which of your addresses invoices print under the totals, headed "Mail payments to". Choose **Main address**, another of your addresses, or **Don't say where to mail payments**. Add addresses in the [business profile](./business-settings#basic-settings).

### Formatting the text

The opening text, footers and cover page text can be formatted. Click **Formatting help** beside a box to see how:

- `# Heading` and `## Smaller heading`
- `**bold**` and `*italic*`
- `- list item`
- `---` for a line, and `===` to start a new page
- an empty line between paragraphs

These are replaced with the project's details: `{project}`, `{client}`, `{business}`, `{manager}`, `{managerEmail}`, `{document}`, `{date}`, `{number}` and `{reference}`.

## Wording

Any of the words printed on the documents can be changed, such as "Our Reference", "Equipment", "Grand Total", the payment stamps ("Paid", "Part Paid", "Overdue" and so on) and "Mail payments to". Leave a box empty to keep the word as it is.

## Default options when generating

When you generate a document from a project, you choose options such as whether it has a cover page. To start with the same options every time, set them while generating one and click **Save these options as my default**, or, with permission to edit the business settings, **Save these options as the default for everyone**. Defaults are kept separately for quotes, invoices and delivery notes, and your own defaults go on top of the business's. **Go back to the business's defaults** clears yours. See [Project finance](../projects/finance).
