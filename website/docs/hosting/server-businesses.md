---
sidebar_position: 11
title: Businesses
help_for: [server/instances.php]
---

Every business on your server is listed on the **Businesses** page, with how much it stores and uses. From here you can set limits on a business, suspend it, step into it as an administrator, or delete it.

To open it, click **Server admin** at the bottom of the menu on the left, then **Businesses**. You need the **Businesses: View** server permission (`INSTANCES:VIEW`); the buttons for changing a business need the permissions named below.

![The Businesses page: server totals for storage, users, assets and asset mass, the number of users without a business, and a row for Wrenfold Stage Rentals, Inc. with its storage, 9 users, 267 assets, their value and mass, and its numbers of projects, CMS pages and maintenance jobs](/img/screenshots/server-businesses.png)

## What the list shows

Businesses are listed 20 to a page, oldest first. To find one, type part of its name, address, phone number, email address or website in **Search**.

The **Server Totals** row adds up every business: storage used and allowed, users, assets and their mass. Below it, **Users without Businesses** counts the accounts that don't belong to any business.

For each business, the list shows:

- its **ID** and **Name**, marked **SOFT-DELETED** or **SUSPENDED** when it is;
- **Storage Used** and **Storage Limit** (∞ when unlimited), marked **FILES DISABLED** if it can't upload files;
- the numbers of **Users**, **Assets** and **Projects**, each followed by its limit when there is one (such as `9 / 10`);
- the **Asset Value** (in the business's currency) and **Asset Mass** of its assets;
- how many **CMS Pages**, **Maintenance Jobs**, **Locations**, **Clients**, **Training Modules** and **Project Types** it has;
- **Last Project Activity**: the last time anything was recorded on one of its projects.

The list scrolls sideways to show the **Admin Actions** column. Its **⋯** button opens a menu with the rest of what you can do to that business.

## Changing a business's limits

1. In the business's **Admin Actions**, click **⋯**, then **Settings**. This needs the **Businesses: Edit** server permission (`INSTANCES:EDIT`).
2. In **Instance Configuration**, change what you need:
   - **Name**: the business's name.
   - **Notes**: private notes that only server administrators see. When a business has notes, **Notes** in its **⋯** menu shows them.
   - **Suspended** and **Reason for Suspension**: see [Suspending a business](#suspending-a-business).
   - **Storage limit (bytes, 0 is unlimited)**: the most its files may add up to, in bytes (for example `5368709120` for 5GB). Uploads that would go over it are refused.
   - **File storage functionality**: `Disabled` stops the business uploading files, even when [file storage](./s3-storage) is set up for the server.
   - **User limit**, **Asset limit** and **Project limit** (0 is unlimited): the most users, assets and projects it may have. Someone who reaches a limit is told a server administrator set it.
3. Click **Save**.

![The Instance Configuration box: Name, Notes, Suspended, Reason for Suspension, Storage limit, File storage functionality, User limit, Asset limit and Project limit, with Close and Save buttons](/img/screenshots/server-business-edit.png)

A deleted business can't be changed until you restore it.

## Suspending a business

A suspended business can't be used: its users see "*Business name* is suspended", followed by the reason, and can only switch to another business they belong to. Its data is kept, and nothing is deleted.

To suspend a business, open its **Instance Configuration**, set **Suspended** to `Suspended`, type a **Reason for Suspension**, and click **Save**. The reason is shown after "The business … has been suspended on AnthroRMS,", so write it to follow on, such as "until the invoice for March is paid." To let people use it again, set **Suspended** back to `Enabled`.

If you set **Suspend new instances by default** on the [configuration page](./configuration-reference#businesses), every new business starts suspended, with the reason given there, until you enable it here. That's a way to approve each business before it's used.

## Working in a business as its administrator

**Log in as admin** opens the business as if you were one of its administrators, with every permission in it, so you can help its users or fix its settings. It needs the **Businesses: Full permissions in every business** server permission (`INSTANCES:FULL_PERMISSIONS_IN_INSTANCE`). To go back to your own business, choose it from the account menu in the top bar.

## Importing a business's old documents

**Old documents**, in the business's **⋯** menu, opens the page that [imports the quotes, invoices and delivery notes](./import-documents) a business made before documents had numbers. It needs the **Businesses: Import a business's old documents, and unlock imported ones** server permission (`INSTANCES:DOCUMENTS:BACKFILL`).

## Deleting a business

Deleting is in two steps, so a business can be brought back if it was deleted by mistake.

1. **Delete**, in the business's **⋯** menu (needs **Businesses: Delete**, `INSTANCES:DELETE`) hides the business: it is marked **SOFT-DELETED** and nobody can use it, but all its data is kept. **Restore** brings it back as it was.
2. **Delete permanently**, in the same menu (needs **Businesses: Permanently delete**, `INSTANCES:PERMANENTLY_DELETE`) appears once a business is soft-deleted. It removes the business and its records from the database, and marks its files as deleted. This can't be undone.

Locally stored files marked as deleted are removed for good when you run the [purge command](./s3-storage#removing-deleted-files); for files in a bucket, use the bucket's lifecycle rules.

Both kinds of deletion are recorded in the [audit log](./server-activity#audit-log).

## Creating businesses

Businesses are created from the account menu in the top bar (**Create new business**), not from this page. Whether everyone may do that, or only users with the **Businesses: Create** server permission (`INSTANCES:CREATE`), is set by **Allow all users to create new instances** on the [configuration page](./configuration-reference#businesses). Whoever creates a business becomes its first administrator.
