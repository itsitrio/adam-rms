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

To see every project, archived ones included, click **All Projects** in the sidebar.

![The Projects list, showing each project's number, title and dates, type, client, manager, amount outstanding, payments received and status](/img/screenshots/projects-list.png)

The list shows each project's type, client, manager, how much is still outstanding, how much has been paid and its status. Sub-projects are listed under their parent, marked ↳. Archived projects come last, under **Archived Projects**. Use the **Search projects** box at the top to find projects by name. On a phone, each project is one item showing its number, name and dates, with the client and status underneath; tap it to open the project.

You can also list one client's projects from the [client's page](../business/clients), or the projects at one venue from [Locations](../business/locations). The client or venue is then shown as a chip under the search box, and a search looks only at its projects; click the chip's **×** to see every project again.

To see only one [type](../business/business-settings#project-types) of project, choose it from the list beside the search box. A project is also shown if one of its sub-projects is of that type. If your business has given a type a color, it's beside the type's name.

## Creating a project

You need the **Projects: Create** permission.

1. Click **New Project** in the sidebar, or the **+** beside the search box on the projects list.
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

- **Archive** takes a project, and its sub-projects, out of the sidebar. It stays on the All Projects list, under Archived Projects, and opens as normal. **Remove from Archive** brings it back. You need the **Projects: Archive** permission.
- **Delete** removes the project, and its sub-projects. You need the **Projects: Delete** permission. It can't be undone from the app, so archive a finished project instead.
