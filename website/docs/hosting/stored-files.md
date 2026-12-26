---
sidebar_position: 22.5
title: Stored Files
help_for: [server/files.php]
---

The **Stored files** page of the server admin lists every file kept in AnthroRMS's [storage locations](./s3-storage), across all businesses, and what each one belongs to. Use it to find out what is taking up room, to track down a file, or to tidy up a location. It needs the `CONFIG:SET` server permission.

## What the list shows

Each row has the file's name, kind and size, the business it belongs to, who uploaded it and when, the location that holds it, and whether it has a [backup copy](./s3-storage#backup-copies) if you keep those. **Belongs to** links to the asset, project, purchase order or other record it was uploaded for. A record of another business opens after you agree to switch to that business.

Search by name, or narrow the list by location, business, kind of file or status:

- **In use**: the record the file was uploaded for is still there.
- **Not in use**: that record was deleted, or no longer uses the file, such as a user's previous picture. AnthroRMS keeps these files in case the record is restored.
- **Deleted**: the file was deleted, but is still stored until you [remove deleted files](./s3-storage#removing-deleted-files) for good.
- **Missing**: the file wasn't in its location when that was [last checked](./s3-storage#restoring-files).
- **No backup copy**: shown if you have chosen a location for backup copies.

## Opening files

**Open** and **Download** work for any file of any business, including kinds that a business only shows to some of its users, such as vendor paperwork and bills. Each use is recorded in the [audit log](./server-activity) with the file's name and your user. Deleted files can't be opened.

Files can't be deleted from the list. Delete a file from the page of the record it belongs to.

## Files AnthroRMS has no record of {#unlinked-files}

**Scan for unlinked files** looks through everything in one location for files that aren't in the list. These may be left from an upload that didn't finish, or have been put there by something else. Scanning changes nothing, but it can take a while for a location with many files, so keep the page open. You can stop it at any time.

The scan doesn't list [thumbnails](./s3-storage#thumbnails) or anything else AnthroRMS stores for itself. It only counts, and doesn't list:

- copies of files whose record says they are kept elsewhere or have been removed, which can be left behind when files are moved
- files stored in the last hour, which may be about to get their record

You can download each file found, or **Delete from storage**. Deleting can't be undone, and is recorded in the audit log. Nothing can be deleted from a [read-only](./s3-storage#read-only) location.

:::warning

A file with no record isn't always one nobody needs. If two copies of AnthroRMS share a bucket or folder, each one lists the other's files here. If you restored an older backup of the database, files uploaded since then are listed too. Check before you delete anything.

:::

In a folder on the server, a file whose name has characters AnthroRMS doesn't use is listed, but can only be opened or deleted on the server itself.
