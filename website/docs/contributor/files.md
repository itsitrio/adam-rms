---
sidebar_position: 40
title: Files
---

AnthroRMS keeps files in S3-compatible storage, in a folder on the server (the "Local" driver), or on a WebDAV, SFTP or Azure Blob Storage server, using the s3files table in the database to keep track of them. Each place files are kept is a storage location, a row of the `storageLocations` table: the bucket and the folder set in the configuration are the built-in locations 1 and 2, and take their settings from there. Server admins add others on the File storage page, which keeps their settings (secrets included, so never send `settings()` to a browser: `formValues()` is for that) in `storageLocations_settings`. Each has its own `delivery()` (`server`, `signed` or `public`) and `uploadMethod()` (`server` or `direct`). The code is in `src/common/libs/FileStorage/`: use `FileStorage::forFile($file)` to read a file from whichever location holds it, and `FileStorage::forUpload($type, $instanceId, $size)` to store a new one, which follows the server's rules for where files of a business, a kind or a size are kept. A new file type needs a name in `FileStorage::KINDS` to be given a rule, and an entry in `FileStorage::RECORDS`, which says what record its files belong to and which page shows it: without one, the server admin's Stored files page calls them all "Not in use". Links for browsers come from `bCMS::s3URL`, which checks the user may see the file.

A location whose delivery is `public` gives permanent links that anyone can open, so it may only hold the types marked `public` below. They are listed once, in `FileStorage::PUBLIC_KINDS`, which `s3URL` also uses to decide which files need no login: adding a type there opens its files to everyone. Before putting a file in a location you chose any other way than with `forUpload()` or `move()`, check `$location->accepts($type)`. The providers the page offers for buckets are in `S3FileStorage::PRESETS`.

A location of any type can be read-only (`storageLocations_readOnly`), for an archive. `FileStorage::put()` and `delete()` refuse for one before the type's own code runs, so no caller has to check, and `accepts()` and `takesAnyFile()` are false, so it is never chosen for a new file. `move()` leaves the original behind when it moves a file out of one.

## Uploads in parts

The browser uploader (`src/assets/templates/uppy.twig`) sends a file of up to 25MB whole. A larger one that goes through this server is sent in parts by `src/static-assets/js/partUpload.js`: `api/s3files/partUploadStart.php` checks what it is for and gives it an id, `partUpload.php` adds each part, and `partUploadFinish.php` checks again, stores the file where `forUpload()` says for its real size, and records it. `PartUpload` keeps what has arrived in a folder of its own under PHP's temporary folder, readable only by the web server. Ids are made by the server and belong to the session that started them, and nothing in a request becomes part of a path. The parts are put together here rather than in the bucket because the location can depend on the size, and so that every type of location works the same way. `S3FileStorage::store()` then sends files over 64MB on to the bucket in parts of its own.

`api/s3files/appUploader.php`, which the mobile app uses, still takes a whole file in one request.

## Thumbnails and storing a new file

Whatever stores a new file calls `FileStorage::stored($id, $localFile)` once its row has been inserted, for what is kept alongside the file. It never fails the upload.

For a picture, that is its thumbnails (`Thumbnails`): smaller copies kept in the same location and folder, named after the original with `.thumb-small` or `.thumb-medium` before the extension. They have no `s3files` row: `s3files_thumbnails` holds a bit for each one there is. `s3URL` picks one from the size it is asked for (`{{ id|s3URL("small") }}` in a template) after checking the file may be seen, by setting `$file['thumbnail']`. `FileStorage::key()` then gives the thumbnail's key, so every kind of link leads to it, and the links to `api/file/local.php` and `api/file/stream.php` sign its name too. `FileStorage::move()` and `bin/file-storage.php purge` take care of them.

`stored()` also makes the file's backup copy, if the server admin has chosen a location for those (`storageLocations_backup`): see `FileBackup`. It has the same key there. A copy that couldn't be made is recorded, not reported to the person uploading, and `whereNeeded()` finds the files still without one. The backup location takes nothing else: like a read-only one, `accepts()` and `takesAnyFile()` are false for it, and `whyNoNewFiles()` says why.

## Adding a type of location

Each type is a class that extends `FileStorage`. There are two to build on: `RemoteFileStorage`, for a server whose files always travel through this one, and `HttpFileStorage`, which extends it, for one that has an HTTP address for each file. `WebDavFileStorage` is the shortest example.

1. Write the class. The abstract methods of `FileStorage` say what each must do. Name the ones that write `store()` and `remove()`: `put()` and `delete()` are final, and call them only if the location isn't read-only. Nothing may throw: return `false`, and put a sentence an administrator can act on in `$lastError`, without the server's whole answer or anything secret. Leave it `null` when a file just isn't there, so that `api/file/local.php` can tell that from a server that can't be reached.
2. Give every connection a timeout, and a shorter one while `$this->testing`.
3. Check every setting in `settingsFrom()`, and leave secrets out of `formValues()`. Name secret settings so that `bCMS::isSensitiveAuditLogKey()` recognizes them (`password`, or ending in `_key`, for example), as what is posted is logged without those. If a password is sent to the server, only keep the saved one while the server stays the same.
4. Add it to `FileStorage::TYPES` and `TYPE_NAMES`, and require it at the top of `FileStorage.php`. Its name can be up to 10 characters.
5. Add its fields to the list in `src/api/server/storageLocationSave.php`, and to the form in `src/server/fileStorage.twig`, in an element with the classes `forType` and `for` followed by the type's name.
6. If the server can list what it holds, write `list()`, which the [Stored files page](../hosting/stored-files) uses to look for files without a record. For a type with folders, `listFolders()` does most of it. Without it, the page says the type can't be listed.
7. Add it to `e2e/authenticated/storage-types.spec.ts`, where `roundTrip()` tests what every type must do, with a stand-in for the server like those in `e2e/setup/`.

Nothing else should ask what type a location is. Links to its files, the rules, moving, image processing and `bin/file-storage.php` all work through the methods of `FileStorage`.

## The s3files table

Most of the columns are fields related to the S3 specification for retrieving files, but some are added to make it easier to find files across the application.

| Column Name | Purpose |
|-------------|---------|
| s3files_id | AnthroRMS id for the file |
| instances_id | Associated instance for the file - all files must belong to exactly one instance |
| s3files_path | The path to the file in the S3-compatible storage or the local storage folder, set by file handlers in bCMS. Should not inlcude a leading `/` |
| s3files_storage | The type of the storage location that holds the file: one of `FileStorage::TYPES` |
| storageLocations_id | The storage location that holds the file. Empty means the built-in location of the type above. |
| s3files_name | The user-facing name for the file |
| s3files_filename | The name of the file as it is stored in the S3-compatible storage (not including the path and extension) |
| s3files_extension | The file extension (no .) |
| s3files_original_name | The filename when originally uploaded, should be immutable (includes extension) |
| s3files_meta_size | Size of the file in bytes |
| s3files_thumbnails | Which thumbnails the file has: the bits of `Thumbnails::SIZES`. 0 if it needs none or can't have any, and empty if that hasn't been tried |
| s3files_backupLocation, s3files_backupTime | The location that holds the file's backup copy, and when it was made |
| s3files_backupError | Why the last attempt at a backup copy failed |
| s3files_missingSince | When the file was first found not to be where it should be. Empty if it was there when last looked for |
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
