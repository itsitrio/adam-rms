---
sidebar_position: 33
title: Business Settings
---

# Business Settings

## Finding a setting
---
Open **Settings**, under **BUSINESS** in the side menu. Every settings page has the settings menu down its left, grouped into Business, People & access, Projects, Money & documents, Assets and Pages, so you can move from one to another without going back. Type in **Find a setting** at the top of the menu to narrow it down, and press Enter to open the first match. For example, the business's two-step verification policy is under **Security**, payment terms, the financial year and depreciation under **Finance**, and signup codes and trusted domains under **Joining**. On a phone or a small tablet the menu is a drop-down at the top of the page.

You only see the sections your role lets you open. If you can't open any, **Settings** isn't shown in the side menu.

## Business Profile {#basic-settings}
---
**Settings > Business profile** covers your business's details. The other sections of the settings menu cover the rest, as listed below.

:::note Permissions Required
BUSINESS:BUSINESS_SETTINGS:VIEW  
BUSINESS:BUSINESS_SETTINGS:EDIT  
:::

![Business Profile](/img/tutorial/businesses/settings-basic.png)
*Business Settings*

The settings include:
- Business profile:
  - Name
  - Address 
  - Email Address
  - Phone Number
  - Website
- Business Logo
- Email Header
- Region - how dates, times and numbers are written (for example "Jan 31, 2030 3:30 PM" in the United States, "31 Jan 2030 03:30pm" in the United Kingdom), and which day weeks start on in calendars and date pickers. Quotes, invoices, emails and other documents always use the business's region; each person can choose their own region for their own screens on their [account page](../account.md#region). Choosing a region also picks its usual mass unit, which you can change before saving. A new business starts in the region its currency suggests, and businesses from before regions existed start in the United Kingdom, which writes dates as the app always did.
- Mass unit - whether masses are shown and entered in kilograms or pounds
- Quotation and Invoice Footers - notes on the bottom of all generated quotes and invoices (**Settings > Documents**)
- Generated Documents - see [below](#generated-documents) (**Settings > Documents**)
- Finance - see [below](#finance) (**Settings > Finance**)
- Cable length colours - assign a colour to each length for ease of identification (**Settings > Cable colours**)
- Asset Statuses - used for asset dispatch
- Calendar Settings - configure how calendars are displayed across the dashboard

### Requiring two-step verification

:::note Permissions Required
BUSINESS:SETTINGS:EDIT:REQUIRE_MFA
:::

Turn on **Require two-step verification** in **Settings > Security** to make everyone in your business who logs in with a password set up [two-step verification](../account#two-step-verification) (an authenticator app or a passkey). Users who haven't are shown a page to set it up when they next open AnthroRMS, and can't carry on until they have. This includes you. The page shows how many of your users still need to set it up.

Users who log in with Google or Microsoft, and the mobile app, aren't affected. If a user belongs to more than one business, they have to set it up if any of their businesses requires it.

**Remembered devices** sets how long this business accepts a device a user has asked not to be asked for a code on: 30 days (the most a device is remembered for), 7 days, or always ask for a code. It's checked against the business the user is in, so a user who moves into this business from one that accepts their device for longer is asked for a code then.

## Finance
---
**Settings > Finance** sets:

- **Payment due** - how many days after a project ends its payment is due (30 to start with). Anything still owed on a won project after that shows as past due.
- **Financial year starts in** - the month the reports' financial year periods start in.
- **Depreciate assets over** - how many months an asset with a purchase cost takes to depreciate, unless it has its own.

## Generated Documents
---
**Settings > Documents** controls how quotes, invoices and delivery notes are generated. Its settings are on five tabs: **Look & layout** for what every document shares, a tab each for **Invoice**, **Quote** and **Delivery note**, and **Wording**. One **Save** at the bottom saves every tab. **Preview** shows one of your projects' documents with the settings as they are, before anything is saved - beside the settings on a wide screen, otherwise over the right of the page - and it shows the document whose tab you are on.

On **Look & layout**:

- **Page size** - A4 or US Letter.
- **Dates and times** - how they are written, such as "31 Jan 2030" or "Jan 31, 2030", and 12 or 24 hour times. "As the business's region writes them" follows the business's [region](#basic-settings); changing the region also moves documents still using the old region's formats onto the new one's.
- **Logo** - left, centre or right, and small, medium or large.
- **Accent colour** - used for the heading bands and a rule under the title.
- **Running header and footer** - the text at the top left (your business's name by default) and bottom right of each page, and whether they are shown on the first page too.
- **Cover page** - what the cover page shows, and how its text is aligned.

On each document's own tab:

- **What it is called** - for example, a delivery note can be called a "Manifest", or a quotation an "Estimate". The name is used on the PDF and on the buttons that create it.
- **Reference** - what is printed as its reference. `{project}` is the project's number and `{version}` counts up each time the document is generated, so `INV-{project}-{version}` gives "INV-1042-2".
- **Opening text** - a paragraph at the start of the document.
- **Cover page text** - printed on the cover page, when one is asked for. Tick **Cover Page** when creating a document to start it with a page showing your logo, the project, who it was prepared for and by, the date and this text. Save that as a default to have one on every quote, say.
  The cover page can instead show only your logo and your text, aligned as you choose. The cover page text, opening text and footers can be formatted (click **Formatting help** beside each box): `# Heading`, `## Smaller heading`, `**bold**`, `*italic*`, `- list item`, `---` for a line, `===` to start a new page, and an empty line between paragraphs. `{project}`, `{client}`, `{business}`, `{manager}`, `{managerEmail}`, `{document}`, `{date}`, `{number}` and `{reference}` are swapped for the project's details.
- **Signature line** - a line to sign and date at the end, with the label you give it, such as "Accepted by".
- **Parties printed** - which of the bill-to client, ship-to client and carrier are named at the top.
- **Footer** - printed at the end of the document. The preview shows the quote and invoice footers as they were last saved.
- **Mail payments to** (invoices only) - which of your addresses invoices say to send payments to.

On **Wording**, any of the words printed on the documents ("Our Reference", "Equipment", "Grand Total" and so on) can be changed.

### Default options
When creating a document from a project, a preview beside the options shows it as you tick and untick them. To keep a set of options for next time, click **Save these options as my default** - or, with permission to edit the business's settings, **Save these options as the default for everyone**. Defaults are saved separately for quotes, invoices and delivery notes; your own go on top of the business's.

## Calendar Settings
---
Calendar settings allow you to customize how calendars are displayed across the AnthroRMS dashboard.

:::note Permissions Required
BUSINESS:BUSINESS_SETTINGS:VIEW
BUSINESS:BUSINESS_SETTINGS:EDIT
:::

The Calendar Settings page includes:
- **Show Project Statuses**: Displays the status of each project alongside its name on the calendar.
- **Show SubProjects**: Choose whether to display subprojects as individual entries on the calendar.
- **Default Calendar View**: Set the default view (Month, Week, Day, or List) for the business calendar.
- **Custom Week Labels**: Enable or disable the use of custom labels for weeks.

### Week Labels
Calendars across AnthroRMS usually use the week number of the year as the week number, but this can be overwritten on a week-by-week basis.

![Week Labels](/img/tutorial/businesses/settings-weekLabels.png)

The date of each label can be any date in the required week. If two labels for the same week are found, the one lower in the list will be used.

## Public Site
---
AnthroRMS supports provides a number of widgets to business, to allow information about business assets to be shared publicly.  
For example, this can be used to show a list of vacancies for crew roles.

:::note Permissions Required
BUSINESS:BUSINESS_SETTINGS:VIEW  
BUSINESS:BUSINESS_SETTINGS:EDIT  
:::

![Public site settings](/img/tutorial/businesses/settings-publicSite.png)
*AnthroRMS public site settings*

Currently, there is one widget available:

- **Crew Vacancies** - This shows a list of crew roles that are currently vacant.

You can enable different pieces of information to be shared from the Public site settings page for each of these widgets.

## Project Types
---
Project types are a way to change what elements of [Projects](./../projects/overview) are available to each project. AnthroRMS provides a “Full Project” by default which has all elements enabled.

:::note Permissions Required
PROJECTS:PROJECT_TYPES:VIEW  
PROJECTS:PROJECT_TYPES:CREATE  
PROJECTS:PROJECT_TYPES:EDIT  
PROJECTS:PROJECT_TYPES:DELETE  
:::

![Custom project types](/img/tutorial/businesses/settings-types.png)
*Project types*

Each Project is split into the following sections that can be enabled or disabled on a Project Type basis:
- Finance - Should asset charge calculations occur, and is billing enabled.
- Files - Can projects have files associated with them
- Assets - Assign assets to projects
- Client Assignment - Is this project associated with a client or an internal event.
- Venue - Associate a venue with this project.
- Notes - Use notes and comments in the project
- Crew - Use Crew assignment and recruitment in this project.

## Project Statuses
---
Project statuses allow you to track the progress of a project. You can define custom statuses to fit your business workflow.

:::note Permissions Required
PROJECTS:PROJECT_STATUSES:VIEW
PROJECTS:PROJECT_STATUSES:CREATE
PROJECTS:PROJECT_STATUSES:EDIT
PROJECTS:PROJECT_STATUSES:DELETE
:::

Each project status has the following properties:
- **Name**: The name of the status (e.g., Draft, Confirmed, Cancelled).
- **Description**: A short description of what the status means.
- **Icon**: An icon to represent the status in lists and calendars.
- **Colours**: Custom foreground and background colours for the status label.
- **Release Assets?**: If enabled, assets assigned to projects with this status are released and become available for other projects. This also removes the project from calendars and releases assigned crew.
- **Pipeline Stage**: Where projects with this status are in the sales pipeline - **Lead**, **Opportunity**, **Won**, **Lost** or **Cancelled**. Only Won projects count towards revenue (on an asset's page, and on the [receivables report](../projects/finance#receivables)); Leads and Opportunities are shown as the pipeline, and Lost and Cancelled projects never count. A new status starts as a Lead. The default statuses are set up for you: Added to RMS and Targeted are Leads, Quote Sent is an Opportunity, Confirmed through Closed are Won, and Cancelled and Lead Lost are Cancelled and Lost.

## Asset Statuses
---
Asset statuses are used to track individual assets during a project, particularly during the dispatch and return process.

:::note Permissions Required
BUSINESS:BUSINESS_SETTINGS:VIEW
BUSINESS:BUSINESS_SETTINGS:EDIT
:::

Each asset status includes:
- **Name**: The name of the status (e.g., In Warehouse, Dispatched, On Site, Returned).
- **Description**: A short description of the status.
- **Rank**: The order in which statuses appear.
- **Availability**: Whether assets with this status are considered available or unavailable for other projects.

## Custom Categories
---
All Assets have an associated category that groups assets. AnthroRMS comes with 29 sub-categories by default, but you can add new subcategories on a business basis.

:::note Permissions Required
ASSETS:ASSET_CATEGORIES:VIEW  
ASSETS:ASSET_CATEGORIES:CREATE  
ASSETS:ASSET_CATEGORIES:EDIT  
ASSETS:ASSET_CATEGORIES:DELETE  
:::

![Custom asset categories](/img/tutorial/businesses/settings-category.png)
*Asset Categories*

All subcategories have:
- A Name
- An Icon ([AnthroRMS uses the Font Awesome Icon Set](https://fontawesome.com/v5.15/icons?d=gallery&p=2&m=free))
- A parent Category.

If you want to add a new parent category, please contact AnthroRMS support.
