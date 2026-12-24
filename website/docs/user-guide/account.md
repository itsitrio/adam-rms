---
sidebar_position: 5
title: Your Account
help_for: [user.php]
---

# Your account

Your account page holds your profile, how you sign in, and your preferences. To open it, choose your name at the top of the menu.

![The account page for Rachel Thornbury on Profile: on the left her picture, email address, her counts of crew roles and projects managed, and a menu grouped under My account, Preferences, Activity and Server admin; on the right the boxes for her username, first and last names, email address and social media links.](/img/screenshots/account.png)

The menu down the left (a drop-down at the top on a phone) shows one section at a time:

- **My account**: Profile, Sign-in & security and Personas
- **Preferences**: Notifications, Appearance, Region and Calendar sync
- **Activity**: Calendar, Crew roles and Projects managed
- **Server admin**: Positions, if you have the server permission to see them

The page opens on **Profile**. The address in your browser names the section you're on (for example `user.php#notifications`), so a bookmark or a reload keeps you there.

## Profile

Change your **Username**, **First Name**, **Last Name** and **Email address**, and choose **Save**. If you change your email address, AnthroRMS sends a link to the new address, and you need to open it to verify the address again.

You can also add your Facebook, Twitter, Instagram, LinkedIn and Snapchat names. They're shown under your picture to people in your business who can view your profile.

### Profile picture

If your installation stores files, upload a picture under **Profile picture**, at the bottom of the section. It's shown next to your name around AnthroRMS. Without one, you get a picture made from your initials.

### Business when you log in

If you belong to more than one business, choose which one AnthroRMS opens when you log in, then choose **Save**:

- **The one I used last** (the default)
- **Always** one business you pick. If you leave that business, AnthroRMS goes back to the one you used last.
- **Ask me each time**: you choose from a list of your businesses before anything else loads.

You can still switch business at any time from the account menu at the top right.

## Sign-in & security

![The Sign-in & security section, with boxes to change the password, then Two-step verification with "Set up an authenticator app" and "Add a passkey" buttons, and Authentication Providers below.](/img/screenshots/account-security.png)

### Change your password

1. Enter your **Current Password**.
2. Enter your new password (at least 12 characters) twice.
3. Choose **Change Password**.

