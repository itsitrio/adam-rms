---
sidebar_position: 7
title: Project Crew
---

# Project Crew

The **Crew** tab lists who's working on the project, in what role and when, and can price them for the client. It's only on project types that use crew, and you need the **Projects - Project Crew: View** permission to see it.

## Adding crew

You need the **Projects - Project Crew: Create** permission.

1. Click **Add Crew**.
2. In the first box, search for people in your business and pick them. You can add several at once. If someone already works on a project on the same dates, they're marked **Clash with** that project; you can still add them, and they're told about the clash.
3. To add someone who doesn't use AnthroRMS, such as a freelancer, type their name and choose **Add name:** *their name*.
4. Enter the **Role**, such as "Lighting operator". Everything else is optional: a **Comment**, when they **Start** and **End**, the **Time** they're needed for in hours or days, and [what they cost and what the client pays](#pricing).
5. Click **Add**. Everyone you picked is added with the same details; edit each person afterwards to change theirs.

People with an account are notified that they've been added. To recruit people instead, see [Crew Vacancies](./crew-vacancies).

## The crew list

Each row shows the role, any comment, the person, their dates and time. **Vacant** marks a role with nobody in it, and **No email** a person without an email address, such as a name you typed in. On a phone, each person is one item.

With the **Projects - Project Crew: Edit** permission, click a person's pencil to change any of their details, or their bin to take them off the project. They're notified when they're taken off.

People with an account are also notified when their role's name changes.

With the **Projects - Project Crew: Edit - Crew Ranks** permission, drag a line by its handle to put the crew in order, such as by seniority.

## Charging the client for crew {#pricing}

Give someone a price and they go on the quote: AnthroRMS adds a line for them to the **Staff** list on the [Finance tab](./finance), and to the project's totals. The line follows them, so there's nothing to keep up to date by hand. Change their hours or price and it changes; remove their price, or the person, and it goes.

When you add or edit someone, fill in:

- **Time**: how many hours or days, such as 8 or 7.5, or **flat rate** for one price for the whole job.
- **Cost**: what an hour, a day or the job costs your business.
- **Price is**: **cost plus a percentage**, **cost plus an amount** (added to each hour or day), or **set by hand**. A marked-up price changes when the cost does; one set by hand stays as it is.
- **Client price**: what the client pays for an hour, a day or the job. It's worked out for you if you're using a markup.

What the client pays in all, what it costs you and your margin (the difference) are shown as you type. The crew list shows the same for each person, with a total at the bottom.

Someone with a cost but no price isn't charged for, and their cost isn't in the [profit reports](../business/reports), which count the lines on the Finance tab.

The client's quote and invoice show the role, time and rate, such as "Lighting operator - 8 hours @ $35.00". They never show the person's name or what they cost.

Your business can have a **Default labor markup**, which new crew start with. Set it in the [finance settings](../business/business-settings#finance).

### Who sees the money

- Prices need the **Projects - Project Payments: View** permission to see, and **Create** to set.
- Costs, markups and margins also need the **Finance - Payments Ledger: View** permission.
- The hours or days of someone with a price can only be changed by people who can set prices, as it changes what the client pays. Anyone who can edit crew can still remove them, and their price goes with them.
- On project types without finance, nobody sees or sets crew prices.

## Emailing the crew

Click **Email Crew** to see the crew's names and email addresses ready to copy, and **Launch Email Client** to start an email to all of them in your email app. You need the **Projects - Project Crew: View - Email Crew** permission.

## Crew role vacancies {#crew-recruitment}

The **Crew Role Vacancies** card beside the list shows the project's open vacancies you can apply for. Click **More Info and Apply** (or **More Info and Sign Up**) to see a role and apply. With the **Projects - Project Crew: Edit - Crew Recruitment** permission, click **Manage** to advertise roles. See [Crew Vacancies](./crew-vacancies).
