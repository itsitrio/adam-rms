---
sidebar_position: 3
title: Dashboard & Navigation
help_for: [index.php]
---

# Dashboard and navigation

The dashboard is the first page you see after logging in. It's made of widgets, small cards that each show one thing, and you can arrange them however suits you.

![The dashboard of Wrenfold Stage Rentals, Inc.: a pinned notice about holiday hours across the top, then three widgets side by side: "Today" with what goes out, starts and ends today, "Going out and coming back" in the next 7 days, and "Needs attention" with quotes awaiting a reply and booked kit with open maintenance.](/img/screenshots/dashboard.png)

## Widgets

These are the widgets you can put on your dashboard. You only see the ones your role allows.

| Widget | What it shows |
|--------|---------------|
| **Pinned notice** | A short message from your business, the same for everyone in it |
| **Quick actions** | Buttons for New project, New asset, Scan a barcode, New client, New maintenance job and Crew vacancies |
| **Today** | Projects that start, end, go out or come back today, and maintenance due today |
| **My projects** | Current and upcoming projects you manage or are crew on |
| **Going out and coming back** | Projects whose kit leaves or returns in the next 7 days |
| **Needs attention** | Overdue returns, quotes awaiting a reply, and booked kit with open maintenance |
| **Money owed** | What clients owe and what's overdue, as on the Receivables page |
| **Purchase orders** | How many purchase orders you're still waiting for, subrentals to give back and overdue, and old drafts |
| **Vendor bills** | Bills to approve, overdue and due in the next 7 days, and what has been received but not billed, with their amounts |
| **My shifts and crew vacancies** | Your upcoming crew roles, and vacancies you could apply for |
| **Assets** | The total value and mass of your assets |
| **Storage usage** | How much file storage your business has used |
| **Users** | How many users your business has |
| **Maintenance jobs outstanding** | How many maintenance jobs are open |
| **My maintenance jobs** | Maintenance jobs assigned to you |
| **My calendar** | The projects you're crew on |
| **Project calendar** | Every project in your business (see [Calendar](./calendar)) |

The project widgets need permission to view projects, **Money owed** needs permission to view the payments ledger, **Purchase orders** and **Vendor bills** need permission to view those, and **Assets**, **Storage usage**, **Users** and **Maintenance jobs outstanding** need permission to view the business's statistics.

**Assets**, **Storage usage**, **Users** and **Maintenance jobs outstanding** are small tiles: a figure with a label under it. Choose a tile to open its page (the assets list, the users list or maintenance jobs), if your role lets you see it.

Until you or your business arrange it, the dashboard shows Assets, Storage usage, Users and Maintenance jobs outstanding in a row, then My maintenance jobs and Project calendar. My calendar isn't on it to start with, but you can add it, like the other widgets.

Each line of the **Purchase orders** and **Vendor bills** widgets opens the list of the same ones.

## Arrange your dashboard

![The dashboard being edited: a bar at the top with "Add a widget", "Save as default for the business", "Cancel" and "Save", and above each widget a drag handle, its name, up and down arrows, a width menu and a remove button.](/img/screenshots/dashboard-edit.png)

1. Choose **Edit dashboard** at the top right of the dashboard.
2. Change what you like:
   - **Move** a widget by dragging its handle (the dots to the left of its name), or with its up and down arrows.
   - **Resize** it with its width menu: A quarter, A third, Half, Two thirds or Full width. On a phone a quarter is half the screen, so two tiles sit side by side, and every other widget is full width.
   - **Remove** it with its **×** button.
   - **Add** one with **Add a widget**, then choose it from the list. It shows its contents once you save.
3. Choose **Save**, or **Cancel** to put things back as they were.

Your arrangement is yours alone, and it's kept separately for each business you belong to. To go back to your business's default, choose **Edit dashboard**, then **Reset to default**.

A widget you removed with its **×** on the business **Stats** page stays off your dashboard, even if you add it here, until you add it back on the Stats page.

### Set the default dashboard for your business

If you can edit your business's settings, you can choose what people see before they arrange their own dashboard:

1. Choose **Edit dashboard** and arrange the dashboard the way you want it.
2. Choose **Save as default for the business**.
3. Under **Who it's for**, choose **Everyone in the business**, or **Only the role** and a role. A role's default is used before the one for everyone.
4. Choose **Save as default**.

