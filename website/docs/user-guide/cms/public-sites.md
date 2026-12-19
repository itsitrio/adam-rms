---
sidebar_position: 43
title: Public Site
help_for: [instances/public.php]
---

# Public Site

The public site lets you show parts of AnthroRMS on your own website, to people who aren't logged in. At the moment it has one part: a list of your open **crew vacancies**, so freelancers can see what work is coming up and apply.

![The public crew vacancies list: three vacancies, each with its project, client, project dates, role, deadline, and More Info and Login to Apply buttons](/img/screenshots/public-site-vacancies.png)

## Turning it on

1. Go to **Settings** and choose **Public site** under **Business**.
2. Tick **Enabled**, which turns the public site on for your business.
3. Tick **Enable Crew Vacancies** to publish the vacancies list.
4. Tick **Show project client names for Crew Vacancies** if you want each vacancy to show the project's client. Leave it unticked to keep your clients private.
5. Click **Save**.

You need the **Business Settings: View** permission to see these settings, and **Business Settings: Edit** to save them.

![The Public site settings page, with Enabled, Enable Crew Vacancies and Show project client names ticked, and the embed code for the crew vacancies below](/img/screenshots/public-site-settings.png)

When the public site or the vacancies list is off, the embedded list shows only a short message saying it has been disabled.

## Putting the vacancies on your website

The **Crew Vacancies** box on the same page has the code to paste into your website, an `iframe` that shows the list. Paste it where you want the list to appear, using your website builder's option for embedding HTML.

The code includes your AnthroRMS server's address and your business's number, so copy it from your own settings rather than from somewhere else.

:::tip
The code sets the list's height to fill the space around it. If it shows up too short on your website, give it a fixed height instead, for example by changing `height: 100%` to `height: 600px`.
:::

## Which vacancies are shown

A vacancy appears on the public list when all of these are true:

- **Visible on Public Site** is ticked in the vacancy's settings. You can only tick it while the public site is enabled.
- **Visible on Crew Vacancies List** is ticked, so the vacancy is open.
- The vacancy isn't limited to certain roles (**Limit visibility to** is empty). A vacancy limited to roles is never shown publicly.
- Its deadline, if it has one, hasn't passed, and it still has places to fill.
- Its project isn't archived or deleted.

See [Project crew](../projects/crew) for creating vacancies.

The list is sorted by when the project starts. For each vacancy it shows the project (and its parent project, if it is a sub-project), the client if you chose to show it, the project dates, the role and the deadline. On a phone, it shows each project as a card, with the number of places remaining.

**More Info** shows the project manager, the role's description and its person specification.

**Login to Apply** (or **Login to Sign Up**, for vacancies that are first come, first served) opens the Crew Vacancies page in AnthroRMS in a new tab. Visitors need an account in your business to apply, so tell them how to join, for example with a sign-up code.

## Related pages

- [Project crew](../projects/crew): creating vacancies and handling applications
- [CMS Pages](./cms-pages): pages for people who are logged in
