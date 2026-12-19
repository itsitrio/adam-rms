---
sidebar_position: 41
title: CMS Pages
help_for: [cms/list.php, cms/index.php, cms/edit.php, cms/stats.php, cms/log.php]
---

# CMS Pages

CMS pages are your business's own pages inside AnthroRMS: a crew handbook, venue notes, safety procedures, or anything else your team needs to look up. Each page is made of cards that you lay out on a grid, and AnthroRMS keeps every saved version and counts who has viewed it.

![The Crew handbook page, with Timesheets and Travel cards side by side and a full-width Kit care card below](/img/screenshots/cms-page.png)

## Viewing pages

Pages shown in the menu appear in the side menu under **PAGES**. A page with sub-pages opens out to list them. Anyone in your business can open a page, unless it is limited to certain roles (see [Page settings](#page-settings)).

Pages that are in the menu also appear in the AdamRMS mobile app.

## The list of pages

To see all your business's pages, go to **Settings** and choose **CMS pages** under **Pages**. You need the **CMS Pages: Create** permission.

![The CMS Pages settings page, listing the Crew handbook with its ID, icon, security, page URL and four views](/img/screenshots/cms-pages.png)

Each row shows the page's ID, icon, name, who can see it (**Security**), its address (**Page URL**) and how many times it has been viewed. Sub-pages are listed under their page. The buttons at the end of each row are:

- the chart, which opens the page's [viewing stats](#viewing-stats)
- the pencil, which opens the [page editor](#editing-a-page)
- the cog, which opens the page's [settings](#page-settings)
- the red box, which [archives](#archiving-a-page) the page

You need the **CMS Pages: Edit** permission for all but the first.

### Changing the order in the menu

Drag a page up or down by the handle at the start of its row. The side menu lists pages in this order. Sub-pages are always listed alphabetically under their page.

## Creating a page

1. On the CMS Pages list, click **+**.
2. Fill in the **Page Configuration** (see [Page settings](#page-settings)). Only **Name** is required.
3. Click **Save**.

The new page is empty until you add cards to it in the [page editor](#editing-a-page).

## Page settings

Click the cog next to a page to change its settings.

![The Page Configuration window for the Crew handbook, with its name, description, icon, Limit visibility to, Show in Navigation Menu and Sub-page of](/img/screenshots/cms-page-settings.png)

- **Name** and **Description**: the name is shown in the menu and at the top of the page.
- **Icon**: type to search for an icon, which is shown next to the name in the menu.
- **Limit visibility to**: choose one or more roles to show the page only to people with those roles. Leave it empty to show the page to everyone in the business. People with other roles can't open the page, even with its address.
- **Show in Navigation Menu**: whether the page is listed in the side menu (and the mobile app). A page that isn't can still be opened from its **Page URL**, for example from a link on another page.
- **Sub-page of**: put the page under another page in the menu. Only pages that are not themselves sub-pages can be chosen. A sub-page shows in the menu only if its page does.

:::note
Limiting a page to some roles applies to editors too: someone whose role isn't on the list can't edit the page or see its stats.
:::

## Editing a page

Click the pencil on the CMS Pages list, or on the page itself. You need the **CMS Pages: Edit** permission.

![The page editor for the Crew handbook, with Add Card, stats, history and save buttons at the top, and edit, settings, delete, shrink and widen buttons on each card](/img/screenshots/cms-page-edit.png)

### Adding cards

Click **Add Card** and choose a **Card Type**:

- **Custom Card**: your own text, tables, links and pictures.
- **Calendar**: the business's project calendar.
- **User's Calendar**: the projects the person viewing the page is crew on.
- **Stats: Assets Total Value**, **Stats: Number of Users on AnthroRMS**, **Stats: Maintenance Jobs Outstanding**, **Stats: My Maintenance Jobs** and **Stats: Storage Usage on AnthroRMS**: the same figures as the dashboard widgets. The business-wide figures are only shown to people allowed to see the business's stats.

The new card is added at the start of the page.

### Changing a card

Each card has these buttons:

- **Pencil** (Custom Cards only): edit the card's content. The editor has headings, bold and italic, lists, tables, links, a horizontal line and a code view. If file storage is on, you can upload pictures above the editor and they are put into the card. Click **Save** to put the content into the card.
- **Cog**: set the **Card Title**, a **Color**, and the **Style**: **Color as Card Accent** (a colored line along the top) or **Color as Card Top Background** (a colored title bar).
- **Bin**: delete the card.
- **Shrink** and **Widen**: make the card narrower or wider. Cards sit side by side when they fit across the page; on a phone, every card is full width.

To move a card, drag it by its title.

### Saving

Changes in the editor aren't saved until you click the green save button at the top. You're asked for a comment about the change, such as "Updated travel rates"; you must enter one to save. Each save makes a new version of the page, which everyone sees straight away. If you try to leave the editor with unsaved changes, your browser asks you to confirm.

### Going back to an earlier version

Click the history button at the top of the editor to open the **Page Revision History**, which lists every saved version with its number, who saved it, when, and their comment.

- Click the arrow button to preview a version in a new tab, under a "Previewing revision" banner.
- Click the orange history button and confirm to go back to that version. This saves it again as a new version, with a comment such as "Rollback to revision v1", so nothing is lost.

## Viewing stats

Click the chart button on the page or in the list to see how often a page has been viewed **Today**, **This Week** and of **All Time**. You need the **CMS Pages: Create** permission.

![The viewing stats for the Crew handbook: one view today, three this week and five in all, and a Views By User table](/img/screenshots/cms-page-stats.png)

If you can see your business's users, **Views By User** lists who has opened the page, how many times, and when they last did.

With the **CMS Pages: View - Access Log** permission, the binoculars button opens the page's **CMS Page Access** log: every view, with its time and who it was. Views from the mobile app and from [dashboards by role](./custom-dashboards) are marked.

## Archiving a page

To take a page down without losing it, click the red archive button and confirm. An archived page is no longer in the menu and can't be opened or edited.

To see archived pages, click **View Archived Pages** on the CMS Pages list. Click the green button next to a page to remove it from the archive. Pages can't be deleted.

## Related pages

- [Dashboards by role](./custom-dashboards): show a CMS page to a role in place of the dashboard
- [User management](../business/user-management): setting up roles
