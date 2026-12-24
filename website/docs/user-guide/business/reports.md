---
sidebar_position: 34
title: Reports
help_for: [reports/index.php, reports/report.php, reports/expenses.php, reports/liabilities.php, reports/liability.php, reports/accounting.php]
---

# Reports

**Reports**, under **BUSINESS** in the side menu, holds printable reports on your business's money, sales, equipment and crew. It's also where you record your overheads and the loans and finance the business owes, so the profit & loss can count them.

![The Reports page, listing reports in groups: Profit & loss, Cash & debtors, Sales & clients, Assets and Operations](/img/screenshots/reports.png)

## Who can see what

The page lists only the reports your role allows:

- **Financial reports** (everything in Profit & loss, Cash & debtors and Sales & clients, and Asset return) need permission to view financial reports, which also needs permission to view the payments ledger.
- **1099 candidates** (or **Vendor payments report**) shows whether a W-9 is on file only to people who can also view vendor paperwork.
- **Accounting export** needs permission to view financial reports. Vendor bills and payments are only in it for people who can also view vendor bills.
- **Utilisation, Dead stock, Asset register, Maintenance** and **Crew workload** need permission to view reports.
- **Overheads** needs permission to view expenses, and adding, changing or deleting them needs permission to edit expenses.
- **Loans & finance** needs permission to view liabilities, and recording them needs permission to edit liabilities.

## Running a report

1. Click the report's name.
2. Choose its options and click **Run report**. Most reports ask for a **Period**: this month, last month, this quarter, last quarter, financial year to date, this financial year, last financial year, the last 12 months, or your own dates. Some ask for something else instead, such as **As at** (a date), **Client**, **Months ahead** or **Not booked for** (how many months).
3. To keep or share it, use the buttons at the top right:
   - **Print / PDF** opens a printable copy on your business's letterhead (the logo, accent color, page size and running header and footer from your [document settings](./document-settings)). Print it, or save it as a PDF from the print dialog.
   - **CSV** downloads the report's tables as a CSV file.
   - **Excel** downloads a workbook with a sheet for each table.

## The reports

| Group | Report | What it shows |
|---|---|---|
| Profit & loss | Period close pack | Profit and loss, cash received, billed against collected, aged debtors and the pipeline, in one document for a month or quarter end |
| | Profit & loss | Revenue, direct costs, gross margin, repairs, depreciation, overheads and net profit, against the previous period and the same period last year |
| | Project profitability | The margin on each project once the cost of its sales, subrental, staff lines and crew is taken off |
| | Budget vs actual | What projects were planned to cost and bring in, next to what has been ordered, received, billed and paid |
| | Monthly revenue | Revenue by month, split into equipment hire, sales, subrental and staff |
| | Overheads | Overheads by category and month, and every expense in the period |
| | Discounts given | How far below its rates equipment was hired out (discounts and custom prices), by client, project manager and project |
| | Loans & finance | What the business owes: borrowed, paid off, interest and fees, still owed, and the repayments due over the next year |
| Cash & debtors | Cash received | Payments by month, payment method and client, and every payment in the period |
| | Aged debtors | What each client owes, by how long it's been overdue, with collections and write-offs shown separately |
| | Billed against collected | What was earned each month next to what was paid |
| | Collections & write-offs | Projects in collections or written off, and how much is at risk or lost |
| | Vendor spend by year | What each vendor, and everyone else you pay, was paid and billed in a year, by type of purchase order |
| | 1099 candidates, or Vendor payments report | Who was paid enough for labor and services in a year to look at for a tax form, such as a 1099 in the US. Your business can give it another name |
| Sales & clients | Client statement | A statement of account for one client (billed, paid and owed) to send them |
| | Client league table | Revenue by client, share of the total, average job size, how long they take to pay and what they owe |
| | Pipeline & forecast | Won work, opportunities and leads by month for the months ahead |
| | Win/loss | How many quotes became work, by number and value, for each project type and project manager |
| Assets | Asset return | Revenue each asset type earned against what it's worth and what it cost |
| | Utilisation | The share of days each asset type spent out on won projects |
| | Dead stock | Assets that haven't been booked for months, and the value tied up in them |
| | Asset register | Everything held on a date, by category and storage location, with replacement and book values |
| Operations | Maintenance | Repairs by asset type, what they cost, how long they've been open, and the hire blocked assets can't earn |
| | Crew workload | How many projects and days each person has crewed, and in which roles |

## How the figures are worked out

