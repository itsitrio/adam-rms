---
sidebar_position: 38
title: Business settings
help_for: [instances/settings.php, instances/configuration/logo.php, instances/projectTypes.php, instances/projectTypeEdit.php, instances/projectStatuses.php, instances/projectStatusEdit.php, instances/configuration/asset-status.php, instances/calendarSettings.php, instances/configuration/finance.php, instances/configuration/rate-card.php, instances/customCategories.php, instances/configuration/barcodes.php, instances/reprocessImages.php]
---

# Business settings

## Finding a setting {#finding-a-setting}

Open **Settings**, under **BUSINESS** in the side menu. Every settings page has the settings menu down its left, so you can move from one section to another. The sections are grouped:

- **Business**: [Business profile](#basic-settings), [Branding](#branding), [Public site](#public-site)
- **People & access**: Users, Roles & permissions, Security and Joining, described in [People and access](./user-management)
- **Projects**: [Project types](#project-types), [Project statuses](#project-statuses), [Asset statuses](#asset-statuses), [Calendar](#calendar-settings)
- **Money & documents**: [Finance](#finance), [Rate card](#rate-card), [Documents](./document-settings)
- **Assets**: [Categories](#categories), [Manufacturers](#manufacturers), [Cable colours](#cable-colours), [Reprocess images](#reprocess-images)
- **Pages**: [CMS pages and dashboards by role](#pages)

Type in **Find a setting** at the top of the menu to narrow it down, and press Enter to open the first match. On a phone or small tablet the menu is a drop-down at the top of the page.

You only see the sections your role allows. Most of the Business, Projects and Money & documents sections need permission to view the business settings, and changing them needs permission to edit the business settings; others need their own permission, given below. If you can't open any section, **Settings** isn't in the side menu.

![The Business profile settings page, with the settings menu down the left and the business's name, address and contact details](/img/screenshots/business-settings.png)

## Business profile {#basic-settings}

**Settings > Business profile** holds your business's details.

### Basics

- **Name**, **Street Address**, **Public Email address**, **Public Phone Number** and **Website**: printed on your quotes, invoices and delivery notes, and shown where the business is described to others.
- **Region**: how dates, times and numbers are written (for example "Dec 31, 2030 3:30 PM" in the United States, "31 Dec 2030 03:30pm" in the United Kingdom), and which day weeks start on in calendars and date pickers. Each choice shows an example date, such as "United States (Dec 31, 2030 3:30 PM)". Quotes, invoices, emails and other documents always use the business's region; each person can choose their own region for their own screens on their [account page](../account#region). Choosing a region also picks its usual mass unit, which you can change before saving. A new business starts in the region its currency suggests, and businesses from before regions existed start in the United Kingdom, which writes dates as AnthroRMS always did.
- **Clock**: whether times are written on a 12-hour ("3:30 PM") or a 24-hour ("15:30") clock. It starts on "The region's usual clock"; choose one to use it whatever the region, for example 24-hour times with United States dates. Documents and emails use it too, unless a time format is chosen in the [document settings](./document-settings). Each person can choose their own clock for their own screens on their [account page](../account#region).
- **Show and enter masses in**: kilograms (kg) or pounds (lb), for asset masses everywhere in the business.

Click **Save** to keep your changes.

The business's currency is chosen when the business is created. Your server administrator can change it.

### Addresses

Below the basics, **Addresses** lists the business's addresses: the **Main address** (the street address above) and any others, such as a second warehouse or an accounts office. Each project can choose which address it's run from, and its quotes, invoices and delivery notes print that address. Invoices can also say where to mail payments (see [Mail payments to](./document-settings#mail-payments-to)).

To add one, click **Add an address**, fill in its **Name**, **Address** and, if it has its own, **Phone number** and **Email address** (left empty, the business's own are printed), and click **Save**. Use **Edit** and **Remove** on an address to change or remove it. Projects that used a removed address use the main address instead, and documents already generated keep the address they were made with.

### Beta features {#beta-features}

Beta features are parts of AnthroRMS that are still being built and that you can try early. The **Beta features** card is only there when your server administrator has made one available to your business, and you need permission to edit the business's settings to see it. Nothing changes for anyone until you turn one on. The first is the [Quote Builder](../projects/quote-builder).

For each beta feature, choose:

- **Off**: nobody sees it. This is how each one starts.
- **Offer it**: people are invited to try it, and each chooses for themselves. Under **Offer it to**, choose **Everyone**, **Chosen roles** or **Chosen people**.
- **On for everyone**: everyone has it to start with, and each person can still switch back.

Below that is a list of the people in the business, whether each is using it, has tried it and switched back, has been offered it or hasn't, and when they last used it. Someone's choice only applies to them, and only in this business.

If you turn a beta feature off again, everyone goes back to how things were before. Work done with it is kept.

## Branding {#branding}

**Settings > Branding** sets the business's **Logo**, printed on documents and location barcodes, and its **Email Header**, the picture at the top of emails sent from the business. Upload a picture under each one. Both pictures can be seen by anyone with their link.

Branding needs file storage, so it's only in the menu when the server and your business have files turned on.

## Public site {#public-site}

**Settings > Public site** lets you show your crew vacancies on your own website. See [Public sites](../cms/public-sites).

## Project types {#project-types}

A project type decides which parts of a project are used, and what new projects start with. Every business starts with a "Full Project" type that has everything turned on. You need permission to view project types; adding, editing and deleting each need their own permission.

![The Project types settings page, listing each type with its color, what it includes, how many projects use it and whether it's active](/img/screenshots/business-project-types.png)

The list shows what each type includes and leaves out, and how many projects use it. Click the number to see those projects.

- **New type** makes one from scratch.
- **Add starter types** adds whichever of these you don't have a type of the same name as: **Full Project** (everything), **Dry Rental** (no crew or sub-projects), **Talent Only** (crew and money, with no equipment), **Asset Sale** (sales and delivery, with no rentals or crew) and **Internal** (your own use, with no client or money). Change them to suit you. The button goes once you have them all.
- **Edit** opens a type's settings.
- The bin deletes a type. It's only there for types no project uses: retire the others instead.

### A type's settings {#project-type-settings}

![A project type's settings, with switches for each part of a project, and the tabs and documents its projects get](/img/screenshots/business-project-type-edit.png)

- **Name** and **Description**: the description is shown when someone chooses the type for a new project.
- **Color**: marks the type's projects in the project list, and with a stripe on the [business calendar](./business-utilities#calendar). A project on the calendar is still filled with its status's color.
- **New projects start as**: the [project status](#project-statuses) new projects of this type are given. "The usual status" is the one marked **New projects start here** in your list of statuses.
- **Preselect this type for new projects**: only one type can be preselected, so this turns it off for the others.
- **Retired**: projects that have the type keep it, but it isn't offered for new ones.

Below those is a switch for each part of a project:

| | Part | What it covers |
| --- | --- | --- |
| Who and where | Client | The client on the project, bill-to on documents, client reports |
| | Venue | The venue on the project, documents and call sheets |
| | Delivery and shipping | Ship-to, carrier, delivery dates and delivery notes |
| Equipment | Rental assets | Assigning your own inventory, availability checks and the dispatch board |
| | Subrentals | Gear hired in from a vendor and charged on. Needs Finance |
| | Sales | Items sold outright. Needs Finance |
| People | Crew | Crew roles, rates, hours and call sheets |
| | Crew vacancies | Advertising open roles. Needs Crew |
| Money | Finance | Prices, quotes, invoices and payments. Projects without it don't count in money totals or reports |
| | Purchasing | Purchase orders, vendor bills and budget against actual. Needs Finance |
| Records | Files | Files attached to the project |
| | Notes | Notes on the project |
| | Sub-projects | Splitting the job into parts with their own dates |

A part that needs another is off while that one is. As you change the switches, the page shows which tabs the type's projects have and which documents they can make. Documents follow the type: a part that's off never prints.

If projects already use a part you're turning off, a warning says how many. Client, venue, delivery, vacancies, files, notes and sub-projects are only hidden: nothing is deleted, and it comes back if you turn the part on again. Assets, subrentals, sales, crew, purchasing and payments affect money or bookings, so you have to remove them from those projects, or change the projects to another type, first.

To choose a project's type, see [Projects](../projects/projects.md).

## Project statuses {#project-statuses}

Project statuses track where each project is, from first enquiry to closed. You need permission to view project statuses; adding, editing and deleting each need their own permission.

![The Project statuses settings page, listing statuses in order with their stage, whether they release assets, and how many projects have them](/img/screenshots/business-project-statuses.png)

The list is in the order statuses are offered in. Drag a status by its handle to move it, or select the handle and press the up and down arrow keys. Each status shows its stage, whether new projects start in it, whether it releases assets, and how many projects have it (click the number to see them). The counts above the list are how many statuses you have at each stage, leaving out retired ones.

A new business starts with these statuses: Added to RMS and Targeted (Leads), Quote Sent (Opportunity), Confirmed, Prep, Dispatched, Returned and Closed (Won), Cancelled (Cancelled) and Lead Lost (Lost). The last two release assets.

### Sub-statuses {#project-sub-statuses}

A status can have sub-statuses, such as **Invoiced** and **Past Due** under **Returned**. It's then a heading: projects sit on one of its sub-statuses, and each sub-status has its own stage and color. Everywhere else, a project's status is shown in full, as "Returned / Invoiced".

To make one, choose the status it goes under in **Sub-status of** on its settings page. A status can't become a heading while projects have it, new projects start in it or a project type starts in it, so move those to another status first. There's one level of sub-statuses, and a heading can't be deleted or retired while it has any.

If you already name statuses like this ("Returned / Invoiced", "Returned / Past Due"), the list offers to **group** them under a heading for you. Projects keep their statuses.

### A status's settings {#project-status-settings}

Click **New status** to add a status, or **Edit** to change one. The panels beside the settings show how the status will look and what it does, as you change it.

![A project status's settings, with its name, icon, color, stage and switches, beside a preview of how it looks and what it does](/img/screenshots/business-project-status-edit.png)

- **Name** and **Description**
- **Sub-status of**: the status this one goes under, if any
- **Icon** and **Color**, for how it's shown in lists and calendars. The text is black or white, whichever is easier to read on the color.
- **Pipeline stage**: where projects with this status are in the sales pipeline: **Lead**, **Opportunity**, **Won**, **Lost** or **Cancelled**. Only Won projects count as revenue, in [Receivables](./receivables) and the [reports](./reports); Leads and Opportunities are the pipeline, and Lost and Cancelled projects never count.
- **Releases assets**: equipment and crew on projects with this status are free for other projects, and calendar subscriptions leave the projects out. Use it for statuses such as Cancelled.
- **New projects start here**: the status new projects are given, unless their [type](#project-types) starts them in another. One status always has this on; turn it on for another to move it.
- **Retired**: the status isn't offered any more, but projects that have it keep it.

You can turn **Releases assets** on or off while projects have the status, and you're told how many it affects before it's saved. Turning it off makes those projects hold their equipment again, so it's only saved if none of that equipment is booked elsewhere at the same time. If some is, the page lists the projects and assets to sort out first.

A status can only be deleted if no project has it and no project type starts in it. Retire it instead.

## Asset statuses {#asset-statuses}

Asset statuses are the steps a piece of equipment goes through on a project, in order, as it's prepared, sent out and brought back. They're the columns of a project's [dispatch board](../projects/dispatch), and the choices when you set the status of its assets or scan them. A new business starts with: Pending pick, Picked, Prepping, Tested, Packed, Dispatched, Awaiting Check-in, Case opened, Unpacked, Tested and Stored. None of these moves the equipment until you choose what it does.

You need permission to view the business settings to see this page, and to edit them to change anything on it.

![The Asset statuses settings page, listing the steps in order under headings for where the equipment is, each with its name, how many assets have it and what it does to where the equipment is](/img/screenshots/business-asset-statuses.png)

On **Settings > Asset statuses**, each change is saved as you make it, and the status says **Saved**:

- Change a status's name by typing in its box, then press Enter or click away. A status has to have a name.
- Drag a status by its handle to change the order. Assets just added to a project are in the first status, marked **Assets start here**, until they're given another.
- Choose what each status does to where the equipment is:
  - **Doesn't move the equipment**
  - **Leaves the warehouse**: the asset is out on the project
  - **Returns to the warehouse**: the asset is back at its home location
  - **Moves to a location**: the asset moves to the location you choose. It's saved once you've chosen one.
- To add a status at the end, type its name in **New status** and click **Add status**.
- To delete a status, click its trash button. If any assets have it, on current or archived projects, choose another status to move them to. This changes only their status, not where the equipment is recorded as being. Deleting the first status puts assets that haven't been given one yet in the next. You can't delete your only status while assets have it.
- Each status shows how many assets on current projects have it, and how many more on archived ones.

The headings in the list, such as **In the warehouse** and **Out on the job**, show where the equipment is at each step. They come from what the statuses do, and change as you change them.

A warning at the top points out two statuses with the same name, and when no status leaves the warehouse, or one leaves but none returns.

Holds on an asset can stop it reaching a status that leaves the warehouse, or going past one, unless it ends on a status that returns it to the warehouse.

## Calendar settings {#calendar-settings}

**Settings > Calendar** changes the calendars across AnthroRMS, such as the [business calendar](./business-utilities#calendar) and the one on the dashboard. Calendar subscriptions (iCal) and the mobile app aren't affected.

- **Show Project Statuses with Project Name** puts each project's status before its name.
- **Show SubProjects on calendars** shows sub-projects as their own entries.
- **Use Custom Week Labels** uses your week labels (below) instead of week numbers.
- **Default Calendar View**: Month, Week, Day or List view. On phones calendars open in a list of the next four weeks instead, and anyone who picks another view on a calendar gets that one on their device.

Click **Save**. The last two don't apply to asset calendars.

### Week labels

Calendars number weeks by the week of the year. To label them yourself, for example by the weeks of a school term, fill in **Week Labels**:

1. For each week, choose the **Week Start Date** and type its **Week Label**. **Add Row** adds a week, and **Add next 3 months** adds 13 weeks after the last one, labeled "Week 1" to "Week 13".
2. Click **Save**.
3. Turn on **Use Custom Week Labels** above.

## Finance {#finance}

**Settings > Finance** sets:

- **Payment due**: how many days after a project's last date its payment is due (30 to start with). After that, anything still owed on a won project is past due. A project can have its own due date instead, set on its Finance tab. See [Receivables](./receivables).
- **Financial year starts in**: the month the reports' financial years start in.
- **Depreciate assets over**: how many months an asset with a purchase cost takes to depreciate to nothing in the profit & loss, unless the asset has its own period. See [Reports](./reports#how-the-figures-are-worked-out).
- **Default labor markup**: the percentage over cost that new crew on a project start with. Entering what someone costs then [prices them for the client](../projects/crew#pricing). Leave it empty for none. Changing it doesn't change crew already on projects.

### Vendor payments for taxes {#vendor-payments}

Many countries ask businesses to report who they paid over a certain amount, as the US does with the 1099. These set up the [report that lists them](./reports#vendor-spend). Ask your accountant what applies to you.

- **Report name**: what the report is called. Left empty, it's "1099 candidates" if your business's [region](#basic-settings) is the United States, and "Vendor payments report" otherwise.
- **List who was paid at least**: the amount the report starts with, in your business's currency. Left empty, it's 600. Whoever runs the report can type another amount.
- **Purchase orders that count**: labor and services to start with. You can add subrentals and goods, or leave any out, but at least one has to count. Payments that aren't for a purchase order always count.
- **Reporting year starts in**: the first month of the report's years, January to start with. It's separate from your financial year. Choose April for years from April to March.

Click **Save**.

## Rate card {#rate-card}

**Settings > Rate card** lists the crew roles your business often books and what they're charged at, so nobody has to remember them. Choosing a role for [crew on a project](../projects/crew#rate-card) fills in its rates.

Click **Add a role**, or a role's pencil to change it:

- **Role**: its name, such as "Lighting operator".
- **Cost** and **Client price** per **hour**, **day** and **week**. Leave out any you don't use. With a cost and no price, crew are priced with your **Default labor markup**.
- **Overtime rules**: your usual rules, none, or rules for this role alone.

Drag a role by its handle to change the order they're offered in, or click its bin to delete it. Crew already on projects keep the rates they were given.

Costs, here and in the overtime rules, are only shown to people with the **Finance - Payments Ledger: View** permission.

### Overtime rules {#overtime}

Under the roles are your usual rules for crew charged by the hour. **AnthroRMS comes with no overtime rules.** They differ between states and union agreements, and it doesn't know which apply to you, so enter your own. Leave a rule empty to switch it off.

- **Overtime after** and **Overtime is**: after how many hours in a shift overtime starts, and what the hourly rate is multiplied by, such as 1.5.
- **Second rate after** and **Second rate is**: the same for longer shifts, such as 2 for double time.
- **Weekly overtime after** and **Weekly overtime is**: after how many hours in a person's week weekly overtime starts, such as 40, and what the hourly rate is multiplied by.
- **Charge weekly overtime to the client**: tick this for the client to pay for weekly overtime. Otherwise it only raises what crew cost you.
- **Minimum call**: the fewest hours a shift is charged for.
- **Meal penalty cost** and **Meal penalty price**: what each missed meal costs you, and what the client pays for it.

- **Weeks start on**: the day your week starts, for weekly overtime. It's the same for the whole business.

Overtime and the second rate count the hours in each shift, and multiply both what crew cost and what the client pays. Weekly overtime counts a person's regular hours over the week, on all your projects. See [how they're counted](../projects/crew#weekly-overtime). Each amount is rounded to the nearest cent.

Click **Save**. Changing the rules, or the day weeks start on, doesn't change crew already on projects until they're next edited. See [Overtime, minimum calls and meal penalties](../projects/crew#overtime).

## Documents {#generated-documents}

**Settings > Documents** controls how quotes, invoices and delivery notes look and what they say. See [Document settings](./document-settings).

## Categories {#categories}

Every asset type belongs to a category, and every category to a group. AnthroRMS comes with a set of groups and categories, and you can add your own. You need permission to view categories; adding, editing and deleting each need their own permission.

On **Settings > Categories**:

- **+ Group** adds a group, with a **Name** and **Icon**. A group is only listed once it has a category in it.
- **+ Category** adds a category, with a **Name**, **Icon** and **Category Group**.
- The button beside a category lists its assets.
- Your own groups and categories can be edited and deleted; the built-in ones can't. A deleted category isn't removed until every asset type in it has been moved to another category, and deleting a group deletes its categories.

## Manufacturers {#manufacturers}

**Settings > Manufacturers** opens the list of manufacturers. It's in the settings menu for people who can add or edit manufacturers. See [Manufacturers](../assets/manufacturers).

## Cable colours {#cable-colours}

**Settings > Cable colours** gives a color to each cable length, to match the colored tape or labels your business uses. For each length, type the **Length** and pick its **Colour**; **Add Row** adds another. Click **Save**.

When you print asset barcode labels with the length shown, the label is colored for the asset's length (its first custom field, when that's a whole number). See [Asset barcodes](../assets/asset-barcodes).

## Reprocess images {#reprocess-images}

**Settings > Reprocess images** resizes pictures of assets and asset types that are already stored, or removes a plain background from them, the same way the uploader does for new pictures. It's in the menu for people who can add files to assets or asset types and delete files, when file storage is on.

1. Under **What to do**, choose a size to resize to, or **Remove plain background** (and, if you like, **Also clear enclosed gaps**, such as the middle of a coiled cable).
2. Under **Pictures to show**, narrow the list by **Kind**, by **Longest side larger than** or by **File larger than**.
3. Tick the pictures to change (**Select all shown** ticks every one listed).
4. Click **Reprocess selected**.

Pictures are done one at a time in your browser, so keep the page open until it finishes; **Stop** stops it. A picture is only replaced if something changes, and its original is deleted once the replacement is saved. A replacement is a new file, so links to a picture marked **Shared** stop working.

## Pages {#pages}

The **Pages** group has **CMS pages**, for pages your business writes for its users, and **Dashboards by role**, for the dashboard each role group sees. See [CMS pages](../cms/cms-pages) and [Custom dashboards](../cms/custom-dashboards).
