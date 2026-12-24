---
sidebar_position: 1
title: Projects
help_for: [project/list.php, project/new.php]
---

# Projects

A project is a job: a show, an event, a dry rental. It brings together the client, the venue, the dates, the equipment you send, the crew and the money. Every project has dates, so AnthroRMS knows where your equipment and people are, and stops an asset being booked on two projects at the same time.

To see projects at all you need the **Projects: View** permission.

## Finding a project

Projects that aren't archived are listed under **PROJECTS** in the sidebar, in the order their equipment goes out. A project with sub-projects opens out to show them. The icon beside each one is colored by the project's status:

- a **star** is a project you manage, and a **circle** is one someone else manages;
- in a project with sub-projects, a **sun** is the parent project (solid if you manage it);
- a status can have its own icon, which is shown instead.

The colors and icons are set on your business's [project statuses](../business/business-settings), so they're whatever your business has chosen.

To see all of them, with their dates, clients and money, click **All Projects** in the sidebar.

## The projects list

The **List**, **Table** and **Board** buttons at the top show the same projects in three ways. The one you choose is remembered in your browser for next time. In each of them, click a project's name to open it.

- **List** groups projects by when they are: **Happening now**, **Next 30 days**, **Later**, **No dates yet**, **Recently finished** (ended in the last 30 days) and **Earlier**. What's coming up starts with the soonest, and what's over with the latest. A date a week or less away is highlighted. On a phone, each project is one item; tap it to open the project.
- **Table** has one line for each project. Click a column heading to sort by it, and again to sort the other way. The last line adds up **Total**, **Paid** and **Balance** for every project that matches your filters, not only the ones on the page.
- **Board** has a column for each of your business's [project statuses](../business/business-settings). A project on a sub-status is in the column of the status it belongs to, and its card says which sub-status it's on.

The colored square beside a name is the project's [type](../business/business-settings#project-types), if your business has given it a color. Point at it to see the type's name.

### Payments

**$25.00 of $100.00** means $25.00 has been paid of a total of $100.00, with what's still due beside it. A project with nothing charged on it says **No charges yet**. Money isn't shown for a project whose type doesn't use finance.

A project with sub-projects shows a button with how many it has, such as **2 sub-projects**. Click it to see them. The money shown for the parent project includes its sub-projects'.

### Finding and filtering projects

- **Search** finds projects by name, client or number (**44** or **#44**). If it finds a sub-project, its parent is listed and opened to show it.
- **Type**, **Client** and **Manager** each show only the projects of the one you choose. A project is also shown if one of its sub-projects is of the type. On a phone they're behind the **Filters** button.
- The **status** buttons, on the List and Table, show how many projects are on each status. Click one to see only those.
- **Active** and **Archived** switch between the projects in use and the ones you've archived. The Board only has active ones.

The filters in use are shown as chips; click one to remove it. The list can also open with a filter already on, for one client from the [client's page](../business/clients), or for one venue from [Locations](../business/locations).

The Table also has quick views above it:

- **Upcoming**: projects that haven't ended, soonest first.
- **Unpaid balances**: projects with something left to pay, archived ones included, largest first.
- **My projects**: the ones you manage.
- **Everything**: archived projects too, marked **archived**.

### Choosing the Table's columns

Click **Columns** above the Table, tick the ones you want and click **Apply**. The number and name are always shown. **Type** and **Manager** are off until you turn them on. **Reset** brings back the usual columns. Hiding the column the Table is sorted by doesn't change the order; a note under the Table says what it's sorted by.

Your choice stays while you sort, filter and change pages. To keep it for next time, save it as a view.

### Saved views

A saved view keeps the page as it is now under a name: List, Table or Board, the filters in use, the sorting and the columns. Your saved views are yours alone unless you share them.

1. Set the page up the way you want it.
2. Click **Saved views**, then **Save as new view**.
3. Give it a name and click **Save**.

To open one, choose it from **Saved views**. The ones that are a Table are also beside the quick views above it. While the page matches a saved view, the button shows that view's name. If you then change something, it says **changed**, and **Save changes** in the menu updates the view. **Clear to all projects** takes you back to the page with no filters.

Click the pencil beside a view to rename it, change the options below or delete it.

- **Open this when I open Projects**: **All Projects** in the sidebar then opens this view instead of the usual page. You can have one in each business. Everything on the page still works as normal, and links to one client's or venue's projects aren't affected. Clear the box to go back to the usual page.
- **Share with everyone in the business**: everyone who can see projects gets the view in their **Saved views** menu, under **Shared views**. You need the **Business Settings: Edit** permission. Only you, or someone with that permission, can change or delete it. A filter on a manager stays on that person, whoever opens it.

You can't have someone else's shared view open by default. Open it and save it as a view of your own first.

### Changing a status on the Board

You need the **Projects: Edit - Status** permission. Drag a card to another column, or choose from its **Move to** menu. If the column has sub-statuses, you're asked which one. Sub-projects that follow their parent's status change with it. If the status can't be changed, because its equipment is now booked on another project for example, the card goes back and a message says why.

### Archiving from the list

A project that has ended, has nothing left to pay and is on a status that releases its assets has an **Archive** button beside its payments, if you have the **Projects: Archive** permission.

## Creating a project

You need the **Projects: Create** permission.

1. Click **New Project** in the sidebar, or on the projects list.
2. Fill in the form:
   - **Project Name** (required).
   - **Project Description**, if you want one.
   - **Project Manager** (required): someone in your business. They're the contact on quotes and invoices, and they're told about crew applications.
   - **Project Type** (required): decides which parts of the project page are used, such as assets, finance and crew. Your business sets these up as [project types](../business/business-settings#project-types), and can have one chosen for you to start with. Its description, if it has one, is under the box.
   - **Project Dates**: when the project happens. You can set these later.
   - **Parent Project**: choose one to make this a sub-project of it. See [Sub-Projects](./sub-projects).
3. Click **Save**. The new project opens.

![The Add new Project form, with Project Name, Project Description, Project Manager, Project Type, Project Dates and Parent Project](/img/screenshots/project-new.png)

A new project starts with the status its type starts projects with, or else the one your business marked **New projects start here**. Before you can add equipment, set the dates the assets are in use on the project page: see [The Project Page](./overview).

If your business has as many projects as its plan allows, the form is replaced by a message saying so.

## Archiving and deleting

Both are in the **More** menu on the project page.

- **Archive** takes a project, and its sub-projects, out of the sidebar. It moves to **Archived** on the All Projects list, and opens as normal. **Remove from Archive** brings it back. You need the **Projects: Archive** permission.
- **Delete** removes the project, and its sub-projects. You need the **Projects: Delete** permission. It can't be undone from the app, so archive a finished project instead.
