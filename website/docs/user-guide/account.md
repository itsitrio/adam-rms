---
sidebar_position: 4
title: Your Account
help_for: [user.php]
---

# Your Account

The account page is where you manage your personal details, notification preferences, profile picture, password, two-step verification, authentication providers, and calendar sync. You can access it by clicking on your name or profile picture in the side menu.

The page has a menu down its left, under your name and picture, that shows one section at a time. On a phone it's a drop-down at the top of the page instead. The sections are grouped:

- **My account**: Profile, Sign-in & security and Personas
- **Preferences**: Notifications, Appearance, Region and Calendar sync
- **Activity**: your Calendar, Crew roles and Projects managed
- **Server admin**: Positions, if you have the server permission to see them

Your own account page opens on **Profile**. The address in your browser names the section you're looking at (for example `user.php#notifications`), so reloading the page or sharing a bookmark keeps you on that section.

![User Information Page](/img/tutorial/base/gettingStarted-user.png "Your account")
*Your account*

## Profile

The Profile section lets you change your profile picture and update your personal information:

- **Username** -- your unique username on the platform
- **First Name** and **Last Name**
- **Email address** -- changing this may require re-verification if email verification is enabled

### Profile Picture

Upload a profile picture that will be displayed throughout AnthroRMS next to your name. If you don't upload a picture, a generated avatar will be used.

To update your profile picture:
1. Go to **Profile**. Your picture is at the bottom of the section, under your details.
2. Upload an image using the file uploader.
3. Your profile picture will be updated immediately.

### Business When You Log In

If you're a member of more than one business, you can choose which one AnthroRMS opens when you log in:

- **The one I used last** (the default)
- **Always** a business you pick, your home business. If you leave it, AnthroRMS falls back to the one you used last.
- **Ask me each time**: you choose from a list of your businesses before anything else loads.

