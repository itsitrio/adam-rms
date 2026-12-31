---
sidebar_position: 10
title: Quote Builder (Beta)
help_for: [project/builder.php, project/builderPrint.php]
---

The Quote Builder is a new way to work on a project's quote, with its equipment, crew and layout on one screen. It is in **beta**: it is still being built, and you only see it if your business has turned it on (see [Beta features](../business/business-settings#beta-features)).

It works on the same project as the classic tabs. Nothing is copied or converted, and you can switch between the two at any time.

:::note
You can build a whole quote here: add equipment and crew, lay it out, price it and print it. Subrentals and sales are still added on the [Finance](./finance) tab, and then you can lay them out and price them here. To add a whole asset group at once, switch back to classic.
:::

## Turn it on and off

If your business offers it to you, a card on the project page invites you to try it. Click **Try the beta** to open the project in the Quote Builder, or **Not now** to hide the card.

You can also turn it on and off at any time with **Quote Builder** in the account menu at the top right. Your choice applies to all your projects in this business, and only to you.

While it is on, each project has a **Quote Builder** tab in place of **Add Assets**, **Assets List**, **Quote Layout** and **Crew**. The other tabs, such as **Documents**, **Finance** and **Asset Dispatch**, are the same as before.

To go back, click **Switch back to classic** at the top of the Quote Builder. The classic tabs return straight away.

If your server has a feedback address, **Send feedback** beside that button opens it.

## Quote

**Quote** lists everything on the project's quote, in the order it is printed: each heading with its lines and total, then the lines under no heading, as **Unplaced**. Lines marked **Hidden** aren't printed. You can change what your permissions allow, and everything you change here shows in the classic tabs too.

### Add equipment

Click **Equipment** to search your equipment by name, manufacturer, category or an asset's tag. On a large screen the search stays open beside the quote until you close it. You need permission to assign assets to projects, and the project needs its delivery dates.

Each result says how many are free for the project's dates, how many are already on this quote, and what the rest are booked on if none are free. It counts them as the classic **Add Assets** tab does.

1. Choose a heading in **Add to**, or leave it at **Unplaced**.
2. Add the assets you want:
   - **By tag:** click **Choose assets** to list each one with its tag, and whether it is free, booked on another project or held. Tick the ones you want and click **Add chosen**. Exactly those are added.
   - **By number:** enter how many you need and click **+**. This takes the first that are free, leaving those with a warning on them until last, and tells you the tags it took. Assets you count rather than tag are always added this way.

You can also drag a result by its handle to where you want it, with the assets you ticked or the number you entered.

To find one asset, type its whole tag, or click the barcode button to scan it. Its type is listed with that asset already ticked, if it is free. Assets linked to the ones you add come too, under the same heading.

**Add equipment** in a heading's **⋯** menu opens the search with that heading chosen.

### When there aren't enough

If you enter more than are free, you can still record what the project wants: click **Add the 2 free and note 3 short**, or **Note all 5 as short** if none are free.

What is short isn't booked, priced or printed, and isn't in any total. Only the Quote Builder shows it:

- in **Quote** as a **Short** line under its heading, and in **Before you send**
- in **Gear** as a **Short** row
- in the search, which also says how many other projects at the same time are short of

A **Short** line says when some have become free. Click **Add now** to add them. Its **⋯** menu lets you choose which assets to add, change the quantity, go to the Finance tab to add a subrental, or dismiss it. Adding more of the same equipment in the Quote Builder reduces what is short, but adding it in classic doesn't.

### Headings and order

- **Heading** and **Note line** add one. A note line can have a price, or just say something.
- Drag a line by its handle to put it under a heading, or in another order. Drag a heading by its handle to move it with its lines.
- The **⋯** menu of a line does the same without dragging, which is how it is done on a phone, and **Split** puts some of its units under another heading.
- The **⋯** menu of a heading renames, moves or deletes it. Deleting a heading leaves its lines, as **Unplaced**.

### Groups

A group holds several headings, such as **Main stage** with Video, Audio and Lighting in it. Each group shows its own total, and headings can stay outside a group.

- **Group** adds one. **Add heading to** at the end of a group adds a heading to it.
- Drag a heading into a group or out of it, or use **Move to group** in its **⋯** menu. Drag a group to move everything in it.
- **Duplicate** makes a group with the same headings, empty. Lines aren't copied, as that would book the equipment twice.
- Deleting a group keeps its headings, outside a group, unless you choose to delete them too.
- **Start from a template** adds a group with your usual headings. **Save as a template** in a group's **⋯** menu makes one for everyone in your business. Anyone who can change headings can save and delete templates.
- **Outline** lists the groups and headings with their totals. Click one to go to it.

