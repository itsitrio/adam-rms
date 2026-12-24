---
sidebar_position: 2
title: The Project Page
help_for: [project/index.php]
---

# The Project Page

Open a project from the sidebar or the projects list. Its page has a row of tabs along the top, and opens on the first one, **Overview**.

![The overview of a project, with its status, dates, equipment, crew and money owed at the top, the action buttons, and the Client and delivery, People and Dates and pricing cards](/img/screenshots/project-overview.png)

## The tabs

Which tabs you see depends on the project's type (set by your business, see [project types](../business/business-settings)), what's on the project and your permissions. On a screen wide enough for them, every tab is in the row. On a narrower one, such as a phone or tablet, **Overview**, **Assets List**, **Documents** and **Finance** are in the row and the others are under **More** at its end. When you're on one of those, **More** shows its name.

| Tab | What it's for |
| --- | --- |
| **Overview** | The overview, described on this page |
| **Sub-Projects** | The project's sub-projects and their totals. See [Sub-Projects](./sub-projects) |
| **Add Assets** | Opens the assets page to add equipment. See [Assets on a Project](./assets) |
| **Assets List** | The equipment on the project. See [Assets on a Project](./assets) |
| **Asset Dispatch** | A board for picking and sending out equipment. See [Dispatching Assets](./dispatch) |
| **Quote Layout** | Every line of the project's quotes and invoices, and your own headings to put them under. See [Quotes, Invoices and Files](./documents#quote-layout) |
| **Documents** | Documents for the client and files for your team. See [Quotes, Invoices and Files](./documents) |
| **Finance** | Totals, payments and costs. See [Project Finance](./finance) |
| **Crew** | Who's working on it, and vacancies. See [Project Crew](./crew) |
| **Comments & History** | Comments, and a log of changes to the project |

## At a glance

The top card shows the project's type, name, description and status, then four boxes: **When** the project is, the **Equipment** on it (number of assets and their weight), the **Crew** and the money (the **Total**, how much is **still owed**, and where its [payment collection](./finance#payment-collection) is up to). Clicking a box opens its tab.

Banners above it warn you when:

- the project is **Archived**;
- **Assets not locked - assets are released**: the project's status releases its equipment, so other projects on the same dates can book it. Change the status before confirming with the client;
- an asset on the project has a maintenance job that blocks it from going out.

### Buttons

- **New Comment**: write a comment for the project's log, such as a change agreed with the client. Comments show on the overview and on the Comments & History tab. Anyone who can see the project can comment.
- **Change Status**: choose the project's status from your business's list, where [sub-statuses](../business/business-settings#project-sub-statuses) are under their heading. If the new status releases the project's equipment you're asked to confirm. If you move it back to a status that holds equipment and some of that equipment has since been booked on another project, you're shown the clashes and asked whether to take those assets off this project. Needs the **Projects: Edit - Status** permission.
- **Edit Name** and **Edit Description**: need the **Projects: Edit - Name** and **Projects: Edit - Description and Sub Projects** permissions.
- **More**:
  - **Assign Parent Project**, **New Sub-Project**, **Follow Parent Status** / **Stop Following Parent Status**: see [Sub-Projects](./sub-projects).
  - **Change Project Type**: needs the **Projects: Edit - Project Type** permission. If the project has something the new type doesn't include, such as notes or a venue, you're told what will be hidden and asked to confirm: it's kept, and shows again if you change the type back. Equipment, sales, subrentals, crew, purchase orders and payments have to be removed first. Retired types aren't offered.
  - **Archive** / **Remove from Archive** and **Delete**: see [Projects](./projects.md#archiving-and-deleting).

## Client and delivery

Who the project is for and where its equipment goes. The card shows only the client part or only the delivery part if that's all the project's type includes, and isn't there if it has neither. These pickers need the **Projects: Edit - Client** permission; without it you see what's been chosen. Each choice saves straight away, and the address and contact details printed on documents are shown underneath.

- **Client**: choose from your [clients](../business/clients), or click **Create Client** to add one (needs the **Clients: Create** permission).
- **Event brand**: the brand the event is run under, if the client has several. The list has the client's brands and your shared ones. **(manage)** opens the client's brands, and **New shared brand** adds one that any client can use.
- **Deliver to the venue**: turn this on to deliver to the project's venue. Documents then print the venue's address as the ship-to address.
- **Ship to (if not the client)**: a different client to deliver to, such as the production company working for your client. With **Deliver to the venue** on, this is called **On behalf of**: the delivery goes to the venue on behalf of this client (or of the project's client if you leave it as **Same as the client**).
- **Carrier**: the transport company, chosen from the [clients](../business/clients) and [vendors](../business/vendors#carriers) marked as carriers.
- **Waybill / tracking reference**: the carrier's reference for the delivery.
- **Our address (printed on documents)**: shown only when your business has addresses besides its main one. Choose which of your addresses the project is run from; quotes, invoices and delivery notes print it as yours.

## People

- **Project Manager**: who runs the project. Needs the **Projects: Edit - Lead** permission to change.
- **Shown on quotes, invoices & to crew as**: if the project manager has personas (another name and email they work under, set up on their [account page](../account)), choose which one the project shows. The project manager can change this on their own projects.
- **Crew**: the first few crew members, with a link to the Crew tab.

## Venue

The **Venue** is where the project happens, chosen from your business's [locations](../business/locations). Click **Create Location** to add a new one (needs the **Locations: Create** permission). The venue's address is shown underneath. Changing it needs the **Projects: Edit - Address** permission.

## Dates and pricing

You need the **Projects: Edit - Dates** permission to change these.

- **Dates**: when the project happens: the show, the event or the hire.
- **Dates assets in use** (**Delivery and collection dates** on project types without assets): when the equipment is out, usually from when it leaves your warehouse to when it's back, so it includes prep, travel and get-out. **Copy from Project Dates** fills these in from the project dates. You must set these before you can add assets, and they decide which assets are free: an asset can't be on two projects whose dates assets are in use overlap. If you change them so that some equipment clashes with another project, you're shown the clashes and asked whether to take those assets off this project.
- **Project duration for asset pricing purposes**: how many **Weeks** and **Days** to charge for. Each asset is charged its day rate for each day plus its week rate for each week. Normally this is worked out from the dates assets are in use, as a number of days. Enter your own figures and click **Save** to charge differently, for example a weekly rate for a long hire. **Sync to Project Dates** goes back to working it out from the dates.

## Comments & History

The **Comments** card on the overview shows the comments, newest first. The **Comments & History** tab also lists changes to the project, such as its name, status, manager, client and dates, who made them and when.

![The Comments & History tab, with three comments from team members grouped by day](/img/screenshots/project-comments.png)
