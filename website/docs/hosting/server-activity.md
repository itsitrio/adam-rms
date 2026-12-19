---
sidebar_position: 13
title: Audit Log & Analytics
help_for: [server/auditLog.php, server/analytics/pageViews.php, server/analytics/tables.php]
---

The **Activity** pages of **Server admin** show what has happened on your server, across every business.

## Audit log

AnthroRMS records important actions in the audit log: logins as another user, changes to accounts, positions and businesses, and many changes inside businesses, such as new maintenance jobs and comments on projects.

Click **Server admin** at the bottom of the menu on the left, then **Audit log**. You need the **View the audit log** server permission (`VIEW-AUDIT-LOG`).

![The Audit log page: a table of events, newest first, with each event's ID, type (such as QUICKCOMMENT or INSERT), table affected, timestamp, the person who did it and the data recorded](/img/screenshots/server-audit-log.png)

The heading says how many events there are. They are listed newest first, 50 to a page, with:

| Column | What it shows |
|--------|---------------|
| ID | The event's number |
| Type | What was done, such as `INSERT`, `UPDATE`, `DELETE`, `VIEWSITEAS` or `SOFT-DELETE-INSTANCE` |
| Table Affected | The kind of record it was done to, by its database table, such as `projects`, `users` or `instances` |
| Timestamp | When it happened |
| Action performed by | Who did it |
| Action performed against user | The person it was done to, when it was done to someone's account |
| Data | The details recorded, such as the new values or the text of a comment |

To narrow the list:

- type in **Search** to find events whose type, table or data contains the words;
- click a name under **Action performed by** to see only what that person did, or under **Action performed against user** to see only what was done to them. **Clear** goes back to every event.

## Page views

**Page views** (under **Activity**) shows how much AnthroRMS is used. You need the **View analytics** server permission (`VIEW-ANALYTICS`).

- **Analytics - User Views**: for each person, how many pages they have opened and requests the app has made for them, and what share of those were API calls (such as from the mobile app, or a page loading its data).
- **Analytics - Page Views**: each page that has been opened more than 10 times, and how often. API calls are left out; add `?showAPI` to the end of the page's address to include them.
- **Views by Hour of Day**: a chart of when people use AnthroRMS, by day of the week and hour.

These come from a record of every page view and API call. How long it is kept is set by **Days to keep page view history** on the configuration page's Customisation tab (90 days unless you change it): see the [configuration reference](./configuration-reference#customisation).

## Database tables

**Database tables** lists how many rows each of AnthroRMS's main database tables holds, with the total in the heading. It needs the **View analytics** server permission. It's a quick way to see how big your installation is, or which table is growing.
