---
sidebar_position: 51
title: Training
help_for: [training/index.php, training/module.php]
---

# Training

Training lets your business teach its team and keep a record of who is trained in what. Training is organized in **modules**, such as a warehouse induction or working at height. Depending on its type, a module is completed online, certified by someone in your business, or both.

Open **Training** under **TEAM** in the side menu. You need the **Training: View** permission.

![The Training page, with a card for each module showing its badges, description, learning objectives, estimated time and buttons](/img/screenshots/training-list.png)

## Module types

| Type | How it's completed |
| --- | --- |
| **Online** | People work through the module's steps by themselves. |
| **Hybrid** | People work through the steps online, then someone in your business certifies them, for example after a practical session. |
| **Physical** | There are no steps online. Someone in your business certifies people, for example after in-person training. |

Each module's card says which applies: "You can complete this module online", "You can complete this module online, and then need to be certified by an administrator" or "You can't complete this module online".

## Taking a module

Each card shows your progress:

- **NOT STARTED**, **IN PROGRESS** or **COMPLETED**, for online and hybrid modules
- **CERTIFIED** or **UNCERTIFIED**, for hybrid and physical modules, with who certified you and when
- the estimated time for the whole module, and when you started and last worked on it

To take an online or hybrid module, click its name or the **Work on Module** button (the tick box).

![A training module open at its Welcome step, with the list of steps on the left and a Mark as Completed button under the step](/img/screenshots/training-module.png)

1. Read the step, or watch its video.
2. Click **Mark as Completed ✔**. The next step opens.
3. When you've completed every step, **Module Complete** is shown. For a hybrid module, contact whoever runs your training to be certified.

The steps you've completed are ticked in the list on the left. Click one to read it again; you can come back to a module whenever you like.

## Creating a module

You need the **Training: Create** permission.

1. On the Training page, click **+**.
2. Fill in the module:
   - **Name**
   - **Description**
   - **Learning Objectives**: one per line works well. They're shown on the module's card and in its first step.
   - **Type**: **Online**, **Hybrid** or **Physical** (see [Module types](#module-types)).
   - **Publish in the module catalogue to be completed by users**: leave this unticked until the module is ready. Unpublished modules are drafts.
   - **Limit visibility to**: choose roles to show the module only to people with those roles. Leave it empty for everyone.
   - **Thumbnail**: a picture for the module's card, if file storage is on.
3. Click **Save**. The list of draft modules opens.

AnthroRMS gives each new module an **Introduction** step that welcomes people and lists the learning objectives. You can edit it, but not delete, move or unpublish it.

To change a module's details later, or to publish it, click the **Edit** button (the pencil) on its card. You need the **Training: Edit** permission.

![The Edit Module window for Radio microphones, with its name, description, learning objectives, type, publish box, Limit visibility to and thumbnail upload](/img/screenshots/training-module-edit.png)

### Draft modules

With the **Training: View - Draft Modules** permission, click **Draft Modules** to see the modules that aren't published, and **Published Modules** to go back. A draft is marked "Draft - only visible to those with permission to view draft training modules".

### Who sees a module

A module limited to some roles is hidden from people with other roles. People who can edit modules or see people's progress see every module, so they can manage it, but they can only take it if their own role is included. Modules limited to roles are marked "Visible only to" and the roles.

## Adding steps

Online and hybrid modules are made of steps. To add or change them, click the **Edit Module Steps** button (the teacher at a board) on the module's card. You need the **Training: Edit** permission.

![The Module Steps page for the Warehouse induction, listing four steps with their content and estimated completion times](/img/screenshots/training-module-steps.png)

To add a step:

1. Click **+**.
2. Fill in the **Title**, any **Internal Notes** (only shown on this page, for example what still needs changing), the **Estimated Completion Time (in minutes)**, and the **Type**: **Text** or **YouTube Video**.
3. Click **Save**.

A new step is empty and marked **Not Published**. To fill it in, click its **Edit** button:

- For a text step, write the content in the editor. If file storage is on, you can upload pictures into it.
- For a YouTube video, enter the **YouTube video code**: the part of the video's address after `v=`. The video must not be private.

Tick **Publish in the module to be completed by users** and click **Save** when the step is ready. Only published steps are shown to people taking the module, and the module's estimated time adds up the published steps.

Drag a step by its handle to change the order, or click the bin to delete it.

## Seeing progress and certifying people

Click the **User list** button (the graduate) on a module's card to see everyone in your business and how far they've got. You need the **Training: View - User progress in modules** permission. Use **Search** to find someone by name or username.

For online and hybrid modules, **Progress** lists the steps each person has completed and when they started and last worked on the module.

![The Users page for the module Warehouse induction, showing each person's completed steps and dates](/img/screenshots/training-module-users.png)

For hybrid and physical modules, **Certifications** lists each certification with who gave it, when, and their comment.

![The Users page for the hybrid module Radio microphones, with a Certify button for each person, and Sophie Bennett certified by Megan Lloyd with a Revoke all button](/img/screenshots/training-certifications.png)

To certify someone, click **Certify** next to them, enter a **Certification Comment** (for example where and how they were trained) and click **OK**. You need the **Training: Edit - Certify User** permission. You can certify someone again later; each certification is kept.

To take away someone's certification, click **Revoke all**. This revokes every certification they have for the module straight away, without asking you to confirm. Revoked certifications stay in the list, marked "REVOKED". You need the **Training: Edit - Revoke User Certification** permission.

:::caution
At the moment the user list doesn't open for physical modules (it shows the page-not-found page), so people can't be certified for a physical module in the app. Until that's fixed, use a hybrid module with a short introduction step for training that is done in person.
:::

## Related pages

- [User management](../business/user-management): roles and permissions
