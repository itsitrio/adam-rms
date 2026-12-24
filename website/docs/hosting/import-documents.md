---
sidebar_position: 11.5
title: Importing a business's old documents
help_for: [server/importDocuments.php]
---

Quotes, invoices and delivery notes made before documents had numbers are only PDFs on their projects. They aren't on the business's [Documents page](../user-guide/business/documents), and don't count as having invoiced anything. If a business asks for it, you can import them: each PDF gets a record that the business's users can fill in, check and lock.

You need the **Businesses: Import a business's old documents, and unlock imported ones** server permission (`INSTANCES:DOCUMENTS:BACKFILL`). Upgrading gives it to every server position that can edit permissions.

## Import them

1. Click **Server admin** at the bottom of the menu on the left, then **Businesses**.
2. In the business's **Admin Actions**, click **⋯**, then **Old documents**.
3. Check what there is **To import**: how many PDFs of each type have no record, and their dates. The page also says how many numbered documents the business has already.
4. Choose how they're numbered:
   - **Numbered after whatever exists**: they take the business's next numbers, oldest first, with the letters it uses now, such as "INV-". Their numbers are out of date order, but nothing that already has a number changes.
   - **No number**: they're listed as "Imported" with their date. They can be found by project, client and date, but not by number.
5. Click **Import**, and confirm.

Ask the business which numbering it wants first, as importing can't be undone from the app.

Each document keeps its project, its PDF, its date and who made it. The PDF isn't moved or changed. Nothing is read from the PDFs, so totals and statuses are blank until someone at the business enters them. No other business is changed.

You can run it again: it only imports PDFs that weren't there before, and you can choose the other numbering for those. Deleted PDFs and those of deleted projects are left out. So are earlier copies of a numbered document that was generated again as the same revision, and documents that the business has [deleted since they were imported](../user-guide/projects/documents#delete-imported): the page says how many there are.

Each run is in the [audit log](./server-activity#audit-log), with who ran it, the business, the numbering and how many of each type were imported.

## What happens next

An imported document counts nowhere until it's locked: not in what a project has been invoiced, nor in any report. The business's users [fill in what each one says and lock it](../user-guide/projects/documents#imported).

## Unlock a document {#unlock}

A business can't unlock a document itself. If one was locked with a mistake in it, find it under **Locked imported documents** on the same page and click **Unlock**. It stops counting toward its project's figures and the business's reports until they lock it again. Unlocking is recorded in the audit log and the project's history.

A quote can't be unlocked while an accepted change order is based on it.
