---
sidebar_position: 12
title: Users & Server Permissions
help_for: [server/users.php, server/permissions.php]
---

Every account on your server, whatever business it belongs to, is on the **Users** page. Who may use the server admin pages is decided by **positions**, which you give people from their account page and set up on the **Permissions** page.

People's access inside a business (what they can do with its assets, projects and so on) is separate: each business manages that itself, under its own **Settings**.

## The Users page

Click **Server admin** at the bottom of the menu on the left, then **Users**. You need the **Users: View** server permission (`USERS:VIEW`).

![The Users page: a table of accounts with username, first and last name, email address, roles (Rachel Thornbury is a Server administrator) and the businesses each belongs to, with a search box above it](/img/screenshots/server-users.png)

The table shows 25 accounts at a time; **Show … entries** changes that. **Search** finds accounts by username, first name, last name or email address, and the column headings sort the table.

| Column | What it shows |
|--------|---------------|
| Username, Firstname, Lastname | The account's names |
| Email | The email address, with a tick once it has been verified |
| Roles | The person's server positions, and **Suspended** if the account is suspended |
| Instances | Each business the person belongs to, their job title in it and their role there. **Archived** marks a business that has archived them, and **No instances** an account in no business |
| Accepted TOS | When they accepted the terms of service |
| Last Login, Last Page View | When they last logged in, and last opened a page |

The page shows everyone's email address: treat them with care.

### What you can do with an account

The buttons at the end of each row (not on your own account) depend on your server permissions:

| Button | What it does | Server permission |
|--------|--------------|-------------------|
| Pencil (**Edit user**) | Opens the person's account page, where you can change their details and positions | Users: Edit (`USERS:EDIT`) |
| Arrow out of a door (**Log User out on all devices**) | Ends all of their logins, on the web and in the mobile app | View the audit log (`VIEW-AUDIT-LOG`) |
| Cross (**Suspend user** / **Un-Suspend user**) | A suspended person is logged out everywhere and can't log in until you un-suspend them | Users: Edit: suspend (`USERS:EDIT:SUSPEND`) |
| Bin (**Delete User**) | Deletes the account after you confirm. It disappears from the list and can't log in | Users: Delete (`USERS:DELETE`) |
| Arrow into a door (**Login as User**) | Opens AnthroRMS as that person sees it. **Back to Admin** in the top bar returns you to your own account | Users: View the site as another user (`USERS:VIEW_SITE_AS`) |