- **Revenue** is what won projects bill: projects whose status is at the Won stage of the sales pipeline (see [Project statuses](./business-settings#project-statuses)), in project types with Finance turned on. It counts on the day the project's delivery ends.
- A project's figures come from its Finance tab and are worked out when the project is opened. If a report covers projects that have never been opened, it lists them; click **Work them out now** to include them.
- **Direct costs** are what the business pays for the sales, subrental and staff lines it bills. Record a line's cost in the **Our cost** box when you add it, or with **change** under the line on the project's Finance tab. Clients never see it. [Crew](../projects/crew#pricing) with a cost who the client isn't charged for count too, though they have no line. Lines without a cost count as costing nothing, and the profit & loss warns you about them. Expenses on approved [vendor bills](./vendor-bills#project-costs) that are for a project count on the same day as the project's other costs; those without a project are [overheads](#overheads-no-project). [Credits from vendors](./vendor-bills#credits) are taken off once they're used on a project's bills, on their own line of the profit & loss, for the same period as the project's other costs.
- **Depreciation** spreads an asset's purchase cost evenly over its life from its purchase date. Set the purchase cost and date on the asset's **Purchase** tab (under Edit). Assets are depreciated over the period in the [finance settings](./business-settings#finance) unless they have their own. Archiving an asset writes off what's left of its value.
- **Repairs** are the costs recorded on maintenance jobs, counted when the job was opened. Recording a repair's cost needs permission to edit a maintenance job's cost.
- **Overheads** and the interest and fees on **loans & finance** are recorded on the pages below. Repaying what was borrowed isn't a cost.
- **Purchases with no project**, such as office supplies, are [overheads too](#overheads-no-project).

The financial year, how long assets are depreciated over, and the payment terms are set in **Settings > Finance**.

### Purchases with no project {#overheads-no-project}

What you buy without a project, such as office supplies, is an overhead. It has its own line under **Overheads** in the profit & loss, and is in the Overheads report. It's made up of purchase orders that aren't for a project, by order date, and expenses on approved vendor bills that aren't for one, by the bill's date.

- A purchase order counts once something has been received or billed on it, for whichever is more, less any credits.
- What went into your assets' purchase costs isn't in it, as it's depreciated.
- If you've also recorded the same thing as an overhead by hand, delete one of them, or it counts twice.

## Budget vs actual {#budget-vs-actual}

Compares projects with their plans. Choose a **Period** (projects whose delivery ends in it), **Client**, **Project manager** and **Status**: won projects to start with. The same figures for one project are on its [Finance tab](../projects/finance#budget).

Costs are split into **Crew & labor**, **Subrentals**, **Sales & consumables** (with goods you order) and **Other expenses** (with services you order).

| Column | What it is |
|---|---|
| Planned | What the project's lines were expected to cost when the accepted quote, or its latest accepted change order, was made. Crew are at the time quoted. Without an accepted quote, or with one made before the app kept this, it's what the lines are expected to cost now |
| Committed | Issued purchase orders for the project, with sales tax and shipping |
| Received | What has come of those purchase orders, at their rates, with crew at the time they really worked |
| Billed | Vendors' bills for them, and expenses on bills for the project, without drafts and void bills |
| Paid | What has been paid of those bills, with discounts taken and credits used |
| Actual | What the project's lines cost now, with crew at the time they worked. Where the vendor has delivered or billed more than that, it's the larger amount. Expenses on approved bills are added, and [credits from vendors](./vendor-bills#credits) used on the project's bills are taken off |
| Variance | Actual less planned |

Each cost counts once. **Committed**, **Received**, **Billed** and **Paid** are stages of the same purchase, so they aren't added together. Goods bought on a purchase order that wasn't made from the project's lines are taken to be for the lines of the same kind that aren't on one, so only what's over those lines' cost adds to **Actual**.

**Contract** is what the client accepted, or what the project comes to if there's no accepted quote. **Project now** is what it comes to today, **Invoiced** is what its invoices bill, without deposits and void ones, and **Received** is what the client has paid. **Planned margin** is the contract less planned costs, and **Actual margin** is what the project comes to now less actual costs.

When you haven't chosen a client, project manager or single status, **Overheads (no project)** shows what the business bought in the period that isn't for any project, by order date or the bill's date. It comes after **Project costs**, and **Total** has both. Overheads have no plan and aren't shared out to the projects, so they don't change any margin. Unlike in the profit & loss, goods that you added to your assets are included, and overheads you recorded by hand aren't.

**Over plan** marks what costs more than planned by over 10%. Your business can choose another percentage in its [document settings](./document-settings#purchasing-reports).

## Vendor spend and 1099 candidates {#vendor-spend}

**Vendor spend by year** goes by the date of each payment, so one on December 31 and one on January 1 are in different years. Choose a calendar year, or a financial year if yours doesn't start in January. It includes team members and names typed in without a vendor. Credits from vendors aren't payments, so they aren't in what was paid, and what was billed is before them. What was paid is split by the type of purchase order each bill was for. **Not on a purchase order** has expenses, and payments that haven't been put to a bill.

**1099 candidates** lists who was paid at least the amount in **Paid at least** in a year for labor and services, and for anything that isn't on a purchase order, as that could be either. Outside the United States it's called **Vendor payments report**, for similar rules elsewhere. It says how much was paid by card, whether there's an address, and, if your business tracks [vendor paperwork](./vendors#paperwork), whether their W-9 is **On file**, **Expired** or **Missing**.

Your business can change the report's name, the amount it starts with, which types of purchase order count, and the month its years start in, under [Settings > Finance](./business-settings#vendor-payments). If its years don't start in January, **Year** offers them by their first and last months, such as "Apr 2026 – Mar 2027". You can still type another amount in **Paid at least** when you run it.

:::note
It's a list to start from, not tax advice. The amount that has to be reported has changed for recent years, so check it with your accountant and change **Paid at least** to match. The app never stores or shows tax IDs. They're on the W-9 itself.
:::

## Accounting export {#accounting-export}

**Accounting export**, under Cash & debtors, downloads your invoices, payments received, vendor bills, vendor payments and credits as a CSV file for importing into accounting software. Choose a **Period**, and **What**: everything in one file, or one kind.

It's a generic CSV file, not a certified integration with any accounting software. Try a short period first, and don't import the same period twice.

- Each line of a document is a row. Rows with the same **Document ID** are one document, and their amounts add up to its total. **Type** says what kind of document it is.
- Dates are written as 2026-12-31, and amounts as 1234.50 with their currency in the next column.
- Amounts are what the document says, so a bill and the payment of it are both positive.
- **Applies to** is the invoice or bill that a payment or credit is for. A vendor's credit used on a bill for several projects has a row for each **Project**.
- **Category** says what the money is for. **Account code** is your own code for it, if your business has set one in its [document settings](./document-settings#purchasing-reports).
- Drafts, void invoices and bills, bills that haven't been approved and voided payments aren't in it.

The app doesn't work out sales tax on your invoices, so only vendor bills have rows for it.

## Recording overheads

Overheads are costs that aren't part of any project, such as rent, vehicles, insurance and salaries.

1. On the Reports page, click **Record overheads**.
2. Click **Add an expense**.
3. Fill in the **Date**, **Category**, **Amount** and, if you like, the **Supplier**, **Reference** and **Description**. The category box suggests ones you've used before and some common ones (Rent and rates, Utilities, Vehicles and fuel, Insurance and so on), or you can type your own.
4. Click **Save**.

The page lists the expenses in the chosen **Period**, with a total. Use the pencil button to change one or the trash button to delete it. **Overheads report** opens the report for the same period.

## Recording loans & finance

Record what the business owes: a bank loan, equipment bought on finance or on credit from a supplier and paid off over time, or money lent by a supplier or a member of the business.

1. On the Reports page, click **Record loans & finance**.
2. Click **Add a loan or finance** and fill in:
   - **Name**, such as "Van loan", and its **Kind**: Loan, Asset finance, Bought on credit, Loan from a member, or Other.
   - **Owed to**: the bank, finance company or supplier, or choose **Or a member of the business**.
   - **Amount borrowed** and the date it **Started**.
   - If you know them, the **Interest rate**, the **Regular repayment**, how often it's **Paid** (weekly, monthly, quarterly or yearly), the **First repayment**, when it's **To be paid off by**, its **Reference or account number** and **Notes**.
3. Click **Save**.

The list shows each one's **Borrowed**, **Paid off**, **Still owed**, **Next repayment** and how many **Assets** it paid for. Click one to open it. Its page shows what was borrowed, paid off, the interest and fees, and what's still owed, with:

- **Transactions**: click **Record a repayment or charge** as things happen. Choose what it was: a **Repayment** (fill in **Of which interest** with the part that was interest or fees, from the lender's statement; that part is a cost and the rest pays off the debt), **Interest or fee added** to the balance, or **More borrowed**.
- **Assets it paid for**: link the assets it bought to see their book value next to what's still owed. You can also link them from each asset's Purchase tab.
- **Repayments to come**, worked out from the regular repayment.

Buying an asset on finance is recorded twice: its purchase cost on the asset's Purchase tab (so it's depreciated), and the finance here (so the repayments and interest are tracked).
