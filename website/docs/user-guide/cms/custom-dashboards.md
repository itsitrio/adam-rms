---
sidebar_position: 42
title: Dashboards by Role
help_for: [cms/customDashboards.php]
---

# Dashboards by Role

Everyone in your business starts on the [dashboard](../dashboard). You can choose what each role sees there in two ways:

- **Arrange the dashboard's widgets for a role**: people with that role get the widgets you chose, in your order, and can still change their own dashboard.
- **Show a CMS page instead of the dashboard**: people with that role see one of your [CMS pages](./cms-pages), such as a crew handbook, in place of the dashboard.

## Arranging the dashboard for a role

You set up a default dashboard on the dashboard itself. You need the **Business Settings: Edit** permission.

1. On the dashboard, click **Edit dashboard** and arrange the widgets as you want them.
2. Click **Save as default for the business**.
3. Under **Who it's for**, choose **Everyone in the business** or **Only the role:** and a role. Roles that already have a default are marked "(has a default)".
4. Click **Save as default**.

The layout someone sees is the first of these that exists: the one they arranged for themselves, their role's default, the default for everyone in the business, then AnthroRMS's built-in dashboard. Each person only sees the widgets they're allowed to, whatever the layout includes.

To remove a default, open **Save as default for the business**, choose who it's for and click **Remove this default**. People without their own layout then see the next default.

Anyone can go back from their own layout to their role's default with **Edit dashboard** and **Reset to default**. See [Dashboard](../dashboard) for arranging widgets.

## Showing a CMS page instead of the dashboard

1. [Create a CMS page](./cms-pages#creating-a-page) with what the role should see. If the page is limited to some roles, make sure it includes this one.
2. Go to **Settings** and choose **Dashboards by role** under **Pages**. You need the **CMS Pages: Edit - Custom Dashboards** permission.
3. Next to the role, choose the page under **Custom Dashboard**. The change is saved straight away.

![The Role Groups - Custom Dashboards settings page, with Freelance Crew set to the Crew handbook and every other role set to None](/img/screenshots/dashboards-by-role.png)

From then on, when someone with that role opens the dashboard they see the page, with a note at the bottom that it's a custom dashboard set up by an administrator. They can't arrange widgets while it's in place. Their views of the page are counted in its [stats](./cms-pages#viewing-stats).

To give the role the normal dashboard again, choose **None**.

If the page is archived, or the role isn't allowed to see it, people with that role get the normal dashboard.

## Related pages

- [Dashboard](../dashboard): the dashboard and its widgets
- [CMS Pages](./cms-pages): making the pages
- [User management](../business/user-management): setting up roles
