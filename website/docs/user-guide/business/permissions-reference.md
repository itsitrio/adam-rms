---
sidebar_position: 40
title: Permissions reference
---

# Permissions reference

Every permission AnthroRMS has, grouped as the **Roles & permissions** page groups them. To give permissions to people, see [People and access](./user-management#permissions).

There are two kinds:

- **Business permissions** say what someone can do in one business. They come from the role group they hold in that business, so someone in two businesses can have different permissions in each.
- **Server permissions** say what someone can do across the whole AnthroRMS server, such as managing every user and business. They're for the people who run the server, and come from their server positions.

In the tables:

- **Permission** is the name shown on the Roles & permissions page: the block it's in, then what it allows.
- **Code** is what's shown when you turn on **Show codes**, and what the API uses.
- **Needs** lists the permissions that must be switched on first. The page won't switch a permission on until the role group has these.
- **Notes** has the permission's description, its **Caution** warning if it has one, and whether it also works in the mobile app. The rest work only in the web browser.

:::tip
When building a role group, start with the "View" permissions for each area it needs, then add the ones to create, edit and delete.
:::

## Business permissions

### Projects

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Projects – View | `PROJECTS:VIEW` |  | Also works in the mobile app. |
| Projects – Create | `PROJECTS:CREATE` | `PROJECTS:VIEW`, `PROJECTS:EDIT:PROJECT_TYPE`, `PROJECTS:EDIT:LEAD` |  |
| Projects – Edit: address | `PROJECTS:EDIT:ADDRESS` | `PROJECTS:VIEW` |  |
| Projects – Edit: client | `PROJECTS:EDIT:CLIENT` | `PROJECTS:VIEW` |  |
| Projects – Edit: dates | `PROJECTS:EDIT:DATES` | `PROJECTS:VIEW` |  |
| Projects – Edit: delivery notes | `PROJECTS:EDIT:DELIVERY_NOTES` | `PROJECTS:VIEW` |  |
| Projects – Edit: description and sub projects | `PROJECTS:EDIT:DESCRIPTION_AND_SUB_PROJECTS` | `PROJECTS:VIEW` |  |
| Projects – Edit: invoice notes | `PROJECTS:EDIT:INVOICE_NOTES` | `PROJECTS:VIEW` |  |
| Projects – Edit: lead | `PROJECTS:EDIT:LEAD` | `PROJECTS:VIEW` |  |
| Projects – Edit: name | `PROJECTS:EDIT:NAME` | `PROJECTS:VIEW` |  |
| Projects – Edit: payment collection | `PROJECTS:EDIT:PAYMENT_COLLECTION` | `PROJECTS:PROJECT_PAYMENTS:VIEW` | Set when a project's payment is due, and mark it as in collections or written off. |
| Projects – Edit: project type | `PROJECTS:EDIT:PROJECT_TYPE` |  |  |
| Projects – Edit: status | `PROJECTS:EDIT:STATUS` | `PROJECTS:VIEW`, `PROJECTS:PROJECT_STATUSES:VIEW` |  |
| Projects – Archive | `PROJECTS:ARCHIVE` | `PROJECTS:VIEW` |  |
| Projects – Delete | `PROJECTS:DELETE` | `PROJECTS:VIEW` |  |
| Project assets – Create: assign all business assets | `PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_ALL_BUSINESS_ASSETS` | `PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN` | Assign all the assets in the entire business to the project. |
| Project assets – Create: assign and unassign | `PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN` | `PROJECTS:VIEW` | Assign/Unassign assets to a project. Also works in the mobile app. |
| Project assets – Edit: assignment comment | `PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT` |  |  |
| Project assets – Edit: assignment status | `PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS` |  | Change the assignment status for an asset (e.g. mark as packed) Also works in the mobile app. |
| Project assets – Edit: custom price | `PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE` |  |  |
| Project assets – Edit: discount | `PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT` |  |  |
| Project assets – Edit: quote sections and lines | `PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES` | `PROJECTS:VIEW` | Group assets under custom headings on quotes, and add note lines that can carry a price. **Caution:** Priced note lines change the project's totals. |
| Project crew – View | `PROJECTS:PROJECT_CREW:VIEW` |  | Also works in the mobile app. |
| Project crew – View: email crew | `PROJECTS:PROJECT_CREW:VIEW:EMAIL_CREW` | `PROJECTS:PROJECT_CREW:VIEW` |  |
| Project crew – View: view and apply for crew roles | `PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES` | `PROJECTS:VIEW` | View & Apply for crew roles on the Crew Recruitment page. Also works in the mobile app. |
| Project crew – Create | `PROJECTS:PROJECT_CREW:CREATE` | `PROJECTS:PROJECT_CREW:VIEW` | Add crew to a project. |
| Project crew – Edit | `PROJECTS:PROJECT_CREW:EDIT` | `PROJECTS:PROJECT_CREW:VIEW` |  |
| Project crew – Edit: crew ranks | `PROJECTS:PROJECT_CREW:EDIT:CREW_RANKS` | `PROJECTS:PROJECT_CREW:VIEW` |  |
| Project crew – Edit: crew recruitment | `PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT` | `PROJECTS:PROJECT_CREW:VIEW` |  |
| Project file attachments – Create | `PROJECTS:PROJECT_FLIE_ATTACHMENTS:CREATE` |  |  |
| Project notes – Create: notes | `PROJECTS:PROJECT_NOTES:CREATE:NOTES` | `PROJECTS:PROJECT_NOTES:EDIT:NOTES` |  |
| Project notes – Edit: notes | `PROJECTS:PROJECT_NOTES:EDIT:NOTES` | `PROJECTS:VIEW` |  |
| Project payments – View | `PROJECTS:PROJECT_PAYMENTS:VIEW` | `PROJECTS:VIEW` |  |
| Project payments – View: file attachments | `PROJECTS:PROJECT_PAYMENTS:VIEW:FILE_ATTACHMENTS` | `FINANCE:PAYMENTS_LEDGER:VIEW` | Also works in the mobile app. |
| Project payments – Create | `PROJECTS:PROJECT_PAYMENTS:CREATE` | `PROJECTS:PROJECT_PAYMENTS:VIEW` |  |
| Project payments – Create: file attachments | `PROJECTS:PROJECT_PAYMENTS:CREATE:FILE_ATTACHMENTS` | `FINANCE:PAYMENTS_LEDGER:VIEW` |  |
| Project payments – Delete | `PROJECTS:PROJECT_PAYMENTS:DELETE` | `PROJECTS:PROJECT_PAYMENTS:VIEW` |  |
| Quotes – View | `PROJECTS:QUOTES:VIEW` | `PROJECTS:VIEW` | See and find quotes and change orders, with their prices. |
| Quotes – Edit: accept | `PROJECTS:QUOTES:ACCEPT` | `PROJECTS:QUOTES:VIEW` | Mark quotes as accepted, and change orders as sent, accepted or declined. |
| Project statuses – View | `PROJECTS:PROJECT_STATUSES:VIEW` |  |  |
| Project statuses – Create | `PROJECTS:PROJECT_STATUSES:CREATE` | `PROJECTS:PROJECT_STATUSES:VIEW`, `PROJECTS:PROJECT_STATUSES:EDIT` |  |
| Project statuses – Edit | `PROJECTS:PROJECT_STATUSES:EDIT` | `PROJECTS:PROJECT_STATUSES:VIEW` |  |
| Project statuses – Delete | `PROJECTS:PROJECT_STATUSES:DELETE` | `PROJECTS:PROJECT_STATUSES:VIEW`, `PROJECTS:PROJECT_STATUSES:EDIT` |  |
| Project types – View | `PROJECTS:PROJECT_TYPES:VIEW` |  |  |
| Project types – Create | `PROJECTS:PROJECT_TYPES:CREATE` | `PROJECTS:PROJECT_TYPES:VIEW` |  |
| Project types – Edit | `PROJECTS:PROJECT_TYPES:EDIT` | `PROJECTS:PROJECT_TYPES:VIEW` |  |
| Project types – Delete | `PROJECTS:PROJECT_TYPES:DELETE` | `PROJECTS:PROJECT_TYPES:EDIT`, `PROJECTS:PROJECT_TYPES:VIEW` |  |

### Assets

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Assets – Create | `ASSETS:CREATE` |  |  |
| Assets – Edit | `ASSETS:EDIT` |  | Also works in the mobile app. |
| Assets – Edit: overrides | `ASSETS:EDIT:OVVERRIDES` | `ASSETS:EDIT` |  |
| Assets – Import | `ASSETS:IMPORT` | `ASSETS:CREATE`, `ASSETS:ASSET_TYPES:CREATE`, `ASSETS:MANUFACTURERS:CREATE` |  |
| Assets – Transfer | `ASSETS:TRANSFER` | `ASSETS:CREATE`, `ASSETS:EDIT`, `ASSETS:DELETE`, `ASSETS:ASSET_TYPES:CREATE`, `ASSETS:ASSET_TYPES:EDIT`, `ASSETS:ASSET_CATEGORIES:VIEW`, `ASSETS:MANUFACTURERS:CREATE` | **Caution:** Allows user to transfer assets to another business. |
| Assets – Archive | `ASSETS:ARCHIVE` |  |  |
| Assets – Delete | `ASSETS:DELETE` |  |  |
| Asset barcodes – View | `ASSETS:ASSET_BARCODES:VIEW` |  |  |
| Asset barcodes – View: scan in app | `ASSETS:ASSET_BARCODES:VIEW:SCAN_IN_APP` |  | Also works in the mobile app. |
| Asset barcodes – Edit: associate unassociated barcodes with assets | `ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS` |  | Also works in the mobile app. |
| Asset barcodes – Delete | `ASSETS:ASSET_BARCODES:DELETE` | `ASSETS:ASSET_BARCODES:VIEW` | Also works in the mobile app. |
| Asset categories – View | `ASSETS:ASSET_CATEGORIES:VIEW` |  |  |
| Asset categories – Create | `ASSETS:ASSET_CATEGORIES:CREATE` | `ASSETS:ASSET_CATEGORIES:VIEW`, `ASSETS:ASSET_CATEGORIES:EDIT` |  |
| Asset categories – Edit | `ASSETS:ASSET_CATEGORIES:EDIT` | `ASSETS:ASSET_CATEGORIES:VIEW` |  |
| Asset categories – Delete | `ASSETS:ASSET_CATEGORIES:DELETE` | `ASSETS:ASSET_CATEGORIES:VIEW` |  |
| Asset file attachments – View | `ASSETS:ASSET_FILE_ATTACHMENTS:VIEW` |  | Also works in the mobile app. |
| Asset file attachments – Create | `ASSETS:ASSET_FILE_ATTACHMENTS:CREATE` |  |  |
| Asset groups – Create | `ASSETS:ASSET_GROUPS:CREATE` |  |  |
| Asset groups – Edit | `ASSETS:ASSET_GROUPS:EDIT` |  |  |
| Asset groups – Edit: assets within group | `ASSETS:ASSET_GROUPS:EDIT:ASSETS_WITHIN_GROUP` |  |  |
| Asset groups – Delete: assets within group | `ASSETS:ASSET_GROUPS:DELETE:ASSETS_WITHIN_GROUP` |  |  |
| Asset type file attachments – View | `ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:VIEW` |  | Also works in the mobile app. |
| Asset type file attachments – Create | `ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE` | `ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:VIEW` |  |
| Asset types – Create | `ASSETS:ASSET_TYPES:CREATE` | `ASSETS:CREATE` | Also works in the mobile app. |
| Asset types – Edit | `ASSETS:ASSET_TYPES:EDIT` |  | Also works in the mobile app. |
| File attachments – Edit | `ASSETS:FILE_ATTACHMENTS:EDIT` |  |  |
| File attachments – Delete | `ASSETS:FILE_ATTACHMENTS:DELETE` |  |  |
| Manufacturers – Create | `ASSETS:MANUFACTURERS:CREATE` |  |  |
| Manufacturers – Edit | `ASSETS:MANUFACTURERS:EDIT` |  |  |

### Clients

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Clients – View | `CLIENTS:VIEW` |  |  |
| Clients – Create | `CLIENTS:CREATE` | `CLIENTS:VIEW` |  |
| Clients – Edit | `CLIENTS:EDIT` | `CLIENTS:VIEW` |  |

### Vendors

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Vendors – View | `VENDORS:VIEW` |  |  |
| Vendors – Create | `VENDORS:CREATE` | `VENDORS:VIEW` |  |
| Vendors – Edit | `VENDORS:EDIT` | `VENDORS:VIEW` |  |
| Vendors – Paperwork: View | `VENDORS:PAPERWORK:VIEW` | `VENDORS:VIEW` | Includes tax forms such as W-9s |
| Vendors – Paperwork: Edit | `VENDORS:PAPERWORK:EDIT` | `VENDORS:PAPERWORK:VIEW` | Includes tax forms such as W-9s |

### Purchase Orders

| Permission | Code | Requires | Notes |
|---|---|---|---|
| Purchase Orders – View | `PURCHASE_ORDERS:VIEW` |  |  |
| Purchase Orders – Create | `PURCHASE_ORDERS:CREATE` | `PURCHASE_ORDERS:VIEW` |  |
| Purchase Orders – Edit | `PURCHASE_ORDERS:EDIT` | `PURCHASE_ORDERS:VIEW` |  |
| Purchase Orders – Issue | `PURCHASE_ORDERS:ISSUE` | `PURCHASE_ORDERS:VIEW` | Also needed to change what an issued purchase order says, and to email one |
| Purchase Orders – Receive | `PURCHASE_ORDERS:RECEIVE` | `PURCHASE_ORDERS:VIEW` | Also to return rented gear, and to reverse either. Changing crew entries or adding assets needs permission for those too |
| Purchase Orders – Delete | `PURCHASE_ORDERS:DELETE` | `PURCHASE_ORDERS:VIEW` |  |

### Vendor Bills

| Permission | Code | Requires | Notes |
|---|---|---|---|
| Vendor Bills – View | `VENDOR_BILLS:VIEW` |  | Bills and their files, payments to vendors, and the [Payables](./payables) page |
| Vendor Bills – Create | `VENDOR_BILLS:CREATE` | `VENDOR_BILLS:VIEW` |  |
| Vendor Bills – Edit | `VENDOR_BILLS:EDIT` | `VENDOR_BILLS:VIEW` | Also to submit and dispute bills, and to void one that hasn't been approved |
| Vendor Bills – Approve | `VENDOR_BILLS:APPROVE` | `VENDOR_BILLS:VIEW` | Also to take back an approval, and to void an approved bill |
| Vendor Bills – Pay | `VENDOR_BILLS:PAY` | `VENDOR_BILLS:VIEW` | Recording and voiding payments, and recording and using credits |

### Locations

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Locations – View | `LOCATIONS:VIEW` |  |  |
| Locations – Create | `LOCATIONS:CREATE` | `LOCATIONS:VIEW` |  |
| Locations – Edit | `LOCATIONS:EDIT` | `LOCATIONS:VIEW` |  |
| Location barcodes – View | `LOCATIONS:LOCATION_BARCODES:VIEW` | `LOCATIONS:VIEW` |  |
| Location file attachments – View | `LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW` | `LOCATIONS:VIEW` |  |
| Location file attachments – Create | `LOCATIONS:LOCATION_FILE_ATTACHMENTS:CREATE` | `LOCATIONS:LOCATION_FILE_ATTACHMENTS:VIEW` |  |

### Maintenance jobs

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Maintenance jobs – View | `MAINTENANCE_JOBS:VIEW` |  |  |
| Maintenance jobs – Edit | `MAINTENANCE_JOBS:EDIT` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: add assets | `MAINTENANCE_JOBS:EDIT:ADD_ASSETS` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: add message to job | `MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: asset blocks | `MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS` |  |  |
| Maintenance jobs – Edit: asset flags | `MAINTENANCE_JOBS:EDIT:ASSET_FLAGS` |  |  |
| Maintenance jobs – Edit: cost | `MAINTENANCE_JOBS:EDIT:COST` | `MAINTENANCE_JOBS:VIEW` | What a repair cost the business. |
| Maintenance jobs – Edit: job due date | `MAINTENANCE_JOBS:EDIT:JOB_DUE_DATE` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: job priority | `MAINTENANCE_JOBS:EDIT:JOB_PRIORITY` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: name | `MAINTENANCE_JOBS:EDIT:NAME` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: status | `MAINTENANCE_JOBS:EDIT:STATUS` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: user assigned to job | `MAINTENANCE_JOBS:EDIT:USER_ASSIGNED_TO_JOB` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Edit: users tagged in job | `MAINTENANCE_JOBS:EDIT:USERS_TAGGED_IN_JOB` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs – Delete | `MAINTENANCE_JOBS:DELETE` | `MAINTENANCE_JOBS:VIEW` |  |
| Maintenance jobs file attachments – Create | `MAINTENANCE_JOBS:MAINTENANCE_JOBS_FILE_ATTACHMENTS:CREATE` | `MAINTENANCE_JOBS:VIEW`, `MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB` |  |

### Finance

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Expenses – View | `FINANCE:EXPENSES:VIEW` |  | View the business's overheads. |
| Expenses – Edit | `FINANCE:EXPENSES:EDIT` | `FINANCE:EXPENSES:VIEW` | Add, change and delete overheads. |
| Liabilities – View | `FINANCE:LIABILITIES:VIEW` |  | View the loans and finance the business owes. |
| Liabilities – Edit | `FINANCE:LIABILITIES:EDIT` | `FINANCE:LIABILITIES:VIEW` | Add and change loans and finance, and record repayments. |
| Payments ledger – View | `FINANCE:PAYMENTS_LEDGER:VIEW` |  | View a list of payments for all projects. |
| Reports – View | `FINANCE:REPORTS:VIEW` | `FINANCE:PAYMENTS_LEDGER:VIEW` | Profit and loss, cash, debtors, pipeline and other financial reports. **Caution:** Shows the business's revenue, costs and profit. |

### Reports

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Reports – View | `REPORTS:VIEW` |  | Asset utilisation, asset register, maintenance and crew reports. |

### Training

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Training – View | `TRAINING:VIEW` |  | Access Training Page in order to complete training. |
| Training – View: draft modules | `TRAINING:VIEW:DRAFT_MODULES` | `TRAINING:VIEW` |  |
| Training – View: user progress in modules | `TRAINING:VIEW:USER_PROGRESS_IN_MODULES` | `BUSINESS:USERS:VIEW:LIST`, `TRAINING:VIEW` |  |
| Training – Create | `TRAINING:CREATE` | `TRAINING:EDIT` |  |
| Training – Edit | `TRAINING:EDIT` | `TRAINING:VIEW:DRAFT_MODULES` |  |
| Training – Edit: certify user | `TRAINING:EDIT:CERTIFY_USER` | `TRAINING:VIEW:USER_PROGRESS_IN_MODULES` |  |
| Training – Edit: revoke user certification | `TRAINING:EDIT:REVOKE_USER_CERTIFICATION` | `TRAINING:EDIT:CERTIFY_USER` |  |

### Files

| Permission | Code | Needs | Notes |
|---|---|---|---|
| File attachments – Edit: sharing settings | `FILES:FILE_ATTACHMENTS:EDIT:SHARING_SETTINGS` |  |  |

### CMS

| Permission | Code | Needs | Notes |
|---|---|---|---|
| CMS pages – View: access log | `CMS:CMS_PAGES:VIEW:ACCESS_LOG` | `CMS:CMS_PAGES:CREATE` |  |
| CMS pages – Create | `CMS:CMS_PAGES:CREATE` |  |  |
| CMS pages – Edit | `CMS:CMS_PAGES:EDIT` | `CMS:CMS_PAGES:CREATE` |  |
| CMS pages – Edit: custom dashboards | `CMS:CMS_PAGES:EDIT:CUSTOM_DASHBOARDS` | `CMS:CMS_PAGES:CREATE` |  |

### Business

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Business settings – View | `BUSINESS:BUSINESS_SETTINGS:VIEW` |  |  |
| Business settings – Edit | `BUSINESS:BUSINESS_SETTINGS:EDIT` | `BUSINESS:BUSINESS_SETTINGS:VIEW` |  |
| Business stats – View | `BUSINESS:BUSINESS_STATS:VIEW` |  |  |
| Roles and permissions – View | `BUSINESS:ROLES_AND_PERMISSIONS:VIEW` |  |  |
| Roles and permissions – Create | `BUSINESS:ROLES_AND_PERMISSIONS:CREATE` | `BUSINESS:ROLES_AND_PERMISSIONS:VIEW` |  |
| Roles and permissions – Edit | `BUSINESS:ROLES_AND_PERMISSIONS:EDIT` |  | **Caution:** Super Administrator position - can give anyone (including themselves) any permissions. |
| Settings – Edit: require two-step verification | `BUSINESS:SETTINGS:EDIT:REQUIRE_MFA` | `BUSINESS:BUSINESS_SETTINGS:VIEW` | **Caution:** Can make every user in the business set up two-step verification for password logins. |
| Settings – Edit: trusted domains | `BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS` |  |  |
| User signup codes – View | `BUSINESS:USER_SIGNUP_CODES:VIEW` |  |  |
| User signup codes – Create | `BUSINESS:USER_SIGNUP_CODES:CREATE` | `BUSINESS:USER_SIGNUP_CODES:VIEW` |  |
| User signup codes – Edit | `BUSINESS:USER_SIGNUP_CODES:EDIT` | `BUSINESS:USER_SIGNUP_CODES:VIEW` |  |
| User signup codes – Delete | `BUSINESS:USER_SIGNUP_CODES:DELETE` | `BUSINESS:USER_SIGNUP_CODES:VIEW` |  |
| Users – View: individual user | `BUSINESS:USERS:VIEW:INDIVIDUAL_USER` |  |  |
| Users – View: list | `BUSINESS:USERS:VIEW:LIST` |  |  |
| Users – Create: add user by email | `BUSINESS:USERS:CREATE:ADD_USER_BY_EMAIL` | `BUSINESS:USERS:VIEW:LIST` |  |
| Users – Edit: archive | `BUSINESS:USERS:EDIT:ARCHIVE` | `BUSINESS:USERS:VIEW:LIST` |  |
| Users – Edit: change role | `BUSINESS:USERS:EDIT:CHANGE_ROLE` | `BUSINESS:USERS:VIEW:LIST` | **Caution:** Allows user to change their own role to any role. |
| Users – Edit: roles and permissions | `BUSINESS:USERS:EDIT:ROLES_AND_PERMISSIONS` | `BUSINESS:USERS:DELETE:REMOVE_FORM_BUSINESS` |  |
| Users – Edit: user thumbnail | `BUSINESS:USERS:EDIT:USER_THUMBNAIL` | `BUSINESS:USERS:DELETE:REMOVE_FORM_BUSINESS` |  |
| Users – Delete: remove from business | `BUSINESS:USERS:DELETE:REMOVE_FORM_BUSINESS` | `BUSINESS:USERS:VIEW:LIST` |  |

## Server permissions

Server permissions are set on the server's **Permissions** page, under **Server admin**.

### User management

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Users – View | `USERS:VIEW` |  |  |
| Users – View: mailings | `USERS:VIEW:MAILINGS` | `USERS:VIEW` |  |
| Users – Edit | `USERS:EDIT` |  |  |
| Users – Edit: notification settings | `USERS:EDIT:NOTIFICATION_SETTINGS` | `USERS:EDIT` |  |
| Users – Edit: suspend | `USERS:EDIT:SUSPEND` | `USERS:VIEW` |  |
| Users – Edit: thumbnail | `USERS:EDIT:THUMBNAIL` | `USERS:EDIT` |  |
| Users – Delete | `USERS:DELETE` | `USERS:VIEW` |  |
| Users – View the site as another user | `USERS:VIEW_SITE_AS` | `USERS:VIEW`, `USERS:EDIT`, `USERS:VIEW:MAILINGS`, `USERS:EDIT:SUSPEND` |  |

### Businesses

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Businesses – View | `INSTANCES:VIEW` |  |  |
| Businesses – Create | `INSTANCES:CREATE` |  | Has no effect while NEW_INSTANCE_ENABLED is set in the configuration, which lets anyone create one. |
| Businesses – Edit | `INSTANCES:EDIT` | `INSTANCES:VIEW` |  |
| Businesses – Delete | `INSTANCES:DELETE` | `INSTANCES:VIEW` |  |
| Businesses – Permanently delete | `INSTANCES:PERMANENTLY_DELETE` | `INSTANCES:DELETE` |  |
| Businesses – Full permissions in every business | `INSTANCES:FULL_PERMISSIONS_IN_INSTANCE` | `INSTANCES:VIEW` |  |
| Use the development site | `USE-DEV` |  | Also works in the mobile app. |

### Permissions management

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Permissions – View | `PERMISSIONS:VIEW` |  |  |
| Permissions – Edit | `PERMISSIONS:EDIT` |  |  |
| Permissions – Edit: user position | `PERMISSIONS:EDIT:USER_POSITION` | `USERS:EDIT`, `USERS:VIEW:OWN_POSITIONS` |  |
| Users – View: own positions | `USERS:VIEW:OWN_POSITIONS` |  |  |

### Assets

| Permission | Code | Needs | Notes |
|---|---|---|---|
| Assets – Edit any asset type | `ASSETS:EDIT:ANY_ASSET_TYPE` |  | Including the shared asset types that belong to no business. |

### Server administration

| Permission | Code | Needs | Notes |
|---|---|---|---|
| View the audit log | `VIEW-AUDIT-LOG` |  |  |
| View analytics | `VIEW-ANALYTICS` | `INSTANCES:VIEW` |  |
| Configuration – Change the server configuration | `CONFIG:SET` |  |  |