Only the Quote Builder has groups. The classic tabs, and documents printed from them, show the same headings in the same order without them.

### Prices

Click a value with a dashed outline to change it, then press Enter. **Edit** in the line's **⋯** menu has those and the rest: the printed name, whether it is charged for or hidden, and its comment.

- **Qty** can be changed for note lines, subrentals, sales and assets you count rather than tag. Other equipment is booked asset by asset.
- **Charge for** is how long equipment is charged for, which is the same for the whole project. Click **Change** above the lines to set it. For one line, choose whether to charge for it at all.
- **Disc.** is a percentage off the line.
- **Price** is the line's total. Changing it sets the price of each one. Clear it to go back to the usual rates.

Crew are priced in [**Crew**](#crew), which their **⋯** menu opens.

Tick several lines to move, discount, hide or remove them together.

### Hide or remove

A line's **⋯** menu has two ways to take equipment off the quote:

- **Hide on quote** keeps it on the project and on delivery notes, but leaves it off quotes and invoices. It is marked **Hidden**, and **Show on quote** puts it back. It is still charged for, so it stays in the quote's total. To change that too, set **Charge for** to **Don't charge for it**.
- **Remove from project** takes it off the project altogether, so others can book it.

### Totals and checks

**Totals** adds up the equipment, subrentals, sales and labor, less any project discounts. If you can see the payments ledger, it also shows what the project costs and the margin. You only see the prices your permissions allow, and a type of project without finance has none.

**Before you send** points out equipment you are short of, lines under no heading, lines with no price and empty headings. Click one to find it.

## Crew

**Crew** has everyone on the project's crew, with their calls, what they cost and are charged at, and their status. It is the same crew as on the classic **Crew** tab, so see [Crew](./crew) for how times, prices and overtime work.

- **Add crew** adds people, by searching for them or typing a name. Leave **People** empty to add a role nobody has yet, with as many places as you need.
- **Assign…** gives an unfilled role to someone. They are told by email, and its cost and price don't change, unless weekly overtime applies to them.
- The pencil edits a line's role, times, cost and price, and the bin removes it. Drag a line by its dots to change the order.
- Tick lines to mute them or request quotes for them, or click **Create labor PO** to make [purchase orders](../business/purchase-orders) from them.
- **Email crew** and **Call Sheet** work as on the classic tab.

**Vacancies** lists the project's open [crew vacancies](./crew-vacancies). If you recruit crew, it shows how many applicants are waiting, with links to review them and to manage the vacancies.

## Gear

**Gear** opens the quote's equipment up to the assets on it. It is the same equipment as on the classic **Assets List** tab, so see [Assets on a Project](./assets) for how prices, discounts and statuses work.

Equipment is grouped under your quote headings, then by category for what is under none. Click a line to see its assets, or **Expand all** to open every line. Each asset shows its tag, comment, custom fields, any flags or blocks, dispatch status, where it was last scanned, weight and price. If the units of one asset are split between headings, it is listed under the first, with how many are under each.

- **Add equipment** opens the same search as in **Quote**.
- Tick assets, or a whole line, and use the buttons above the list to set their status, comment, custom price, discount or quote heading, to hide them from the quote, or to remove them. With nothing ticked, **Set status** changes every asset on the project.
- **Swap** replaces an asset with another of the same type that is free, and the bin removes it.
- For an [unserialized asset](../assets/unserialized-assets), click the number of units to change how many the project needs.
- **Update to current rates** re-prices equipment at the day and week rates it has now, after showing you what changes. Set prices and discount percentages stay as they are.
- **Asset Dispatch** works as on the classic tab.

## Print or send

**Print or send...** at the top of the Quote Builder makes the project's quotes, invoices, delivery notes, change orders and call sheets. Pick the document at the top, then choose what it shows. On a large screen, a preview beside the options updates as you change them. On a phone, tap **Preview** to see it and **Options** to go back, if your browser can show PDFs.

The options are the same as in classic, and so are the defaults: options you save as your default here are ticked in classic too. See [Documents](./documents) for what they do.

- **Draft Printout** opens the document marked as a draft, without a number.
- **Generate PDF** gives the document its number and keeps it on the project's **Documents** tab, with those made in classic. You then send it to your client yourself.

If the project's headings are in groups, **Groups** sets how they are printed:

- **Summary of groups on the first page** lists what each group comes to. A document without prices lists how many items are in each.
- **Subtotal for each group** and **Subtotal for each heading** add totals after them.
- **Start each group on a new page** suits handing each part of an event to a different person.
- **Print one group only** leaves out everything else on the project. For a quote this is only a draft printout, as a quote's number is for the whole project.

These aren't saved with your defaults.
