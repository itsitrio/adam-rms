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
4. Choose a **Rate card role** to fill in the role and its rates from your business's [rate card](#rate-card), or type the **Role**, such as "Lighting operator". Everything else is optional: a **Comment**, when they **Start** and **End**, the **Time** they're needed for in hours, days or weeks, and [what they cost and what the client pays](#pricing).
5. Click **Add**. Everyone you picked is added with the same details; edit each person afterwards to change theirs.

People with an account are notified that they've been added. To recruit people instead, see [Crew Vacancies](./crew-vacancies).

## The crew list

Each row shows the role, any comment, the person, their dates and time. **Vacant** marks a role with nobody in it, and **No email** a person without an email address, such as a name you typed in. On a phone, each person is one item.

With the **Projects - Project Crew: Edit** permission, click a person's pencil to change any of their details, or their bin to take them off the project. They're notified when they're taken off.

People with an account are also notified when their role's name changes.

With the **Projects - Project Crew: Edit - Crew Ranks** permission, drag a line by its handle to put the crew in order, such as by seniority.

### Vendors, purchase orders and muted crew

If a company supplies someone, choose it as their **Vendor**. A purchase order for them is then made out to the company instead of to them. Leave it empty for freelancers: their name is enough.

Tick crew to [make purchase orders](../business/purchase-orders#from-lines) for what they cost, or to **Mute** them. Muted crew stay on the project but aren't on the client's quotes and invoices or in their totals. See [Muted lines](./finance#muted).

## Charging the client for crew {#pricing}

Give someone a price and they go on the quote: AnthroRMS adds a line for them to the **Staff** list on the [Finance tab](./finance), and to the project's totals. The line follows them, so there's nothing to keep up to date by hand. Change their hours or price and it changes; remove their price, or the person, and it goes.

When you add or edit someone, fill in:

- **Time**: how many hours, days or weeks, such as 8 or 7.5, or **flat rate** for one price for the whole job.
- **Actual time** (when editing): how long they really worked, if it changes what they cost you but not what the client pays. Leave it empty if it's the same. The crew list then shows both, such as "10 hours quoted / 11.5 hours actual". The client's documents never show it. It can be filled in for you when you [receive their purchase order](../business/purchase-orders#actual-hours).
- **Cost**: what an hour, a day, a week or the job costs your business.
- **Price is**: **cost plus a percentage**, **cost plus an amount** (added to each hour, day or week), or **set by hand**. A marked-up price changes when the cost does; one set by hand stays as it is.
- **Client price**: what the client pays for an hour, a day, a week or the job. It's worked out for you if you're using a markup.
- **Discount %**: a percentage from 0 to 100 off what the client pays for this person, such as a goodwill gesture on one role. Leave it empty for none. Quotes and invoices print the full price and what it comes to after the discount. It doesn't change what the person costs you.

What the client pays in all, what it costs you and your margin (the difference) are shown as you type. The crew list shows the same for each person, with a total at the bottom.

Someone with a cost but no price, such as your own staff, isn't charged for. What they cost still comes off your profit in the [reports](../business/reports), but isn't on the Finance tab.

The client's quote and invoice show the role, time and rate, such as "Lighting operator - 8 hours @ $35.00". They never show what someone costs you, and only show their name [if you choose to](#client-documents).

Your business can have a **Default labor markup**, which new crew start with. Set it in the [finance settings](../business/business-settings#finance).

### On the quote and invoice {#client-documents}

These only change how crew are printed for the client, never what is charged. You need to be able to set prices to change them.

- **Identical crew are grouped**: four stagehands with the same time and rate are one line, "4x Stagehand - 10 hours @ $45.00", with their totals added up. Crew are only grouped when everything printed for them is the same: the role, time, rate, any overtime and whether they're an estimate. Dates aren't printed, so the same role on two days is one line too. Untick **Group Identical Crew** when [generating the document](./documents#the-options) to give everyone a line of their own.
- **Name on quotes and invoices**: **Business default** follows your business's [document settings](../business/document-settings#names), which don't print crew names unless you turn that on. Choose **Show** or **Hide** to decide for this person. Names are listed under the line. Crew whose names are shown are grouped separately from those whose aren't.
- **Estimate - client pays actuals**: tick it when the time is your best guess and the client will pay for the time actually worked. Their line on the quote is marked **Estimate**, with a note under the staff explaining what that means, and the crew list shows an **Estimate** badge. Invoices don't mention it, as an invoice bills what the entry says: change the person's time to what they worked before you send it, or do it as you [receive their purchase order](../business/purchase-orders#actual-hours).

You can change the word "Estimate" and the note in the [document settings](../business/document-settings#wording).

### Rates from the rate card {#rate-card}

Your business can keep a [rate card](../business/business-settings#rate-card) of the roles it often books, with what each costs and what the client pays by the hour, day and week. Choose one as the **Rate card role** when you add or edit someone, and its name and rates are filled in. If you change the time from hours to days or weeks, the rates change to the card's for that.

Anything filled in can be changed for that person, and what you type stays when you change the time's unit. To book a role that isn't on the card, leave **Rate card role** as **None** and type it in. Crew keep the rates they were given: changing the rate card later doesn't change them.

### Overtime, minimum calls and meal penalties {#overtime}

If your business has set [overtime rules](../business/business-settings#overtime), they're applied to crew charged by the hour. AnthroRMS comes with no rules of its own and doesn't check yours against any state's law or union agreement: your business enters the rules that apply to it.

**One entry is one shift.** Overtime and the minimum call count the hours in that entry, so add someone once for each shift they work rather than once with all their hours.

- **Overtime** hours are charged at the hourly rate multiplied by the rule's rate. It applies to both the cost and the client price.
- **Weekly overtime** does the same for hours past a number in the week. See [below](#weekly-overtime).
- A **minimum call** charges a shorter shift as if it were that long.
- **Meal penalties**: enter how many there were. Each adds the amount in the rules.

A table shows how the total is made up as you type. Afterwards it's under the person in the crew list, and the client's quote and invoice show their side of it under the line, never what it costs you.

Someone uses the rules of their rate card role if it has its own, or else your business's usual rules. To change them for one shift, set **Overtime rules** to **none for this shift** or **set for this shift**.

#### Weekly overtime {#weekly-overtime}

If your rules have weekly overtime, AnthroRMS adds up each person's hours over the week:

- Hours on **all of your business's projects** count, except projects that are deleted, or whose status is at the **Lost** or **Cancelled** stage. Projects you're still quoting for do count.
- Only crew charged by the **hour** count. A shift counts whether or not it has a price.
- A shift belongs to the week it **starts** in. Someone without a start isn't in any week, so fill in **Starts** for every shift.
- Shifts are counted in the order they start. Once the hours go past the limit, the rest are weekly overtime, on the shifts they fall in.
- Hours already paid as overtime or double time in their shift don't count toward the limit, and are never paid twice. Nor do hours added to reach a minimum call.
- People with an account are matched by their account. Names you typed in are matched by the name, ignoring capitals, so spell a freelancer's name the same way each time. A typed name never matches someone with an account.
- Each shift uses its own rules. If two shifts in a week have different limits, each is judged by its own.

Weekly overtime raises **what the person costs you**. The client pays more too only if the rules say to **charge weekly overtime to the client**, as otherwise a shift on one project could raise the price of another. Without that, the client's quote and invoice don't mention it.

Adding, changing or removing one shift works out the rest of that person's week again, on every project, and brings each project's totals up to date. So does deleting a project, or marking it lost or cancelled. Each change is in the project's history.

If you can see costs, the form shows how many hours the person already has that week, and how many are elsewhere.

#### When the rules change

The rules are kept with each person as they were when they were last saved. If your business or the role changes its rules, crew already on projects stay as they are until someone who can set prices next edits them. The form says when the rules have changed, and shows the new total before you save.

### Who sees the money

- Prices need the **Projects - Project Payments: View** permission to see, and **Create** to set.
- Costs, markups and margins also need the **Finance - Payments Ledger: View** permission.
- The time, meal penalties and rate card role of someone with a price can only be changed by people who can set prices, as it changes what the client pays. The same goes for when they start, if that would change the weekly overtime the client pays for. Anyone who can edit crew can still remove them, and their price goes with them.
- On project types without finance, nobody sees or sets crew prices.

## Emailing the crew

Click **Email Crew** to see the crew's names and email addresses ready to copy, and **Launch Email Client** to start an email to all of them in your email app. You need the **Projects - Project Crew: View - Email Crew** permission.

## Call sheets {#call-sheet}

Click **Call Sheet** to make a PDF of who is needed when, day by day, with the venue, contacts and your notes. It never shows prices. Email Crew can't attach it for you, so download it and attach it yourself. See [Call sheets](./documents#call-sheets).

## Crew role vacancies {#crew-recruitment}

The **Crew Role Vacancies** card beside the list shows the project's open vacancies you can apply for. Click **More Info and Apply** (or **More Info and Sign Up**) to see a role and apply. With the **Projects - Project Crew: Edit - Crew Recruitment** permission, click **Manage** to advertise roles. See [Crew Vacancies](./crew-vacancies).
