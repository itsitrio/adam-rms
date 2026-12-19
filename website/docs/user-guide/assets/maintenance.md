---
sidebar_position: 8
title: Maintenance
help_for: [maintenance/index.php, maintenance/job.php]
---

# Maintenance

Maintenance jobs track faults and servicing, from a broken leg on a staging deck to annual electrical safety tests. A job can stop its assets from being added to projects or sent out until they're fixed.

:::note Permissions Required
You need permission to view maintenance jobs. Each change to a job (its name, assignee, tagged users, due date, priority, cost, status, flag, block, assets, messages and files) needs its own permission to edit maintenance jobs. Deleting a job needs permission to delete them.
:::

## The job list

Open **Maintenance** under **ASSETS** in the side menu.

![The Maintenance Jobs list, with each job's number, title, creator, the person it's assigned to, priority, status, and flag and block icons](/img/screenshots/maintenance-list.png)

The list shows outstanding jobs, with each one's title and creation date, creator, the person it's assigned to, when it's due, priority and status, and icons for jobs that flag or block their assets. A job without a status shows "Awaiting Sorting". Click **Show Completed Jobs** to see finished jobs instead, and **Show Outstanding Jobs** to go back. A job counts as completed once its status is one that takes it off the main list, such as Closed.

On a phone, each job is one item: its number, title and priority on the first line, and who it's assigned to, when it's due and its status underneath. Tap anywhere on it to open the job. On a tablet, slide the list sideways to see the columns that don't fit.

## Reporting a fault

From an asset:

1. Open the asset's **Maintenance** tab, then **New Job**.
2. Enter a **Title**, such as "Drum revolve key missing", and a **Fault Description**.
3. Choose a priority, and the users to tag in **Tag Users** so they're kept up to date.
4. Click **Save**. The new job opens.

From the job list, for one or more assets:

1. Click **New Job**.
2. Enter a **Title**, choose the **Assets** by tag, and choose a **Priority**.
3. Click **Create**. The new job opens.

The priorities, from most to least urgent, are Emergency, Business Critical, Urgent, Routine - High, Routine - Medium (the default), Routine - Low, Monthly-cycle Maintenance, Annual-cycle Maintenance, Long Term and Log only.

## Working on a job

![A maintenance job's page, with its details, the assets in it, a thread of messages and a timeline of changes](/img/screenshots/maintenance-job.png)

The **Job Detail** card shows the fault report, who created it and when, and these settings:

| Setting | What it does |
| --- | --- |
| **Assigned to** | The person fixing it |
| **Flag** | **Flag on Assets** shows a warning on the assets, and when they're added to a project |
| **Block** | **Block assets from being assigned to Projects** stops anyone adding the assets to a project |
| **Sending out** | **Allow**, **Warn before sending out** or **Block from being sent out**, for when someone gives the assets a status that means they leave the warehouse. With a block, tick **Can be signed off by whoever is sending it** to let them override it. |
| **Priority** | How urgent the job is |
| **Cost of the repair** | What the repair cost; click **Save** after entering it. Shown to people who can edit it or see finance reports. |
| **Due Date** | When it should be done by |
| **Users Watching** | People who are told about changes to the job |

Flags, blocks and sending-out holds show on each asset's page and in its **Holds** card (see [Putting an asset on hold](./assets.md#holds)).

### Assets in the job

The **Assets** card lists the job's assets. Click **Add Assets** to add more, or the remove button to take one off the job. You need permission to add assets to jobs.

For an [unserialized asset](./unserialized-assets#units-out-of-order), the card shows how many units are out of order ("All 24 units" until you say otherwise). Click the edit icon and enter how many of the units are out of order, or leave it empty for all of them.

### Thread and timeline

Use the **Thread** to record progress: type a message and click **Send**, or upload files such as photos and test certificates. When you upload pictures you can resize them or remove a plain background. Adding messages and files each need permission.

The **Timeline** lists every change made to the job.

### Status

Click **Change Status** to set the job's status, such as Received or Closed. Setting it to **Closed** removes its flag, block and sending-out hold from its assets, and those settings can't be changed while it's closed.

To rename the job, choose **Edit Name** from the menu next to **Change Status**. To delete it, choose **Delete**. You need permission to delete maintenance jobs.

## Related pages

- [Assets](./assets.md): an asset's **Maintenance** tab and holds
- [Your Account](../account#notifications): choosing how you're told about jobs