A password manager such as [Bitwarden](https://bitwarden.com) can make and remember a strong password for you.

### Two-step verification {#two-step-verification}

Two-step verification protects your account if someone learns your password. When you log in with your password, AnthroRMS also asks for a passkey, or a 6-digit code from an authenticator app on your phone such as Google Authenticator, Microsoft Authenticator or 1Password. You can set up either or both. Logging in with Google or Microsoft isn't affected. You need a password on your account to use it.

To set up an authenticator app:

1. Under **Authenticator app**, choose **Set up an authenticator app**.
2. Enter your current password.
3. Scan the QR code with your authenticator app, or type in the key shown with it.
4. Enter the 6-digit code your app shows and choose **Turn on**.
5. Save the **recovery codes** somewhere safe, such as your password manager, and choose **I've saved them**. They're only shown once.

To add a passkey, which uses your device's fingerprint, face or screen lock, or a security key:

1. Under **Passkeys**, choose **Add a passkey**.
2. Enter your current password, then follow your browser's prompts.
3. Give the passkey a name, such as the device it's on.

You get recovery codes with the first method you set up, whichever it is. Your passkeys are listed with when they were added and last used; remove one you no longer use with its trash button.

When you log in, enter the code from your app, or choose **Use a passkey**. If you've lost your phone, enter one of your recovery codes in place of a code. Each recovery code works once. **Get new recovery codes** gives you a new set and stops the old ones working. If you've lost both your device and your codes, a server administrator can turn two-step verification off for you.

To stop using it, choose **Turn off two-step verification**.

A business can require everyone in it who logs in with a password to use two-step verification. If one of yours does, AnthroRMS asks you to set it up before you can carry on.

#### Remembered devices

When you enter a code or use a passkey, you can tick **Don't ask again on this device for 30 days**. Logging in with your password on that browser then skips the code for 30 days. Only do this on a device you trust.

Each business chooses whether it accepts that, and for how long. If you move into a business that asks more often, or always asks, you're asked for a code when you move into it.

Your remembered devices are listed under **Remembered devices**, where you can **Forget** one or **Forget all devices**. They're all forgotten when you change or reset your password, or turn two-step verification off.

### Authentication providers

If your installation has Google or Microsoft sign-in set up, link your account here to log in with one click: **Link to Google Account** or **Link to Microsoft Account**. **Disconnect Google Account** or **Disconnect Microsoft Account** stops you logging in that way.

## Personas

A persona is another name you go by in your current business, such as a stage name. On a project you manage, you can choose a persona, and it's shown in place of your name (and, if you give one, your email address) on quotes, invoices and delivery notes, to crew and in calendars.

To add one, type its name and, if you like, an email address on the empty row, and choose **Add**. Change one and choose **Save**, or delete it with its trash button. Deleting a persona stops it being offered for projects; projects already showing it keep it until you choose another.

Personas belong to the business you're in. Switch business to manage your personas in another.

## Notifications {#notifications}

Choose which emails AnthroRMS sends you, then choose **Save** at the top of the list.

| Group | Emails |
|-------|--------|
| **Account** | Password reset, email verification, magic email login link, added to a business |
| **Crewing** | Added to project crew, removed from project crew, crew role name changed |
| **Maintenance** | Tagged in a new maintenance job, a message in a maintenance job, a job's status changed, assigned a maintenance job |
| **Asset Groups Watching** | An asset added to or removed from a group you watch, or assigned to or removed from a project |
| **Business - Users** | Someone joined the business with a signup code |
| **Project** | Applications for crew vacancies on projects you manage, and updates on vacancies you applied for |
| **Purchase Orders** | A vendor confirmed or declined a purchase order you sent |

The **Account** and **Project** emails can't be turned off.

## Appearance {#appearance}

![The Appearance section: theme choices grouped by color (Light, Dark and Black; Ash; Midnight Blue; Forest; Dusk; Crimson; Sepia; Mint; Rose), each with Match my device, Light and Dark versions.](/img/screenshots/account-theme.png)

Choose how AnthroRMS looks for you. It's saved to your account, so it follows you to every business and device, and nobody else sees it. Printed pages and documents are always white.

Each color has a light and a dark version. **Match my device** uses whichever your device is set to. The first group also has **Black**.

**Switch to …** in the account menu (your picture at the top right of every page) switches between the light and dark versions of the color you're using; Light, Dark and Black take turns. It names the one that comes next.

## Region {#region}

**Region** sets how dates, times and numbers are written on your screens, and which day weeks start on, whichever business you're in. Each choice shows an example date. It starts on "Use the business's", which follows each business's own region. Quotes, invoices, emails and other documents always use the business's region, whatever you choose here.

**Clock** chooses a 12-hour ("3:30 PM") or 24-hour ("15:30") clock for the times on your screens, including the hours in date pickers and calendars. It starts on "Use the business's", which follows each business's choice; once you've chosen your own region it reads "The region's usual clock" instead. Documents keep the business's clock.

## Calendar sync {#calendar-export}

Add the projects you're crew on to your own calendar app, so it stays up to date.

1. Go to **Calendar sync** and copy the web address at the top.
2. Add it to your calendar app:
   - **Google Calendar**: choose the **+** above "My calendars", then **From URL**. Paste the address and choose **Add calendar**.
   - **Apple Calendar**: choose **File** > **New Calendar Subscription…**, paste the address and choose **Subscribe**. Set **Auto-refresh** to **Every hour** and choose **OK**.
   - **Outlook**: choose **Open Calendar** > **From Internet…**, paste the address and choose **OK**, then **Yes**.

The calendar leaves out projects whose status releases their assets, by default Cancelled and Lead Lost.

:::caution
The address includes a private key. Anyone who has it can see your schedule, so don't share it.
:::

To add every project in the business instead, use the export on the [Calendar](./calendar#add-the-business-calendar-to-your-calendar-app) page.

## Activity

- **Calendar**: a calendar of the projects you're crew on in this business.
- **Crew roles**: the projects you're crew on, with your role. Shown when you have some.
- **Projects managed**: the projects you manage. Shown when you have some.

Projects whose status releases their assets aren't listed. The counts under your picture link to the last two.

## Positions

**Positions** are your roles on the installation as a whole, such as server administrator, rather than in a business. You see the section if you have the server permission to view your own positions. Server administrators who can edit positions give other people positions, and take them away, from those people's account pages.

## Other people's profiles

If your role lets you view individual users, choose someone's name (for example from the business's user list or [search](./search/search.md)) to see their account page. It opens on their calendar, with their crew roles and the projects they manage. Server administrators who can edit users also see their profile and notifications. Sections only they can change, such as Sign-in & security, Personas, Appearance, Region and Calendar sync, aren't shown.

## Related pages

- [Getting started](./getting-started)
- [Dashboard and navigation](./dashboard)
- [Project crew](./projects/crew)
- [User management](./business/user-management)
