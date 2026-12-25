---
sidebar_position: 40
title: Files
---

AnthroRMS keeps files in S3-compatible storage or in a folder on the server (the "Local" driver), using the s3files table in the database to keep track of them. Each place files are kept is a storage location, a row of the `storageLocations` table: the bucket and the folder set in the configuration are the built-in locations 1 and 2, and take their settings from there. Server admins add others on the File storage page, which keeps their settings (secrets included, so never send `settings()` to a browser: `formValues()` is for that) in `storageLocations_settings`. Each has its own `delivery()` (`server`, `signed` or `public`) and `uploadMethod()` (`server` or `direct`). The code is in `src/common/libs/FileStorage/`: use `FileStorage::forFile($file)` to read a file from whichever location holds it, and `FileStorage::forUpload($type, $instanceId, $size)` to store a new one, which follows the server's rules for where files of a business, a kind or a size are kept. A new file type needs a name in `FileStorage::KINDS` to be given a rule. Links for browsers come from `bCMS::s3URL`, which checks the user may see the file.

A location whose delivery is `public` gives permanent links that anyone can open, so it may only hold the types marked `public` below. They are listed once, in `FileStorage::PUBLIC_KINDS`, which `s3URL` also uses to decide which files need no login: adding a type there opens its files to everyone. Before putting a file in a location you chose any other way than with `forUpload()` or `move()`, check `$location->accepts($type)`. The providers the page offers for buckets are in `S3FileStorage::PRESETS`.

Most of the columns are fields related to the S3 specification for retrieving files, but some are added to make it easier to find files across the application.

| Column Name | Purpose |
|-------------|---------|
| s3files_id | AnthroRMS id for the file |
| instances_id | Associated instance for the file - all files must belong to exactly one instance |
| s3files_path | The path to the file in the S3-compatible storage or the local storage folder, set by file handlers in bCMS. Should not inlcude a leading `/` |
| s3files_storage | The type of the storage location that holds the file: `S3` or `Local` |
| storageLocations_id | The storage location that holds the file. Empty means the built-in location of the type above. |
| s3files_name | The user-facing name for the file |
| s3files_filename | The name of the file as it is stored in the S3-compatible storage (not including the path and extension) |
| s3files_extension | The file extension (no .) |
| s3files_original_name | The filename when originally uploaded, should be immutable (includes extension) |
| s3files_meta_size | Size of the file in bytes |
| s3files_meta_public | Whether the file is publically accessible or only available to those in the associated `instances_id` - not actually used anywhere |
| s3files_shareKey | Key used for sharing the file with public, for "anyone with the link" style sharing |
| s3files_meta_type | The type of the file - see below |
| s3files_meta_subType | Depends what it is - each module that uses the file handler will be setting this for themselves. Usually it's the primary key of the row to which that file relates (like the asset type id of an asset type thumbnail) | 
| s3files_meta_uploaded | Date of when file was uploaded - set by the database |
| users_userid | Who uploaded the file |
| s3files_meta_deleteOn | Marker to delete this file on this set date, used to soft-delete files for 30 days before deletion |
| s3files_meta_physicallyStored | If we have the file it's 1 - if we deleted it it's 0 but the "deleteOn" is set. If we lost it, it's 0 with a null "delete on" |

## File Types 

Each file has an associated file type, which is used to filter files and decide various properties:

- `ignore instance` - File is visible to all **authenticated** users
- `public` - File is visible to **un-authenticated** users

Files default to private and instance aware, and only specific types vary.

| ID | File Type | Restrictions |
|----|-----------|--------------|
| 0 | Unknown | |
| 1 | _unused_ | _n/a_ |
| 2 | Asset type thumbnail | `ignore instance`, `public` |
| 3 | Asset type file attachment | |
| 4 | Asset file attachment | |
| 5 | Instance thumbnail | `ignore instance`, `public` |
| 6 | _unused_ | _n/a_ |
| 7 | Project file | |
| 8 | Maintenance job file | |
| 9 | User thumbnail | `ignore instance` |
| 10 | Instance email header image | `ignore instance`, `public` |
| 11 | Location file attachment | |
| 12 | Training Module thumbnail | |
| 13 | Training Module image upload for an individual step of a module | |
| 14 | Project payment file attachment | |
| 15 | Public site file attachement | `ignore instance`, `public` | 
| 16 | Public site homepage content image | `ignore instance`, `public` | 
| 17 | Public site homepage header image | `ignore instance`, `public` | 
| 18 | Project vacant role - application attachment | |
| 19 | CMS page image upload | |
| 20 | Project Invoice | | 
| 21 | Project Quote | |
| 22 | Project Delivery Note | |
| 23 | Purchase Order | |
| 24 | Vendor paperwork | Needs `VENDORS:PAPERWORK:VIEW`, and can't be shared |
| 25 | Purchase Order receipt: a packing slip or timesheet | The subtype is the receipt's ID. Needs `PURCHASE_ORDERS:VIEW`, and can't be shared |
| 26 | A vendor's bill | The subtype is the bill's ID (`vendorBills_id`). Needs `VENDOR_BILLS:VIEW`, and can't be shared |
| 28 | Project Change Order | |
| 29 | Project Call Sheet | |