You can still switch business at any time from the menu. If you skipped two-step verification with a [remembered device](#two-step-verification) and the business you move into asks more often, you're asked for a code when you move into it.

### Social Media Links

You can optionally share links to your social media profiles, which are displayed on your user profile page visible to other members of your business:

- Facebook
- Twitter
- Instagram
- LinkedIn
- Snapchat

## Notifications

AnthroRMS sends email notifications for various events. The Notifications section lets you control which notifications you receive.

Notifications are grouped by category:

| Category | Notifications | Can Disable? |
|----------|--------------|-------------|
| **Account** | Password reset, Email verification, Magic link login, Added to business | No (required) |
| **Crewing** | Added to project crew, Removed from crew, Crew role name changed | Yes |
| **Maintenance** | Tagged in job, New message in job, Job status changed, Assigned to job | Yes |
| **Asset Groups Watching** | Asset added/removed from group, Asset assigned/removed from project | Yes |
| **Business - Users** | User added via signup code | Yes |
| **Project** | Crew vacancy application received (project managers), Application status updates (applicants) | No (required) |

Use the checkboxes to enable or disable each notification type. Click **Save** to apply your changes.

:::tip
Some notifications cannot be disabled because they are essential for account security or workflow (e.g. password reset emails, crew vacancy application notifications).
:::

## Sign-in & Security

### Changing Your Password

1. Go to **Sign-in & security**.
2. Enter your **current password**.
3. Enter your **new password** (minimum 12 characters) and confirm it.
4. Click **Change Password**.

:::tip
We recommend using a password manager such as [Bitwarden](https://bitwarden.com) to generate and store secure passwords.
:::

### Two-Step Verification {#two-step-verification}

Two-step verification protects your account if someone learns your password: when you log in with your password, AnthroRMS also asks for a passkey, or a 6-digit code from an authenticator app on your phone such as Google Authenticator, Microsoft Authenticator or 1Password. You can set up either or both. Logging in with Google or Microsoft, and the mobile app, aren't affected.

To set up an authenticator app:
1. Go to **Sign-in & security** and click **Set up an authenticator app**.
2. Enter your current password.
3. Scan the QR code with your authenticator app, or type in the key shown under it.
4. Enter the 6-digit code your app shows and click **Turn on**.
5. Save the ten **recovery codes** somewhere safe, such as your password manager. They're only shown once.

To add a passkey, which uses your device's fingerprint, face or screen lock, or a security key, instead of a code:
1. Go to **Sign-in & security** and click **Add a passkey**.
2. Enter your current password, then follow your browser's prompts.
3. Give the passkey a name, such as the device it's on.

When you log in, click **Use a passkey** after entering your password. Your passkeys are listed in that section, where you can remove ones you no longer use. You get recovery codes with the first method you set up, whichever it is.

If you lose your phone, enter one of your recovery codes instead of a code from the app when you log in. Each recovery code works once. You can get a new set at any time with **Get new recovery codes**, which stops the old ones working. If you've lost both, a server administrator can turn two-step verification off for you from your user page.

#### Remembering a device

When you enter a code or use a passkey, you can tick **Don't ask again on this device for 30 days**. Logging in with your password on that browser then skips the code for 30 days. Only do this on a device you trust.

Each business chooses whether it goes along with that, and for how long (30 days, 7 days, or always asking). If you move into a business that asks more often, or that always asks, you're asked for a code when you move into it.

Your remembered devices are listed under **Sign-in & security**, where you can forget one or all of them. They're all forgotten when you change or reset your password, or turn two-step verification off.

### Authentication Providers

If your AnthroRMS installation has Google or Microsoft OAuth configured, you can link or unlink these accounts under Sign-in & security:

- **Link** a Google or Microsoft account to enable one-click sign-in with that provider.
- **Disconnect** a linked account if you no longer want to use it for sign-in.

## Your Calendar

The **Calendar** section shows a personal calendar view of all your crew assignments, giving you a quick overview of your schedule.

## Positions

If you have the appropriate server permissions, the **Positions** tab shows your positions (roles) within the AnthroRMS platform, Server administrators can give other users positions from this tab, and remove them when they should no longer have them.

## Crew Roles & Projects Managed

Your profile displays:

- **Crew roles** -- all active projects where you have a crew assignment, showing the project name, date, and your role.
- **Projects managed** -- all active projects where you are the project manager.

Each appears in the menu when there's something in it, and is visible to other users who have permission to view your profile.

## Region {#region}

**Region** sets how dates, times and numbers are written on your screens, and which day weeks start on, whichever business you're in. It starts on "Use the business's", which follows each business's own region. Quotes, invoices, emails and other documents always use the business's region, whatever you choose here.

## Calendar Sync {#calendar-export}

You can export your AnthroRMS calendar to external calendar applications so your project schedule stays in sync with your personal calendar.

### Setup Instructions

1. Go to **Calendar sync** on your account page.
2. Copy the calendar URL shown at the top of the section.
3. Follow the instructions for your calendar application:

#### Google Calendar
1. Open [Google Calendar](https://calendar.google.com).
2. Click the **+** above *My calendars* and choose *From URL*.
3. Paste the URL and click *Add calendar*.
4. The calendar should appear within a few seconds.

#### Apple Calendar
1. In Apple Calendar, click **File > New Calendar Subscription...**.
2. Paste the URL and click **Subscribe**.
3. Set *Auto-refresh* to *Every hour* to keep your calendar up to date, then click **OK**.

#### Outlook
1. In Outlook, click **Open Calendar** and choose **From Internet...**.
2. Paste the URL and click **OK**.
3. Click **Yes** when prompted to add the internet calendar.

:::caution
The calendar URL contains a private key unique to your account. Do not share this URL with others, as it would give them access to your schedule.
:::

## Viewing Other Users' Profiles

If you have the `BUSINESS:USERS:VIEW:INDIVIDUAL_USER` permission, you can view other users' profiles by navigating to their user page. Their page opens on their calendar, and you'll see their crew roles, projects managed, and (depending on permissions) their profile and notification settings. Sections only they can change, such as Sign-in & security, Personas, Appearance, Region and Calendar sync, aren't shown.

## Related Features

- [Getting Started](./getting-started) -- initial account setup
- [Dashboard & Navigation](./dashboard) -- the main dashboard and navigation
- [Project Crew](./projects/crew) -- how crew assignments work
- [User Management](./business/user-management) -- managing users within your business (admin)
