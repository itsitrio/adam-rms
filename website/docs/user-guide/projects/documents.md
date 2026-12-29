---
sidebar_position: 5
title: Quotes, Invoices and Files
---

# Quotes, Invoices and Files

The **Documents** tab holds the documents you send the client (quotes, change orders, invoices and delivery notes), call sheets for the crew, and your team's own notes and files. Which parts you see depends on the project's type and on whether your installation stores files.

![The Documents tab, with the Notes and File Attachments cards on the left and the Invoices, Quotes and Delivery Notes cards on the right, each with a Create button](/img/screenshots/project-files-notes.png)

Your business can rename the documents (for example "Quotation" or "Estimate" instead of "Quote") under [generated documents](../business/business-settings); the buttons use your names.

To find a document without knowing its project, type its number into the **Search** box at the top of any page, or use the [Documents](../business/documents) page.

## Creating a quote, invoice or delivery note

1. Click **Create Quote**, **Create Invoice** or **Create Delivery Note**.
2. Tick what the document should show. On a wide screen a preview beside the options updates as you change them.
3. Click **Generate PDF** to create the document and keep a copy on the project, or **Draft Printout** to open it without keeping it.

Every PDF you generate is kept in its card on the tab, newest first, so you can see what the client was sent and when. Each has its [number](../business/document-settings#numbers), such as "Q-1042": generating it again keeps the number and adds a revision, "Q-1042 R2". A draft printout has no number. Kept documents count towards your business's file storage.

For a quote, [**Number**](#revisions) chooses whether it's a new revision. An invoice is for everything on the project, unless you open its choices to make a [partial, deposit or final invoice](#invoices).

### The options

The options are in groups: **Header & contact details**, **Equipment list**, **Prices & totals**, **Subrentals, sales & staff** and **Footer & invoice extras**. Click a group's heading to fold it away while you work on another; folded options still apply. Groups that have nothing for the kind of document you're making aren't shown.

Documents follow the project's [type](../business/business-settings#project-types): what the type doesn't include isn't offered here and is never printed. A type without sales has no sales section, one without a client has no bill-to, and one without delivery has no ship-to or carrier. A quote or invoice needs a type with finance, a delivery note needs one with delivery and something to deliver, and a call sheet needs one with crew.

- **Cover Page**, **Business Logo**.
- **Client details** and **Our details**: which of the **Address**, **Email**, **Phone** and **Website** to print for the client (and the ship-to and carrier) and for your business.
- **Our address on this document**: shown when your business has more than one address. It starts at the project's address and only changes this document.
- **Project Manager**, **Venue**, **Total Mass**, **Total Value**, **Invoice Notes** (the project's invoice notes, set on the [Finance tab](./finance#invoice-and-delivery-notes)).
- **Include Sub-Projects, with a Summary Page**: see [Quoting sub-projects together](#quoting-sub-projects-together).
- The equipment: **Equipment List**, **Individual Items in Equipment List** (each asset rather than one line per type), **Flags & Blocks in Equipment List**, **Equipment Checkboxes** (boxes to tick when picking or checking), **Equipment Comments**, **Equipment Masses**, **Published Line Item Names** and **Merge Lines with the Same Published Name** (see [below](#published-line-item-names)).
- The money (quotes and invoices only): **Financial Totals**, **Prices**, **Discounts** (what each line of equipment, subrental, sale or staff comes to after its discount, in a column that is left out if nothing on the document has a discount), **Rate Breakdown** (how each line's price was worked out from the day and week rates), **Subrentals**, **Sales**, **Staff**.
- **Don't identify them as subrentals** (under **Subrentals**): for when the client shouldn't know that something was hired in. The lines are listed under **Other Items** without who supplies them, and what they come to is in the **Equipment** rows of the totals instead of a row of their own, so nothing on the document says "subrental". To leave the lines off altogether, untick **Subrentals** instead: they're still in the totals unless this is ticked too, which puts them with the equipment.
- **Group Identical Crew** (quotes and invoices only): prints crew with the same role, time and rate as one line with how many there are. See [crew on the quote and invoice](./crew#client-documents).
- **Crew names** and **Supplier names** (quotes and invoices only): **Show all** or **Hide all** for this document alone, whatever is set elsewhere. Otherwise crew names are as set for each person, and suppliers follow your business's [document settings](../business/document-settings#names). These two aren't kept when you save your options as a default.
- **Footer Text**: your business's terms for that kind of document, set in [business settings](../business/business-settings).
- For delivery notes only, **Prepared by**: the name of whoever generates it. Untick it to leave the name off. It's offered in every [layout](../business/document-settings#document-layout) but Current, which doesn't print it. If your business has [changed the words](../business/document-settings#wording), the option has them too.
- For quotes only, **Revision Note**: a new revision prints a line such as "Revision 2 - supersedes Revision 1 dated Jan 5, 2030". Your business can [change the words](../business/document-settings#wording).
- For quotes only, **Show Payments Received**: lists the payments you've already received under the subtotal, as an invoice does, and prints what's left to pay. You need the **Projects - Project Payments: View** permission to use it. It starts unticked, so a quote's grand total is for everything it quotes and payments aren't mentioned. It needs **Financial Totals** ticked too.
- For invoices only:
  - **Invoice & Payment Due Dates**: prints when the invoice was issued and when it's due.
  - **Project Account Summary**, **Previously Invoiced**, **Lines of Previous Invoices** and **Not Yet Invoiced**: see [what an invoice prints about the others](#invoice-sections).
  - **Payment Status Stamp**: marks the invoice Paid, Part Paid, Overdue, No Balance Due or In Credit, from the payments received.
  - **Lock in the due date when generating the PDF**: keeps the invoice's issue date and due date on the project, so later changes to the project's dates or your payment terms don't move them. Needs the **Projects: Edit - Payment Collection** permission. It applies when you click Generate PDF, not to a draft. Once locked, it shows **Due date locked in** with the date; unlock it from the [Finance tab](./finance#payment-collection).

A delivery note never shows prices, and prints the project's delivery notes.

How the document looks is your business's [document layout](../business/document-settings#document-layout).

Your choices start from your business's defaults for that kind of document. Click **Save these options as my default** to start from your own choices next time, or **Go back to the business's defaults** to undo that. With the **Business - Business Settings: Edit** permission you can **Save these options as the default for everyone**.

## Quote revisions {#revisions}

AnthroRMS keeps what each quote said (its lines, totals, dates and options), not just the PDF. The **Quotes** card lists every revision with its total, who made it and its PDF.

When a project already has a quote, choose its **Number** when you create the next one:

- **New revision**: "Q-1042 R2", then R3. This is chosen for you when something has changed since the last one.
- **Same revision again**: a new PDF of the last revision, for example to show different options. It's only possible while the project's lines and dates are the same as when it was made, and the revision hasn't been accepted. The earlier PDF stays in the list, marked **Earlier copy**.
- **New number**: a separate quote, such as an alternative.

Click **What changed** beside a revision to see the lines added, removed and changed since the one before, and the difference in total. You can choose any two revisions there, or compare one with the project as it is now.

You need the **Projects - Quotes: View** permission to see a project's quotes and change orders, open their PDFs and compare them. It doesn't show you invoices or payments. Without it you can still create a quote, but not see the ones that are kept, and no totals are printed on yours.

Quotes made before AnthroRMS kept what they said are listed too, without a total or a comparison.

### When the client accepts {#accepted}

Click **Mark as accepted** and enter the date, who agreed to it, and a note if you like. You need the **Projects - Quotes: Edit - Accept** permission, which is also for marking [change orders](#change-orders) as sent, accepted or declined. **Take back acceptance** undoes it.

The accepted quote is your **contract** with the client. If you accept more than one, the one you marked last is in force.

## Change orders {#change-orders}

Once a quote is accepted, you can send the client later changes as a change order instead of another whole quote. It lists only what's different: lines added, lines removed and lines changed, with the price before and after, then the previous contract total, the net change and the revised contract total, and a line to sign.

If the project's dates have changed, **Dates changed** comes first, with each date before and after. Under it is what the new dates do to the price of the equipment that was already on the project. That amount is for information: it's already in the prices of the lines below it, so it isn't added again. Equipment with a price of its own, and projects whose length of hire was typed in, don't go by the dates. You can send a change order for new dates alone, even if the price stays the same.

The top of the **Quotes** card shows the contract so far, such as "Q-18 R2 accepted ($4,200.00) → CO-21 accepted (+$450.00)", and the **Current contract total**. When the project has changed since, it shows **Unissued changes** with the difference.

1. Click **What changed** to check the changes, then **Create change order**.
2. Click **Generate PDF**. The change order gets a number of its own, such as "CO-21", and starts as a **Draft**.
3. When you send it to the client, click **Mark as sent**.
4. When they answer, click **Mark as accepted** or **Mark as declined**. Accepting it adds it to the contract, and the next change order starts from there.

If the project changes again before the client answers, click **Revise CO-21** to make "CO-21 R2" with everything that has changed. The changes on a declined change order are still on the project, so they're shown as unissued until you undo them or issue them again.

Good to know:

- Swapping one asset for another of the same type at the same price, or one crew member for another in the same role, isn't a change to the client, so it isn't listed.
- Lines [hidden from quotes](#hiding-lines-from-quotes-and-invoices) aren't named. If they change the total, it's printed as "Other adjustments".
- [Muted lines](./finance#muted) aren't part of the contract. Muting a line the client accepted removes it, and unmuting a new one adds it.
- Payments received don't affect the contract.
- To take back an acceptance, first take back any change orders accepted after it.
- Change orders need your installation to store files, and an accepted quote that was made since AnthroRMS started keeping what quotes said.

## Invoices {#invoices}

Most projects need one invoice: click **Create Invoice**, then **Generate PDF**, and it's for everything on the project. If the project changes before you send it, generate it again and it becomes "INV-12 R2".

When you've sent it to the client, click **Mark as sent** on the **Invoices** card. From then on it isn't revised: if the project changes, the next invoice is a new one for the difference. If nothing has changed, generating it again prints the same invoice.

### Partial, deposit and final invoices {#partial-invoices}

To invoice in stages, click **Partial, deposit or final invoice** at the top of the options and choose **What to invoice**. You can make as many as you like, in any order.

- **Everything not yet invoiced**: whatever earlier invoices haven't billed.
- **Chosen lines**: tick the lines to bill. Each shows its total, what's been invoiced and what's left. Bill all that's left, a **Quantity**, or an **Amount**.
- **A percentage of what's left** or **A fixed amount of what's left**: spread over every line in proportion, so the lines always add up to exactly that amount.
- **Deposit**: an amount, or a percentage of the project's total, that isn't for any particular lines. See [Deposits](#deposits).
- **Final**: everything that's left, less all the deposits and credit the project has.

**Due** is when the invoice is due. Leave it blank to use your business's payment terms. **Number** lets you revise an earlier draft or print an invoice again instead of making a new one.

Nothing can be invoiced twice. If a line's price goes up, or lines are added, the difference is left to invoice. If a line gets cheaper or is removed after it was invoiced, the next invoice takes the difference off. That way the invoices always add up to the project's total.

### Deposits {#deposits}

A deposit isn't income from particular lines: it's money held toward the project. Once it's [paid](./finance#recording-a-payment), it's credit for the invoices after it, starting with the earliest.

When you make a later invoice, **Deposit credit available** shows how much there is. AnthroRMS applies as much as the invoice needs. Type a different amount to apply less, or tick **Keep all deposits and credit for the final invoice**. A final invoice always uses all the credit that's left, up to what it comes to. Credit applied is printed on the invoice and reduces its balance due.

Payments that aren't for a particular invoice are credit too. An invoice prints the credit there was when it was made.

### What an invoice prints about the others {#invoice-sections}

These are for the client's information, and don't change what the invoice is for:

- **Project Account Summary**: the project's total (the contract total, if the client [accepted a quote](#accepted)), what's been invoiced to date, this invoice, what isn't invoiced yet, deposits, payments and the balance due.
- **Previously Invoiced**: the number, date and amount of each earlier invoice. **Lines of Previous Invoices** adds what each one billed.
- **Not Yet Invoiced**: the lines still to come and their amounts, marked as not part of this invoice.

They're ticked for you when you make a partial, deposit or final invoice, and unticked for an ordinary one. Save your options as a default to change that. You can [change their headings](../business/document-settings#wording).

### The Invoices card

The top of the **Invoices** card shows the project's total, what's been invoiced and what hasn't, the payments received, the credit available and what's outstanding. Each invoice has its kind, total, what's been paid, its balance and due date, its PDF, and its status:

- **Draft**: not sent yet, so it can be revised.
- **Sent**: with the client. An invoice changes to **Part paid** and **Paid** by itself as payments and credit cover it.
- **Void**: canceled.

You can also:

- **What it billed**: see its lines.
- **Record payment**: add a payment for that invoice.
- **Mark as sent** or **Mark as draft**.
- **Void**: cancel an invoice, giving a reason. What it billed can be invoiced again, and any payments for it become credit on the project. It stays in the list, and can't be brought back.

Seeing amounts needs the **Projects - Project Payments: View** permission. Choosing what an invoice bills, marking one as sent and recording payments need **Create** as well, and voiding one needs **Delete**. Anyone who can open the project can make its first invoice for everything.

### Invoices from before {#untracked-invoices}

Invoices made before AnthroRMS kept what they bill are marked **Not tracked**. They count as having billed nothing, and a note on the card says so. The next ordinary invoice replaces the latest of them, as "INV-9 R2", for the whole project. To make a partial, deposit or final invoice instead, you're asked to confirm that the old ones are left out. If one of them is still good and you don't want to replace it, don't invoice its lines again.

Those from before documents had numbers can be [imported and filled in](#imported), so that they count.

### Good to know

- With **Include Sub-Projects** ticked, an invoice bills the sub-projects' lines too, and they can't be billed again from the sub-project.
- Lines [hidden from invoices](#hiding-lines-from-quotes-and-invoices) but still charged for are printed together as "Other Items" on partial invoices.
- Partial invoices need your installation to store files. A draft printout isn't kept and bills nothing.

## Old documents that were imported {#imported}

Quotes, invoices and delivery notes made before documents had numbers are only PDFs. The people who run your server can import them for your business, which gives each one a record. They stay on their projects, marked **Imported** for good, and **Not locked** until you've checked them.

An imported document that isn't locked counts nowhere: not in what's been invoiced or is owed, the contract, or any report.

### Fill in what it says

Click **Edit** under it, on the **Documents** tab or the [Documents page](../business/documents#imported), and enter what the PDF says. You can leave things blank and come back.

- **Quotes and invoices**: the date, total and status
- **Invoices**: when it's due, whether it's **Full**, **Partial**, **Deposit** or **Final**, and how much of the total it billed. **Paid** and **Part paid** follow from the project's payments once it's locked
- **Quotes**: when the client accepted it and who agreed, and which other PDFs were revisions of the same quote. Those then share a number, with revisions in the order of their dates. If they have no numbers they're grouped the same way, as "R2" and so on
- **Delivery notes**: the date

**Fill from the project as it is now** copies the project's lines and total. The project may have changed since the PDF was made, so check them against it before you save. With its lines, a quote can be compared with later revisions, and either can be found by what's on it. The total is then always that of the lines: **Remove the lines** lets you type a different one.

### Confirm and lock

When it's right, click **Confirm and lock**. A quote needs a total and status first, and an invoice a total, status, kind and amount billed. It can't be edited after that, and counts as one made here does:

- An invoice changes the project's invoiced and outstanding figures and is in your reports, and later invoices bill only what's left. What it billed is spread over the project's lines, and anything more is an extra line
- A quote the client accepted becomes the project's contract, unless another was accepted later

You can't unlock one yourself. If it was wrong, ask the people who run your server, or delete it.

### Delete one {#delete-imported}

If you'd rather make an old invoice again in AnthroRMS, or don't want the record, click **Delete** under it, on the **Documents** tab or the [Documents page](../business/documents#imported). You can delete imported quotes and delivery notes the same way.

- It's no longer listed or searched for, and counts nowhere. If it was a locked invoice, it leaves your reports and the project's invoiced amount, and what it billed can be invoiced again
- Its PDF stays on the project as a plain file, and isn't brought back if your server's documents are imported again. Its number isn't used again
- An invoice with payments recorded for it can't be deleted. Move them to another invoice or to the project as a whole first, or delete them, on the [Finance tab](./finance)
- A quote can't be deleted while an accepted change order is based on it

It can't be undone in the app. Documents made in AnthroRMS can't be deleted: void an invoice instead.

### Who can do this

Quotes and invoices need the **Projects - Project Payments: View** and **Create** permissions, and marking an invoice as void needs **Delete**. Quotes also need **Projects - Quotes: View** and **Edit - Accept**. Delivery notes only need permission to view projects. Deleting an imported document of any type needs **Projects - Project Payments: Delete**, and for a quote **Projects - Quotes: View** too.

## Call sheets {#call-sheets}

A call sheet tells the crew where to be and when. Click **Create Call Sheet** on the **Documents** tab, or **Call Sheet** on the [Crew tab](./crew). It has the project's name, client, venue and dates, key contacts, and a table for each day with everyone's call time, role, name and comment, in the order they start. It never shows prices.

- **Days**: which days to print. Someone who works past midnight is on their first day; someone booked for longer than 24 hours is on every day they work. Crew without a start time are listed under "Time to be confirmed".
- **Vacancies, as Open**: lists crew rows with nobody in them. [Vacancies you've advertised](./crew-vacancies) have no times, so they aren't listed. Muted crew are listed, as they're still working.
- **Phone numbers**: prints the numbers crew gave when they applied for a role on this project. AnthroRMS doesn't keep a phone number for anyone else.
- **Notes**: such as parking and what to bring. They're kept for the project's next call sheet. Changing them needs the **Projects - Project Crew: Edit** permission.

You need the **Projects - Project Crew: View** permission to make or open call sheets. They have no document number. To send one, download it and attach it to an email from [Email Crew](./crew#emailing-the-crew).

## Quote Layout

By default a quote lists the equipment under its asset categories, then the subrentals, sales and staff. The **Quote Layout** tab lets you use your own headings instead, such as Lighting, Audio and Video, and put any line under any of them: equipment, subrentals, sales, labor and note lines. The layout is used on quotes, invoices and delivery notes. You need the **Projects - Project Assets: Edit - Quote Sections and Lines** permission to change it.

![The Quote Layout tab with two headings, Lighting and Sound and radio mics, each with its total and the lines printed under it. Every line has a kind, a quantity, a price and a Move to menu](/img/screenshots/project-quote-layout.png)

The tab shows every line of the project's documents in the order they're printed, one row for each printed line. Lines under a heading are in it; the rest are under **Unplaced**, in the groups they're printed in after the headings.

- Click **+ Heading** to add a heading. Drag headings by the dots, or use the arrows, to reorder them. Use the pencil to rename one and the bin to delete it: its lines are unplaced, not deleted. A heading with nothing under it isn't printed.
- **To place a line**, drag it by the dots, or click **Move to…** on its row and choose a heading, or **Unplaced** to take it out of one. **Move to…** also has **Up**, **Down** and **To the top** to change the order of the lines under a heading.
- **To move several lines**, tick them, then click **Move to…** in the bar above the lines.
- **To put some of a line's units under another heading**, click **Move to…**, then **Split…**. For example, 6 of 10 microphones can be under Audio and 4 under Video.
- You can also place equipment from the **Assets List**: select it and click **Place in quote section** (the layers button).
- Use the filter box to find a line by name, and click a group under **Unplaced** to close it.
- Click **+ Note Line** to add a line that isn't on the project any other way, such as transport. A note line can have a quantity and a price; its price is added to the project's equipment total. Leave the price empty for a plain note.

### Editing lines on the board {#edit-lines}

Click the pencil on a line to change it without leaving the tab. You only see the controls you have the permission for.

| Line | What you can change |
| --- | --- |
| Equipment | Its **Discount**, a **Set price each** in place of the normal rates (leave it empty to go back to them), whether to charge for it, whether to show it on quotes and invoices, and, if the asset has a [published name](#published-line-item-names), which name to print |
| Subrentals and sales | Their **Printed name** and [**Discount**](./finance#line-discounts) |
| Note lines | Their **Printed name**, **Quantity** and **Price each** |
| Labor | Nothing here: the arrow button opens the tab the line comes from, Crew or Finance |

These are the same settings as on the Assets List and the Finance tab, so a change in one place shows in the others. A change to a row applies to every asset in it. If its assets differ, the box says **Mixed**, and they keep what each has unless you enter something. If some of an asset's units are under another heading, they change too.

**Use published names for every asset**, above the lines, does it for the whole project.

Under a line's name is what is set for it, such as "10% off" or "Not charged for". The price is what's charged after any discount.

### Moving a line and what is charged

Moving a line only changes where it's printed, never what is charged. A subrental under Lighting is in that heading's total on the document, and still counts as a subrental in the project's totals and reports. The **Subrentals**, **Sales** and **Staff** options for each document still decide whether those lines are printed at all, wherever they are.

Lines marked **Hidden** aren't printed: equipment that is [hidden from quotes](#hiding-lines-from-quotes-and-invoices), and crew and finance lines that are [muted](./finance#muted). You can place them ready for when they are shown again. If you can't see what crew are charged at, their lines aren't listed.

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

The **Purchase orders** card lists the [purchase orders](../business/purchase-orders) for the project, with their statuses and totals. **New PO** starts another one for it, and **From project lines** [makes them](../business/purchase-orders#from-lines) from its crew and finance lines. You need permission to view purchase orders to see the card, and it's only on project types that use purchasing.
