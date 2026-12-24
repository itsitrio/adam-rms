---
sidebar_position: 91
title: FAQ & Troubleshooting
---

# FAQ and troubleshooting

Answers to questions people often have, with links to where each topic is covered in full.

## Logging in and your account

### I can't log in
- **Check your username or email and password.** Passwords are case-sensitive.
- **Too many tries?** After several wrong passwords in a row, the login page asks you to wait 5 minutes.
- **Forgotten your password?** Type your username or email into the login page, then choose **Reset my password**. See [Getting started](./getting-started#log-in).
- **"User account is suspended"**: ask an administrator of your installation.

### I've lost the phone with my authenticator app
Log in with one of your recovery codes in place of a code. If you don't have those either, a server administrator can turn two-step verification off for you. See [Two-step verification](./account#two-step-verification).

### AnthroRMS keeps asking me to verify my email address
Open the link in the verification email; check your spam folder, or choose **Re-send verification email**. If you changed your email address, you need to verify the new one.

### Some menu items or buttons are missing
What you can see and do depends on your role in the business. Ask an administrator of your business if you need more. See the [permissions reference](./business/permissions-reference).

## Businesses

### How do I join a business?
With a signup code from the business, or by choosing **Join** next to a business that trusts your email domain. An administrator of the business can also add you. See [Join a business](./getting-started#join-a-business).

### How do I switch business?
Choose your picture at the top right, then the business you want under **Switch business**. See [Switch between businesses](./getting-started#switch-between-businesses).

### Can AnthroRMS open a particular business when I log in?
Yes: under **Profile** on your account page, see [Business when you log in](./account#business-when-you-log-in).

## Dashboard and calendar

### How do I change what's on my dashboard?
Choose **Edit dashboard**. See [Arrange your dashboard](./dashboard#arrange-your-dashboard).

### How do I change what's in the menu down the left?
Choose **Edit sidebar** at the bottom of the menu. See [Arrange your menu](./dashboard#arrange-your-menu).

### A widget I added to my dashboard disappeared after saving
You probably removed it earlier with its **×** on the business **Stats** page. Add it back there.

### How do I get my projects into Google Calendar, Outlook or Apple Calendar?
For the projects you're crew on, use [Calendar sync](./account#calendar-export) on your account page. For every project in the business, use the export on the [Calendar](./calendar#add-the-business-calendar-to-your-calendar-app) page.

### Why is a project missing from the calendar?
The calendar leaves out archived projects and projects without "in use" dates. Calendar feeds in other apps also leave out projects whose status releases their assets (by default, Cancelled and Lead Lost). See [Calendar](./calendar#whats-on-it).

## Assets and projects

### What's the difference between an asset type and an asset?
An asset type describes a kind of equipment, such as "5m XLR cable", and holds its rates and manufacturer. Each asset is one physical item of that type, with its own tag. See [Assets](./assets/assets.md).

### Why can't I add an asset to a project?
- The project needs its dates set first.
- The asset may already be on another project at the same time, or be blocked by a maintenance job.
- Your role needs permission to assign assets to projects.

See [Project assets](./projects/assets).

### How do I retire an asset?
Give it an end date. Assets whose end date has passed are hidden from the asset list unless you tick **Show archived assets**. See [Assets](./assets/assets.md).

### Where do I see all payments?
Under **Payments** in the menu. See [Ledger](./business/ledger).

### How do I apply for a crew role?
Choose **Crew Vacancies** in the menu, open the vacancy and apply. See [Project crew](./projects/crew).

## For administrators

### How do I limit what someone can do?
Give them a role with only the permissions they need, under **Settings** > **Roles & permissions**. See [User management](./business/user-management).

### Where are the installation's settings, such as email sending?
They're set by whoever runs the installation. See the [Configuration reference](../hosting/configuration-reference) and [Email](../hosting/email) in the self-hosting guide.

## Still stuck?

- Browse the rest of the [user guide](./intro).
- [Ask for a change to this guide](https://github.com/itsitrio/adam-rms/issues/new?assignees=&labels=documentation&template=training-request.yml&title=%5BDOCS%5D) on GitHub.
- Ask whoever runs your installation; if they've set a support link, it's under **Help** in the menu.
