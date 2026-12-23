---
sidebar_position: 34
title: Reports
help_for: [reports/index.php, reports/report.php, reports/expenses.php, reports/liabilities.php, reports/liability.php]
---

# Reports

**Reports**, under **BUSINESS** in the side menu, holds printable reports on your business's money, sales, equipment and crew. It's also where you record your overheads and the loans and finance the business owes, so the profit & loss can count them.

![The Reports page, listing reports in groups: Profit & loss, Cash & debtors, Sales & clients, Assets and Operations](/img/screenshots/reports.png)

## Who can see what

The page lists only the reports your role allows:

- **Financial reports** (everything in Profit & loss, Cash & debtors and Sales & clients, and Asset return) need permission to view financial reports, which also needs permission to view the payments ledger.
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
| | Monthly revenue | Revenue by month, split into equipment hire, sales, subrental and staff |
| | Overheads | Overheads by category and month, and every expense in the period |
| | Discounts given | How far below its rates equipment was hired out (discounts and custom prices), by client, project manager and project |
| | Loans & finance | What the business owes: borrowed, paid off, interest and fees, still owed, and the repayments due over the next year |
| Cash & debtors | Cash received | Payments by month, payment method and client, and every payment in the period |
| | Aged debtors | What each client owes, by how long it's been overdue, with collections and write-offs shown separately |
| | Billed against collected | What was earned each month next to what was paid |
| | Collections & write-offs | Projects in collections or written off, and how much is at risk or lost |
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
- **Direct costs** are what the business pays for the sales, subrental and staff lines it bills. Record a line's cost in the **Our cost** box when you add it, or with **change** under the line on the project's Finance tab. Clients never see it. [Crew](../projects/crew#pricing) with a cost who the client isn't charged for count too, though they have no line. Lines without a cost count as costing nothing, and the profit & loss warns you about them. Expenses on approved [vendor bills](./vendor-bills#project-costs) that are for a project count on the same day as the project's other costs; those without a project aren't in the reports.
- **Depreciation** spreads an asset's purchase cost evenly over its life from its purchase date. Set the purchase cost and date on the asset's **Purchase** tab (under Edit). Assets are depreciated over the period in the [finance settings](./business-settings#finance) unless they have their own. Archiving an asset writes off what's left of its value.
- **Repairs** are the costs recorded on maintenance jobs, counted when the job was opened. Recording a repair's cost needs permission to edit a maintenance job's cost.
- **Overheads** and the interest and fees on **loans & finance** are recorded on the pages below. Repaying what was borrowed isn't a cost.

The financial year, how long assets are depreciated over, and the payment terms are set in **Settings > Finance**.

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
