---
sidebar_position: 32
title: User Management
---

# User Management

## Users
---
The Users page lists all users associated with a business.

:::note Permissions Required
BUSINESS:USERS:VIEW:LIST  
BUSINESS:USERS:CREATE:ADD_USER_BY_EMAIL  
BUSINESS:USERS:DELETE:REMOVE_FORM_BUSINESS  
BUSINESS:USERS:EDIT:CHANGE_ROLE  
BUSINESS:USERS:EDIT:USER_THUMBNAIL  
BUSINESS:USERS:VIEW:INDIVIDUAL_USER  
BUSINESS:USERS:EDIT:ARCHIVE  
:::  

![Users list](/img/tutorial/businesses/user-users.png)
*List of users*

To add a user to a business, you can either add them by email (once they have created an account) or use a [signup code](#signup-codes).  
Each user has a role group within the business that is defined by what [permissions](#permissions) they have. They can also have a Role in the business, which is a text entry that can have any value.  

## Permissions
---
AnthroRMS has a granular permission system which lets you define exactly what a user can do.

:::note Permissions Required
BUSINESS:ROLES_AND_PERMISSIONS:VIEW  
BUSINESS:ROLES_AND_PERMISSIONS:EDIT  
BUSINESS:USERS:EDIT:ROLES_AND_PERMISSIONS  
BUSINESS:ROLES_AND_PERMISSIONS:CREATE  
:::

![Permission List](/img/tutorial/businesses/user-permissions.png)
*AnthroRMS Permissions*

Throughout this guide permissions have been included in each section, but they are all listed in the [Permissions Reference](./permissions-reference).

Permissions are assigned to a Role Group, which can be created on a per-business basis. By default, businesses have an ‘Administrator’ Role group that has access to all permissions.

Role groups are managed in **Settings > Roles & permissions**:

- The roles are listed across the top, with how many people hold each. Choose one to see its permissions, grouped by area (Projects, Assets, Clients and so on) with how many of each area's are switched on. Open an area to switch its permissions on and off: each change is saved straight away.
- **New role** adds a role group. If you can also edit roles, it can start with a template's permissions (Administrator, Project manager, Warehouse & technicians, Crew member, Finance or View only) or as a copy of one of your roles; either way you can change them afterwards. **Duplicate** does the same for the role you are looking at. A copy has the role's permissions, not its people.
- **Delete** removes the role you are looking at. If people hold it, or a signup code or the trusted domains give it to people who join, you choose another role for them to move to. Training modules, CMS pages and a dashboard shown only to the deleted role are not passed on. You can't delete the role you hold yourself.
- A business always keeps someone who can edit its roles & permissions. So the only role that anyone holds with that permission can't be deleted or have the permission switched off, and the last person who has it can't be archived, removed from the business or moved to a role without it while other people are still in the business.
- **Find a permission** narrows the list as you type. **Show codes** adds each permission's code (such as `PROJECTS:VIEW`), as used in this guide and the API.
- A permission that needs others first can't be switched on until they are, and says what it needs. Switching off a permission doesn't switch off the ones that need it. Permissions marked **Caution** carry a warning (point at the badge to read it), and ask you to confirm before they're switched on.
- **Compare roles** shows every role side by side, and can be changed in the same way.


## Signup Codes
---
Signup codes and [trusted domains](#trusted-domains) are both in **Settings > Joining**, the trusted domains below the codes.

Signup codes are a way for individuals to automatically be added to your business as a specific role Group.

:::note Permissions Required
BUSINESS:USER_SIGNUP_CODES:VIEW  
BUSINESS:USER_SIGNUP_CODES:CREATE  
BUSINESS:USER_SIGNUP_CODES:EDIT  
BUSINESS:USER_SIGNUP_CODES:DELETE  
:::

![Signup Codes](/img/tutorial/businesses/user-signup.png)
*Business signup codes*

The code is the item users enter to get access to your business.  
AnthroRMS tracks how many uses a code has had, and you can receive an email every time a signup code is used. 

## Trusted Domains
---
Trusted Domains allows users on AnthroRMS with verified email addresses to join your businesses if their email matches a domain you enter below.

They are similar to Signup Codes, in that they allow others to join your business, but they are automatic and are offered to any user in any domain you list.

If you can set trusted domains but can't see signup codes, **Settings > Joining** shows only the trusted domains.

:::note Permissions Required
BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS  
:::

![Trusted Domains](/img/tutorial/businesses/user-trusted-domains.png)