---
sidebar_position: 33
title: Receivables
help_for: [receivables.php]
---

# Receivables

**Receivables**, under **BUSINESS** in the side menu, shows the money your business has earned but not yet collected: every won project that has ended, or whose payment is already due, and still has something owing.

You need permission to view the payments ledger to open it.

![The Receivables page, with totals for not yet due, past due, in collections and written off, and a table of the projects in each](/img/screenshots/receivables.png)

## What's listed

A project is listed when all of these are true:

- its status is at the **Won** stage of the sales pipeline (see [Project statuses](./business-settings#project-statuses))
- its [project type](./business-settings#project-types) has Finance turned on
- it has ended, or its payment due date has passed
- it still owes something

Projects that have been paid in full drop off the page.

## When payment is due

A project's payment is due a number of days after the latest of its dates (usually when its equipment comes back). That number is the business's payment terms, set in **Settings > Finance** (30 days to start with; see [Finance settings](./business-settings#finance)). A project can have its own due date instead, set on its Finance tab, and issuing an invoice can lock in the due date it was given. See [Project finance](../projects/finance).

## The totals and tables

Across the top are four totals, each with how many projects it covers:

- **Not yet due**: owed, but the due date hasn't passed
- **Past due**: owed, and the due date has passed
- **In collections**: projects marked as in collections
- **Written off**: projects marked as written off

Under them is a table for each group that has projects in it, oldest first. Each row has the **Project** and **Client** (click either to open it), the project's **Status**, the date it **Ended**, when it's **Due** (and how many days overdue, in red), and what it **Billed**, what's been **Received** and what's **Outstanding**. On a phone, each project is one item showing its name and what's outstanding, with the client and due date underneath; tap it to open the project.

To mark a project as in collections or written off, use the payment collection options on the project's Finance tab. This needs permission to edit a project's payment collection.

### Invoices

If a project has [invoices](../projects/documents#invoices) with a balance, each is listed under it with its due date and what's outstanding on it. They're part of the project's outstanding amount, not on top of it. An overdue invoice only shows here once its project is [listed](#whats-listed).

### Not calculated yet

A project's figures are worked out when it's opened. A project that has never been opened is listed under **Not calculated yet**, without amounts. Open each one to work out what it owes.

## Related pages

- [Payments](./ledger), every payment received
- [Payables](./payables), what you owe your vendors
- [Reports](./reports): **Aged debtors** and **Collections & write-offs** look at the same money in more detail
- The dashboard's **Money owed** widget shows the total owed and overdue