Every one of these is recorded in the [audit log](./server-activity#audit-log).

### Changing someone's account

Click the pencil to open the person's account page. With the **Users: Edit** server permission you can:

- change their username, name and email address under **Profile**, and click **Save**;
- turn off their two-step verification, if they've lost their device and recovery codes: **Turn off two-step verification**, under **Profile**. They can then log in with just their password, and set it up again;
- change their **Notifications**, if you also have **Users: Edit: notification settings**;
- see and change their server positions under **Positions** (see below).

You can't change another person's password. If they've forgotten it, they can reset it from the login page, once [email](./email) is set up.

## Giving someone server permissions

Server permissions come from **positions**. Each position includes one or more **groups**, and each group holds a set of permissions. A person can hold several positions, and has every permission of every group their positions include.

A new installation has one position, **Super-admin**, which includes the **Administrator** group, which has every server permission. The first user holds it.

To give someone a position:

1. On the [Users](#the-users-page) page, click the pencil beside them.
2. Open **Positions**, under **Server admin** in the account page's menu.
3. Under **Add position**, choose the position and click **+**.

To change or remove one of their positions, choose another in its list and click the save button, or click the bin. This needs the **Permissions: Edit: user position** server permission (`PERMISSIONS:EDIT:USER_POSITION`), and you can't change your own positions.

People without a server position have no server permissions, and don't see **Server admin** at all.

## Server permissions

The **Permissions** page shows each position and the groups it includes, and what each group may do. Click **Server admin**, then **Permissions**. You need the **Permissions: View** server permission (`PERMISSIONS:VIEW`) to see it, and **Permissions: Edit** (`PERMISSIONS:EDIT`) to change it.

![The Permissions page: the Server administrator position, which includes the Administrator group, and the Administrator group's permissions in five areas, User management, Businesses, Permissions management, Assets and Server administration, each showing how many of its permissions are on](/img/screenshots/server-permissions.png)

To change what a group may do:

1. On **One group**, click the group's name.
2. Click an area (such as **User management**) to open it, and tick or untick each permission. Each change is saved as soon as you make it.

Some permissions need others first: until the group has those, the permission can't be ticked, and the page says what it **Needs**. **Compare groups** shows every group side by side. **Find a permission** filters the list as you type, and **Show codes** shows each permission's code (such as `USERS:EDIT`).

Positions and groups can't be created, renamed or deleted from the app: a new installation's **Super-admin** and **Administrator** are all there is unless someone adds more to the `positions` and `positionsGroups` tables in the database.

### What each server permission allows

| Area | Permission | Code | Allows |
|------|------------|------|--------|
| User management | Users: View | `USERS:VIEW` | Opening the Users page |
| | Users: Edit | `USERS:EDIT` | Changing anyone's account details, and turning off their two-step verification |
| | Users: Edit: thumbnail | `USERS:EDIT:THUMBNAIL` | Changing anyone's profile picture |
| | Users: Edit: notification settings | `USERS:EDIT:NOTIFICATION_SETTINGS` | Changing anyone's notification settings |
| | Users: Edit: suspend | `USERS:EDIT:SUSPEND` | Suspending and un-suspending accounts |
| | Users: Delete | `USERS:DELETE` | Deleting accounts |
| | Users: View: mailings | `USERS:VIEW:MAILINGS` | Reading the copies AnthroRMS keeps of the emails it sends (through the API: no page shows them) |
| | Users: View the site as another user | `USERS:VIEW_SITE_AS` | The **Login as User** button |
| Businesses | Businesses: View | `INSTANCES:VIEW` | Opening the Businesses page |
| | Businesses: Create | `INSTANCES:CREATE` | Creating businesses while **Allow all users to create new instances** is disabled |
| | Businesses: Edit | `INSTANCES:EDIT` | Changing a business's name, notes, suspension and limits |
| | Businesses: Delete | `INSTANCES:DELETE` | Deleting businesses and undoing deletion |
| | Businesses: Permanently delete | `INSTANCES:PERMANENTLY_DELETE` | Permanently deleting a deleted business |
| | Businesses: Full permissions in every business | `INSTANCES:FULL_PERMISSIONS_IN_INSTANCE` | Every permission in every business, and the **Log in as admin** button |
| | Businesses: Import a business's old documents, and unlock imported ones | `INSTANCES:DOCUMENTS:BACKFILL` | [Importing old documents](./import-documents) |
| | Use the development site | `USE-DEV` | Using AnthroRMS while the server runs in development mode (`DEV_MODE=true`) |
| Permissions management | Permissions: View | `PERMISSIONS:VIEW` | Opening the Permissions page |
| | Permissions: Edit | `PERMISSIONS:EDIT` | Changing what each group may do |
| | Permissions: Edit: user position | `PERMISSIONS:EDIT:USER_POSITION` | Giving people positions, and taking them away |
| | Users: View: own positions | `USERS:VIEW:OWN_POSITIONS` | Seeing your own positions on your account page |
| Assets | Edit any asset type | `ASSETS:EDIT:ANY_ASSET_TYPE` | Editing every asset type, including the shared ones that belong to no business |
| Server administration | View the audit log | `VIEW-AUDIT-LOG` | Opening the Audit log, and logging people out on all devices |
| | View analytics | `VIEW-ANALYTICS` | Opening Page views and Database tables |
| | Change the server configuration | `CONFIG:SET` | Opening the Configuration and Branding pages |

:::caution
**Businesses: Full permissions in every business**, **Change the server configuration** and the permissions to edit users and positions give full control of the server. Only give them to people you trust with all of it.
:::
