---
sidebar_position: 37
title: People and access
help_for: [instances/users.php, instances/permissions.php, instances/security.php, instances/signupCodes.php, instances/trustedDomains.php]
---

# People and access

Who is in your business, and what each person can do, is set in the **People & access** group of the settings menu (**Settings**, under **BUSINESS** in the side menu):

- **Users**: who is in the business, and their role
- **Roles & permissions**: what each role can do
- **Security**: the business's two-step verification policy
- **Joining**: signup codes and trusted domains, the ways people can join by themselves

## Roles and role groups

Everyone in a business has a **role group**, which decides their permissions (the settings call role groups "roles" on the Roles & permissions page). They also have a **Role**, which is a free-text job title, such as "Lighting technician", shown next to their name. The role doesn't change what they can do.

A person who belongs to more than one business has a separate role group, and so separate permissions, in each.

## Users

**Settings > Users** lists everyone in the business, with their picture, **Username**, **Firstname**, **Lastname**, **Email**, **Role** and **Role Group**. Type in the search box to find someone. You need permission to view the list of users.

![The Users settings page, with a box for adding users by email above the list of the business's users](/img/screenshots/business-users.png)

With permission to view individual users, click a username to open their profile, which shows their calendar, crew roles and projects managed. See [Viewing other users' profiles](../account#viewing-other-users-profiles).

### Adding someone who already has an account

People need an AnthroRMS account on this server, with a verified email address, before you can add them.

1. Under **Add Users**, type the person's full email address and choose them from the list. You can add several people at once.
2. Click **Add to business**.
3. Choose their **Role group** and click **OK**.
4. Type their role (their job title; "User" to start with) and click **OK**.

This needs permission to add users by email. If the server administrator has limited how many users the business can have and it's reached, the box says so instead.

People who don't have an account yet can sign up and then join with a [signup code](#signup-codes) or a [trusted domain](#trusted-domains).

### Changing someone's role

Click the pencil button on their row, change their **Role** or **Role Group**, and click **Save**. This needs permission to change roles. Anyone with that permission can change their own role group too, so give it only to people you trust with every permission.

### Archiving and removing

- **Archive** (the orange button) takes someone out of the business without removing them: they can't open the business, and don't count towards its user limit, but they stay listed with an **Archived** badge. **Remove from Archive** (the green button) brings them back. This needs permission to archive users.
- **Remove** (the red button) takes them out of the business altogether. This needs permission to remove users. If you remove the last person in a business, nobody can open it again.

A business always keeps someone who can change its roles & permissions: the last person with that permission can't be archived, removed, or moved to a role group without it while other people are still in the business.

## Roles & permissions {#permissions}

**Settings > Roles & permissions** sets what each role group can do. You need permission to view roles and permissions to see it, and permission to edit them to make changes. Every business starts with an **Administrator** role group that has every permission.

![The Roles & permissions page, showing one role's permissions grouped by area, with a tab to compare roles](/img/screenshots/business-roles.png)

- The role groups are listed across the top, each with how many people hold it. Choose one to see its permissions, grouped by area (Projects, Assets, Clients and so on) with how many of each area's are on. Open an area to switch its permissions on and off. Each change is saved straight away.
- **Find a permission** narrows the list as you type. **Show codes** shows each permission's code, such as `PROJECTS:VIEW`, as used in the [Permissions reference](./permissions-reference).
- A permission that needs others can't be switched on until they are, and says what it needs. Switching a permission off doesn't switch off the ones that need it.
- Permissions marked **Caution** carry a warning (point at the badge to read it) and ask you to confirm before they're switched on.
- The **Compare roles** tab shows every role group side by side, and can be changed in the same way.

To manage the role groups themselves:

- **New role** adds a role group (this needs permission to create roles). Give it a **Name**. If you can also edit permissions, choose what it should **Start with**: no permissions, a template (Administrator, Project manager, Warehouse & technicians, Crew member, Finance or View only), or a copy of one of your role groups. You can change its permissions afterwards. Click **Create role**.
- **Duplicate** makes a copy of the role group you're looking at, with its permissions but not its people.
- **Delete** removes the role group you're looking at. If people hold it, or a signup code or the trusted domains give it to people who join, choose the role group to **Move them to**. Training modules, CMS pages and a dashboard shown only to the deleted role group aren't passed on. You can't delete the role group you hold yourself, or the only one whose holders can edit roles & permissions.

:::caution
Permission to edit roles & permissions lets someone give anyone, including themselves, any permission. Treat it as making them an administrator.
:::

## Security {#requiring-two-step-verification}

**Settings > Security** sets the business's [two-step verification](../account#two-step-verification) policy. Anyone who can view the business settings can see it; changing it needs permission to require two-step verification.

- **Require two-step verification** makes everyone in the business who logs in with a password, including you, set up an authenticator app or a passkey. People who haven't are shown a page to set it up the next time they open AnthroRMS, and can't carry on until they have. The page tells you how many users haven't set it up yet. Logging in with Google or Microsoft, and the mobile app, aren't affected. Someone in several businesses has to set it up if any of them requires it.
- **Remembered devices** sets how long the business goes along with a person asking not to be asked for a code on a device: **Accept for 30 days**, **Accept for 7 days** or **Always ask for a code**. It's checked against the business the person is in, so someone who switches into this business from one that accepts their device for longer is asked for a code then.

Each change is saved as soon as you make it.

## Joining

**Settings > Joining** has the two ways people can join your business by themselves: signup codes, and trusted domains below them. If you can set trusted domains but can't see signup codes, the page shows only trusted domains.

People join from **Join business** in the business menu at the top right of the screen (or the page shown to someone who isn't in any business yet).

### Signup codes {#signup-codes}

A signup code adds whoever enters it to your business, with the role group and role you chose, without anyone approving them. Keep codes private.

![The Joining settings page, listing signup codes with their notes, uses, role, role group and whether they're enabled, above the form to create one](/img/screenshots/business-signup-codes.png)

To create one (this needs permission to create signup codes):

1. Under **Create Signup Code**, type the **Signup Code** itself. It can only have letters and numbers, and must not be in use by any business on the server; you're told if it's taken.
2. Type the **Role** (job title) and choose the **Role Group** people who use it get.
3. Add any **Notes**, such as who it's for.
4. Click **Create**.

The list shows each code's **Notes**, how many times it's been **Used**, its **Role** and **Role Group**. With permission to edit signup codes you can change its role group from the list, untick **Enabled** to stop it working, or use the edit button to change its code, role or notes. A code that hasn't been used yet can be deleted.

You can be emailed each time someone uses a signup code: turn it on in your [notification settings](../account#notifications).

### Trusted domains {#trusted-domains}

Trusted domains let anyone on this server whose verified email address is at one of your domains join your business without a code. The business is offered to them under **Join business**.

1. Under **Trusted Domains**, type your domains, such as `wrenfoldstage.com`. Separate several with commas, and don't add spaces.
2. Choose the **Role Group** and type the **Role** people who join this way get.
3. Click **Save**.

Setting trusted domains needs permission to edit trusted domains. A business that has reached its user limit isn't offered to anyone.