People who have arranged their own dashboard keep theirs. Each person only sees the widgets they're allowed to. To stop using a default, choose it under **Who it's for** and choose **Remove this default**.

### Change the pinned notice

If you can edit your business's settings, the **Pinned notice** widget has a **Change notice** button. Type a message of up to 1,000 characters and choose **OK**; everyone with the widget on their dashboard sees it. Clear the text to remove it.

:::tip
A business can show a [custom dashboard](./cms/custom-dashboards), a CMS page, in place of this one for some or all of its roles.
:::

## The top bar

From left to right:

- **☰** shows or hides the menu down the left. While a server administrator is viewing AnthroRMS as another user, **Back to Admin** sits next to it.
- **Search** looks through projects, clients, locations, people and pages. See [Search](./search/search.md). On a phone, the bar shows the page's name, and the magnifying glass opens the search box over the bar; close it with **×** or Escape.
- **?** opens the help for the page you're on. On a phone it's in the account menu.
- **Your picture**, with the name of the business you're in beside it on a tablet or computer, opens the account menu.

### The account menu

- **Your account** opens [your account](./account).
- **Switch business** lists your businesses, with a tick by the one you're in: choose another to move into it. It also lets you join a business or create one. See [Getting started](./getting-started#switch-between-businesses).
- **Switch to …** moves between the light and dark versions of your theme. **All themes** opens [Appearance](./account#appearance) on your account page.
- **Log out** is last. While a server administrator is viewing AnthroRMS as another user, it isn't shown: use **Back to Admin** instead.

### The bar at the bottom on phones

On a phone, a bar along the bottom of the screen takes you to the **Dashboard**, **Assets**, **Projects** and the barcode scanner (**Scan**), and **More** opens the menu down the left. The section you're in is highlighted. You only see the items your role allows. You can [choose the four places yourself](#arrange-your-menu).

## The menu

The menu down the left takes you everywhere else. You only see the items your role allows.

- **Your name** at the top opens [your account](./account).
- **Dashboard** and **[Calendar](./calendar)**.
- **ASSETS**: [Assets](./assets/assets.md), [New Asset](./assets/new-assets), [Import Assets](./assets/asset-import), [Groups](./assets/asset-groups), [Locations](./business/locations), [Maintenance](./assets/maintenance) and [Barcode Scanner](./assets/asset-barcodes).
- **BUSINESS**: [Clients](./business/clients), [Payments](./business/ledger), Receivables, [Reports](./business/reports), Stats and [Settings](./business/business-settings).
- **TEAM**: [Crew Vacancies](./projects/crew) and [Training](./training/training.md).
- **PROJECTS**: [New Project](./projects/projects.md), All Projects, then each project that isn't archived. A project's icon is in its status's color: its status's own icon if it has one, a star if you manage the project, or a circle. A project with sub-projects opens to show them.
- **PAGES**: your business's [CMS pages](./cms/cms-pages), if it has any in the menu.
- **HELP**: this guide, and **Support** if your installation has a support link.
- **SERVER ADMIN**: for people who look after the installation.

That's the menu as it comes. You can arrange your own, and your business may have arranged one for you.

## Arrange your menu

![The menu being edited on a computer: Save and Cancel at the top right, each section as a box of its own side by side, with its heading and its links, each with dots to drag it by, arrows and a hide button. On the right are Hidden, List of projects and Bottom bar on phones.](/img/screenshots/sidebar-edit.png)

1. Choose **Edit sidebar** at the bottom of the menu. On a phone, open the menu with **More** first.
2. Change what you like:
   - **Move** a link by dragging its dots, or with its up and down arrows. A link moved past the end of its section goes into the next one.
   - **Hide** a link you don't use with its crossed-out eye, or by dragging it to **Hidden**, where its eye brings it back.
   - **Rename** a section by typing over its heading. Leave the heading empty for a section with none.
   - **Move** a section by its dots or arrows, and remove one with its **×**: its links join the section before it.
   - **Collapse** a section with the button beside its heading. It then shows as only its heading until you choose it, and opens by itself when you're on one of its pages.
   - **+ Section** adds a section at the end, to drag links into.
   - **+ Link** adds a link of your own (see below).
3. Choose **Save**, or **Cancel** to put things back as they were.

On a computer the editor fills the window, with every section side by side and **Hidden** and the other choices on the right.

On a tablet, a phone or a narrow window it stays inside the menu, folded up to keep it short:

![The menu being edited inside the sidebar: Save and Cancel at the top, the first section open with its links, the other sections each folded to a line with the number of links in it, then Hidden, List of projects and Bottom bar on phones folded under their headings.](/img/screenshots/sidebar-edit-compact.png)

- One section shows its links at a time. Choose the arrow at the end of another section's line to open it instead. The number beside it is how many links it has.
- Drag a link onto a folded section to put it at that section's end.
- **Hidden**, **List of projects** and **Bottom bar on phones** open from their headings.
- With a mouse, a link's buttons show when you point at it.

Your menu is yours alone, and it's kept separately for each business you belong to. To go back to your business's default, choose **Edit sidebar**, then **Reset to default**.

Hiding a link only tidies it away. It doesn't change what you can open: the page is still there from search, from other pages and from its address. In the same way, a link shows only if your role lets you open its page, wherever it's been put.

When a new version of AnthroRMS adds a page, its link appears at the end of the section it belongs to, even in a menu you've arranged.

### Start from a ready-made menu

Instead of arranging everything by hand, choose one under **Start from** in the editor, then change whatever doesn't suit you:

| Menu | What it shows |
| --- | --- |
| **Everything** | Every link, as a new business has it. |
| **Warehouse** | The barcode scanner, assets, maintenance, locations and groups first, then projects. |
| **Crew** | The projects you manage or crew, crew vacancies and training. |
| **Project manager** | Projects first, then clients, crew vacancies and documents, then assets. Payments, receivables and reports are in a section that starts collapsed. |
| **Office and finance** | Money coming in, money going out and reporting. Assets and projects are in sections that start collapsed. |

Each also sets the list of projects and the bottom bar on phones to suit. Everything else goes to **Hidden**, where its eye brings it back. Links of your own are kept, at the end of the first section.

Choosing one only fills the editor: nothing changes until you choose **Save**, and **Cancel** puts your menu back as it was. As always, you only see the links your role lets you open.

### Add a link of your own

![The "Add a link" box: a name, an address, a grid of icons to choose from, and "Open in a new tab".](/img/screenshots/sidebar-link.png)

A link of your own can open any page here, such as a search you run often or one project, or any other website.

1. Open the page you want, and copy its address from your browser's address bar.
2. Choose **Edit sidebar**, then **+ Link**.
3. Give it a **Name**, paste the **Address**, and choose an **Icon**. Tick **Open in a new tab** if you'd like it to.
4. Choose **Add link**. It's added to the first section: move it where you want it, then choose **Save**.

Change a link of your own with its pencil, and delete it with its trash can.

### The list of projects

The projects listed in the menu are one item, **List of projects**, which you can move or hide like a link. While it's shown, the editor has two choices under **List of projects**:

- **Show**: **Every project**, or **Only ones I manage or crew**.
- **At most**: how many to list. Leave it empty for all of them. When there are more, a last line says how many and opens All Projects.

Your business's [CMS pages](./cms/cms-pages) are one item too, **CMS pages**.

### The bar at the bottom on phones {#bottom-bar-places}

Under **Bottom bar on phones**, choose up to four places for the [bar at the bottom](#the-bar-at-the-bottom-on-phones), or **Nothing** to leave a place empty. **More** is always last.

### Set the default menu for your business

If you can edit your business's settings, you can choose the menu people see before they arrange their own:

1. Choose **Edit sidebar** and arrange the menu the way you want it, links of your own and the bottom bar included.
2. Choose **Save as default for the business**.
3. Under **Who it's for**, choose **Everyone in the business**, or **Only the role** and a role. A role's default is used before the one for everyone.
4. Choose **Save as default**.

People who have arranged their own menu keep theirs. Each person only sees the links they're allowed to. To stop using a default, choose it under **Who it's for** and choose **Remove this default**.

Saving a default doesn't save your own menu: choose **Save** as well if you want to keep it for yourself, or **Cancel** to leave yours as it was.

## Related pages

- [Calendar](./calendar)
- [Your account](./account)
- [Custom dashboards](./cms/custom-dashboards)
