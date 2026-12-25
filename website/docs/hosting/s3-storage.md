---
sidebar_position: 22
title: File & Image Storage
help_for: [server/fileStorage.php]
---

AnthroRMS can keep uploaded images and files (asset photos, project documents, invoices, user pictures and so on) in one or more **storage locations**. There are five types:

- **A folder**: a folder on the AnthroRMS server. Nothing else needs setting up, which makes it the simplest choice for most self-hosted installations. Keep the folder on a volume (in Docker) and back it up along with the database.
- **A bucket**: a bucket in [AWS S3](https://aws.amazon.com/s3/) or an S3-compatible service such as [Cloudflare R2](https://developers.cloudflare.com/r2/), [Backblaze B2](https://www.backblaze.com/), [DigitalOcean Spaces](https://www.digitalocean.com/products/spaces) or MinIO.
- **[WebDAV](#webdav)**: a folder in Nextcloud, ownCloud, a NAS or anything else that speaks WebDAV.
- **[SFTP](#sftp)**: a folder on a server you can reach over SSH.
- **[Azure](#azure)**: a container in Azure Blob Storage.

For a network share (SMB, NFS and the like), mount it on the AnthroRMS server and add it as a [folder](#network-shares).

A folder and a bucket are built in, called **Local folder** and **S3 bucket**. Their details are settings on the **File Storage** tab of the [configuration page](./configuration-reference#file-storage), and many installations only ever need one of them. You can add as many more as you like on the [File storage page](#storage-locations), each with its own way of getting files to and from people's browsers.

Whichever you choose, set **File storage enabled** to `Enabled`, or nobody can upload files.

New files go to the location the **File storage driver** setting names, unless a [rule](#keeping-some-files-in-each-place) sends them to another. AnthroRMS remembers which location holds each file, so changing where new files go only affects files uploaded from then on: existing files keep working from where they are. To move them, see [Moving files between locations](#moving-files-between-drivers).

A server administrator can also limit how much each business stores, or turn files off for one business, on the [Businesses](./server-businesses) page.

## Storage locations {#storage-locations}

Click **Server admin** at the bottom of the menu on the left, then **File storage**. You need the **Change the server configuration** server permission (`CONFIG:SET`). The page lists every location: where it is, how files get to and from it, how many it holds, and what's missing if it isn't set up.

**Add a location** adds a location of any type:

- For a **bucket**, choose the provider, and the form asks for what that provider needs. AnthroRMS works out the rest, and shows it under **Advanced connection settings**, where you can change any of it.
- For a **folder**, give its absolute path. It can't be inside the web root (`src`), and the web server must be able to write to it. In Docker, mount a volume there so the files outlive the container.
- For the others, see [WebDAV](#webdav), [SFTP](#sftp) and [Azure Blob Storage](#azure).

| Provider | What it asks for | Endpoint it uses |
|----------|------------------|------------------|
| Cloudflare R2 | Account ID | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
| AWS S3 | Region | `https://s3.<REGION>.amazonaws.com` |
| Backblaze B2 | Region | `https://s3.<REGION>.backblazeb2.com` |
| DigitalOcean Spaces | Region | `https://<REGION>.digitaloceanspaces.com` |
| Wasabi | Region | `https://s3.<REGION>.wasabisys.com` |
| Google Cloud Storage | Nothing more. The access key must be an [HMAC key](https://cloud.google.com/storage/docs/authentication/hmackeys) | `https://storage.googleapis.com` |
| MinIO or another service | Endpoint | The one you give |

All of them also need the bucket's name, an access key ID and a secret access key.

Once saved, a location's secrets (such as a secret access key, a password or a private key) are never shown again: leave them blank when you edit the location to keep the ones it has. If you change the server a password is for, enter the password again.

**Test connection** stores a small file in the location, reads it back and deletes it, and says which step failed if one did. For a location with [public links](#public-links), it also opens the file by its public link. For a [read-only](#read-only) location, it only reads.

**Edit** changes a location. If you change where it points, its files aren't moved, so only do that if they are already in the new place. For the built-in bucket, only how its files travel and whether it is read-only can be changed here, and for the built-in folder, only whether it is read-only.

**Delete** removes a location from AnthroRMS, and leaves the place itself alone. A location that still holds files can't be deleted until you [move them](#moving-files-between-drivers), nor can one that new files are still sent to. The built-in locations can't be deleted.

### What each location holds, and whether it works {#usage-and-health}

For each location the page shows how many files it holds and how much room they take, by kind and by business, the largest first. Files that were deleted but haven't been [removed](#removing-deleted-files) yet are counted too. Backup copies and thumbnails aren't. To see the files themselves and what each belongs to, or to look for files AnthroRMS has no record of, choose **Browse files**, which opens the [Stored files](./stored-files) page.

It also shows how the location did when it was last tested: when it last worked, and if it didn't, when and why. **Test connection** tests one now. To hear about a problem before your users do, test them all on a schedule with:

```sh
docker exec --user www-data adamrms php bin/file-storage.php health
```

It exits with `1` if any location isn't working, so it suits cron or a monitoring tool. A built-in location that was never set up and that nothing uses is passed over. Like the button, it stores, reads back and deletes a small file, or for a [read-only](#read-only) location, only reads. For example, this line in the server's `/etc/cron.d/adamrms` runs it every hour, and cron emails you what it says only when something is wrong:

```
0 * * * * root out=$(docker exec --user www-data adamrms php bin/file-storage.php health 2>&1) || echo "$out"
```

### How files travel {#delivery}

Each bucket has its own choice of how browsers download files from it:

- **Through this server**: AnthroRMS fetches the file and passes it on. Browsers never reach the bucket, so it can be private. The best choice for files that need a login.
- **Signed links to the bucket**: browsers download from the bucket itself, with links signed by AnthroRMS that expire.
- **Public links**: browsers download from a public address, with permanent links. See [Public links](#public-links).

and how they upload to it:

- **Through this server**: the bucket needs no CORS policy. [Large files](#large-uploads) are sent in parts.
- **From the browser straight to the bucket**: files don't pass through your server, so its limits don't apply. The bucket needs a CORS policy that allows uploads from your site.

**Follow the server setting** does what [File transfer mode](#file-transfer-mode) says for both. Files in a location of any other type always go through this server, both ways, with links that are signed and expire. Browsers never need to reach the place that holds them.

### Large files {#large-uploads}

A file over 25MB that goes through your server is uploaded in parts, so it isn't held back by PHP's upload limits or by a proxy that refuses large requests. If the connection drops, the browser tries again and carries on from where it stopped. If the page was closed, add the same file again within a day, in the same login, to carry on with it.

Two settings on the **File Storage** tab of the [configuration page](./configuration-reference#file-storage) control this:

- **Largest file uploaded through the server** is 1024MB (1GB) to start with. Set it to `25` to turn uploads in parts off.
- **Size of each part of a large upload** is 10MB to start with. Lower it if a proxy in front of AnthroRMS refuses requests that large: nginx, for one, only allows 1MB unless its `client_max_body_size` is raised.

The parts are put together in PHP's temporary folder (`/tmp` in the Docker image) before the file goes to its location, so that folder's disk needs room for each file being uploaded. If you run several AnthroRMS servers behind a load balancer, each person's requests must keep going to the same one. What is left of an upload that was given up is removed after a day, when somebody next uploads a large file, or by running `php bin/file-storage.php clean-uploads` as the web server's user.

Files that browsers upload straight to a bucket aren't affected by any of this. Nor is the mobile app, which sends each file whole, up to PHP's limits.

### Public links {#public-links}

A bucket that has a public address, such as a Cloudflare R2 bucket connected to a domain of your own, can give browsers plain links like `https://files.example.com/uploads/...`. They load quickly and are easy for a CDN to keep, because they never change.

:::danger
**Public links are permanent, and anyone who has one can open the file**, without logging in.

- A file deleted in AnthroRMS can still be opened by its public link until it is removed from the bucket (and from the cache of any CDN in front of it).
- Everything in the bucket can be opened at the public address, whether or not AnthroRMS knows about it. Use a bucket that holds nothing else, including copies left behind when files were moved out of it.
:::

So only files that AnthroRMS already shows without a login can be kept in a location with public links:

- Asset type pictures
- Business logos and email header pictures
- The public site's files and pictures

AnthroRMS keeps every other file out of it: it can't be where all other files go, or be chosen for a business or for large files; only rules for those kinds of file can name it; and moving files to it takes only those kinds. You can't give an existing location public links while it holds any other kind of file, deleted ones included, or share its bucket with a location that isn't public.

Downloads that must be saved rather than opened still go through your server, as a plain link can't ask for that.

Choose **Through this server** for uploads to a public location if you can. AnthroRMS then decides each file's type, so that nobody can upload a web page and have it open at your public address.

### Example: Cloudflare R2 with a private and a public bucket {#r2-example}

This keeps everything in one private bucket, except asset type pictures, which load straight from Cloudflare.

**The private bucket**, for everything else:

1. In the Cloudflare dashboard, create an R2 bucket, such as `rms-private`. Don't give it public access or a custom domain.
2. Under **R2 → Manage R2 API Tokens**, create a token with **Object Read & Write** for the bucket. Note its access key ID and secret access key, and your account ID.
3. On the File storage page, click **Add a location**. Name it `Private files`, choose **Cloudflare R2**, and enter the bucket's name, the access key ID, the secret access key and the account ID.
4. Choose **Through this server** for both downloads and uploads, and click **Save location**.
5. Click **Test connection**.
6. Under **Where new files go**, choose it for **Everything else**, and click **Save rules**.

**The public bucket**, for asset type pictures:

1. Create a second R2 bucket, such as `rms-public`, and a token for it. (One token can cover both buckets.)
2. In the bucket's settings, connect a custom domain, such as `files.example.com`. The domain has to be on your Cloudflare account.
3. Add another location, named `Public pictures`, with the second bucket's details.
4. Choose **Public links** for downloads, enter `https://files.example.com` as the **Public URL**, and choose **Through this server** for uploads. Save it.
5. Click **Test connection**, which also checks that `https://files.example.com` opens the bucket's files. A domain can take a few minutes to start working.
6. Under **Where new files go**, choose it for **Asset type pictures**, and click **Save rules**.

Files you already have stay where they are. To move them, use **Move files to match the rules**.

If a bucket is in one of Cloudflare's jurisdictions, such as the EU, enter its own endpoint under **Advanced connection settings**: `https://<ACCOUNT_ID>.eu.r2.cloudflarestorage.com`.

**Uploading straight to R2.** To let browsers upload to a bucket themselves, choose **From the browser straight to the bucket**, and add this CORS policy in the bucket's settings, with your Root URL as the origin:

```json
[
  {
    "AllowedOrigins": ["https://rms.example.com"],
    "AllowedMethods": ["PUT"],
    "AllowedHeaders": ["Content-Type"],
    "ExposeHeaders": ["ETag"],
    "MaxAgeSeconds": 3600
  }
]
```

Browsers then upload to the `r2.cloudflarestorage.com` address, not to your custom domain, which can't take signed uploads.

### WebDAV {#webdav}

1. Create a folder for AnthroRMS's files on the WebDAV server. AnthroRMS makes the folders inside it, but not the folder itself.
2. On the File storage page, click **Add a location** and choose **WebDAV folder**.
3. Enter the folder's WebDAV **address**. In Nextcloud and ownCloud it looks like `https://cloud.example.com/remote.php/dav/files/<USERNAME>/<FOLDER>`. Write a space in it as `%20`, and an `@` as `%40`.
4. Enter the **username** and **password**. If the account uses two-factor login, create an app password for AnthroRMS. A separate account that can only see this folder is safest.
5. Save it, and click **Test connection**.

The server must accept basic authentication. Use an `https://` address: with `http://`, the password and the files travel unencrypted, which the page warns about. The server's certificate must be one that the AnthroRMS server trusts.

### SFTP {#sftp}

1. Create a user for AnthroRMS on the SFTP server, and a folder it can write to.
2. On the File storage page, click **Add a location** and choose **SFTP server**.
3. Enter the **server**, the **port** (22 if you leave it blank) and the **username**, and choose whether to log in with a password or a private key. The key can be in OpenSSH, PEM, PKCS#8 or PuTTY format. If it has a passphrase, enter that too: it is used once to unlock the key, which is then stored without it.
4. Enter the **folder**, such as `/srv/rms`. Leave it blank for the one the user starts in.
5. Enter the **host key fingerprint**, as described below.
6. Save it, and click **Test connection**.

The host key fingerprint proves that AnthroRMS is talking to your server and not to another one pretending to be it. If the fingerprint is wrong, AnthroRMS disconnects before it sends the username or password. To find it, run this on the SFTP server itself:

```sh
for key in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf "$key"; done
```

It lists a fingerprint, starting `SHA256:`, for each of the server's keys. AnthroRMS uses one of them, normally the `ED25519` one. If that isn't the right one, **Test connection** says which fingerprint it saw. Only use it if it is on the list.

If you leave the fingerprint blank, **the server's identity isn't checked**, and the page says so. If the server's host key is ever replaced, its files can't be opened until you enter the new fingerprint.

AnthroRMS makes a new connection for each file it opens, so a page with many pictures is slower than from a folder or a bucket. SFTP is best for documents and archives.

### Azure Blob Storage {#azure}

1. In the Azure portal, create a storage account and a **container** in it. Keep the container's access level **Private**.
2. Under **Security + networking → Access keys**, copy one of the account's two keys. **Allow storage account key access** must be enabled in the account's configuration.
3. On the File storage page, click **Add a location** and choose **Azure Blob Storage**.
4. Enter the **storage account name**, the **container name** and the **account key**. Leave the **endpoint** blank, unless the account is in a national cloud (such as `https://<ACCOUNT>.blob.core.usgovcloudapi.net`) or you use the Azurite emulator (`http://<HOST>:10000/<ACCOUNT>`).
5. Save it, and click **Test connection**.

The account key gives access to everything in the storage account, so use an account that holds nothing else. A file can be up to 5000 MiB, though [your server's own limit](#large-uploads) is usually lower.

### Network shares (SMB and NFS) {#network-shares}

Mount the share on the AnthroRMS server with the operating system's own tools, such as `/etc/fstab` or a Docker volume, and add it as a **folder**. The web server (user id 33, `www-data`, in the Docker image) must be able to write to it, unless the location is [read-only](#read-only). Make sure the share is mounted before AnthroRMS starts, or files would go in the empty folder underneath it.

## Read-only locations {#read-only}

Turn on **Read-only** when you add or edit a location to keep it as an archive: AnthroRMS reads files from it, and never adds, changes or deletes any there. It can be a location of any type, including the built-in ones, and one that already holds files.

- No new file is sent to it, whatever the rules say, and it can't be chosen in them.
- Files can't be moved to it. They can be moved from it, but the originals always stay, even if you chose to delete them.
- **Move files to match the rules** leaves its files alone. Use one of the other buttons to move them.
- Files deleted in AnthroRMS disappear from it as usual, but aren't [permanently removed](#removing-deleted-files) from the archive.
- **Test connection** only reads one of its files, or lists the location if it holds none.

A location that new files are still sent to can't become read-only: change the [rules](#keeping-some-files-in-each-place) first. Nor can a location share a bucket or folder with one that isn't read-only, as what is deleted from one could be the other's.

A read-only folder only has to be readable by the web server. For a stronger guarantee, also give AnthroRMS credentials that can only read, or mount the folder read-only.

## Local storage

This is the built-in folder. Set these on the configuration page, or with the environment variables shown:

| Setting | Environment variable | Value |
|---------|----------------------|-------|
| File storage enabled | `CONFIG_FILES_ENABLED` | `Enabled` |
| File storage driver | `CONFIG_FILES_STORAGE_DRIVER` | `Local` |
| Local file storage folder | `CONFIG_FILES_LOCAL_PATH` | The absolute path of the folder to keep files in. Defaults to `storage` in the AnthroRMS folder, which is `/var/www/html/storage` in the Docker image |

The folder must be writable by the web server, and should not be inside the web root (`src`). AnthroRMS serves the files itself, checking that the person may see each one, and the links it hands out are signed and expire, so a link to a private file can't be guessed or kept for later.

With Docker, mount a volume at `/var/www/html/storage` so the files are kept when the container is replaced:

```yaml
services:
  adamrms:
    image: ghcr.io/itsitrio/adam-rms:latest
    environment:
      - CONFIG_FILES_ENABLED=Enabled
      - CONFIG_FILES_STORAGE_DRIVER=Local
    volumes:
      - adamrms_files:/var/www/html/storage
volumes:
  adamrms_files: {}
```

A named volume like this one is created writable by the container's web server. If you use a folder on the host instead (a bind mount, such as `./files:/var/www/html/storage`), make sure user id 33 (`www-data`) can write to it.

Uploads pass through the web server. See [Large files](#large-uploads) for how big they can be.

## S3 storage

This is the built-in bucket. The advice for each provider below also applies to a bucket you [add as a location](#storage-locations), where the form fills in most of it.

Set **File storage driver** to `S3` and fill in the bucket's details:

| Setting | What to put |
|---------|-------------|
| AWS Server Key | The access key ID |
| AWS Server Secret Key | The secret access key |
| AWS S3 Bucket Name | The bucket's name |
| AWS S3 Bucket Region | The bucket's region, such as `us-east-1` |
| AWS S3 Bucket Browser Endpoint | The S3 endpoint browsers use, such as `https://s3.us-east-1.amazonaws.com` |
| AWS S3 Bucket Server Endpoint | The S3 endpoint the AnthroRMS server uses: usually the same as the browser endpoint |
| Should path-style requests be sent to the upload endpoint? | `Disabled` for AWS; `Enabled` for MinIO and Cloudflare R2 |
| File transfer mode | `Direct` or `Server`: see below |

Every setting has an environment variable too: see the [configuration reference](./configuration-reference#file-storage).

### File transfer mode

How files get between people's browsers and the built-in bucket, and any other whose location is set to follow the server setting:

- **Direct** (the default): browsers upload files straight to the bucket, and download them from it, using links signed by AnthroRMS that expire. Files don't pass through your server. The **browser endpoint** must be reachable from people's browsers, and the bucket needs a CORS policy that allows uploads from your site (see the examples below).
- **Server**: every upload and download goes through AnthroRMS, which reaches the bucket using the **server endpoint**. Browsers are never told the bucket's address, the bucket can stay private, and it needs no CORS policy. [Large files](#large-uploads) are sent in parts, and all file traffic passes through your server, so allow for the extra bandwidth. Browsers keep the files they're sent for up to an hour, so a picture shown on many pages is fetched from the bucket at most once an hour per browser; links therefore last until the end of the hour after they're made, rather than for exactly as long as asked.

Server mode is the simplest way to use [Cloudflare R2](#cloudflare-r2), and a good choice for a bucket on a private network. Files kept anywhere but a bucket always go through AnthroRMS, whatever this setting says. On the File storage page, each bucket can choose [its own way](#delivery) instead.

### Cloudflare R2

These steps set R2 up as the built-in bucket. To use more than one, or public links, see [the example above](#r2-example).

1. Create a bucket in the Cloudflare dashboard. It doesn't need public access or a custom domain.
2. Under **R2 → Manage R2 API Tokens**, create a token with **Object Read & Write** for the bucket, and note its access key ID and secret access key.
3. On the configuration page, set:
   - **File transfer mode**: `Server`
   - **AWS Server Key** and **AWS Server Secret Key**: the token's access key ID and secret access key
   - **AWS S3 Bucket Name**: the bucket's name
   - **AWS S3 Bucket Server Endpoint**: `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`, the S3 API address shown on the bucket's settings page
   - **AWS S3 Bucket Region**: `auto`
   - **Should path-style requests be sent to the upload endpoint?**: `Enabled`

The browser endpoint and CloudFront settings aren't used in Server mode.

### AWS S3

1. Create a bucket. Keep **Block all public access** turned on: AnthroRMS only hands out signed links.
2. Create an IAM user for AnthroRMS, give it this policy (replace `<BUCKETNAME>`), and create an access key for it:

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Effect": "Allow",
         "Action": ["s3:PutObject", "s3:GetObject", "s3:DeleteObject", "s3:AbortMultipartUpload"],
         "Resource": "arn:aws:s3:::<BUCKETNAME>/*"
       },
       {
         "Effect": "Allow",
         "Action": "s3:ListBucket",
         "Resource": "arn:aws:s3:::<BUCKETNAME>"
       }
     ]
   }
   ```

   `s3:DeleteObject` is only used when you move files out of the bucket and choose to delete the originals, or remove backup copies; leave it out if you prefer. `s3:ListBucket` lets AnthroRMS tell a [missing file](#restoring-files) from one it can't read.

3. For Direct mode, give the bucket a CORS policy (under **Permissions → Cross-origin resource sharing**) that allows your site to upload. Replace the address with your Root URL:

   ```json
   [
     {
       "AllowedHeaders": ["*"],
       "AllowedMethods": ["PUT", "GET", "HEAD"],
       "AllowedOrigins": ["https://rms.example.com"],
       "ExposeHeaders": ["ETag"],
       "MaxAgeSeconds": 3600
     }
   ]
   ```

4. On the configuration page, set the key, secret, bucket name and region, and both endpoints to `https://s3.<REGION>.amazonaws.com` (for example `https://s3.us-east-1.amazonaws.com`).

#### CloudFront

Downloading files through [CloudFront](https://aws.amazon.com/cloudfront/) is optional, and makes them load faster for people far from the bucket's region. AnthroRMS signs each CloudFront link with your key, so the distribution can stay private.

1. Create a distribution with the bucket as its origin, using origin access control so only CloudFront can read the bucket.
2. In the distribution's cache policy, include the query string `response-content-disposition`, which AnthroRMS uses to say whether a file opens in the browser or downloads, and under what name.
3. Create a public key and key group, restrict viewer access to it, and keep the private key.
4. On the configuration page, set **AWS CloudFront Enabled** to `Enabled`, and fill in **AWS CloudFront Private Key** (the whole PEM key), **AWS CloudFront Key Pair ID** (the public key's ID) and **AWS S3 CDN Endpoint** (the distribution's address, such as `https://d1234abcd.cloudfront.net`, without a trailing slash).

Uploads still go to the bucket's endpoint; only downloads use CloudFront.

### Backblaze B2

1. Create a private bucket and an application key with read and write access to it.
2. Set the bucket's info, so browsers and CDNs can keep files for a while:

   ```json
   {"cache-control":"public, max-age=900, s-maxage=3600, stale-while-revalidate=900, stale-if-error=3600"}
   ```

3. For Direct mode, give the bucket a CORS policy. With the [AWS CLI](https://aws.amazon.com/cli/) set up with your Backblaze key, save this as `cors.json` (replace the address with your Root URL):

   ```json
   {
     "CORSRules": [
       {
         "AllowedHeaders": ["*"],
         "AllowedMethods": ["PUT", "GET", "HEAD"],
         "AllowedOrigins": ["https://rms.example.com"],
         "ExposeHeaders": ["etag", "x-bz-content-sha1"],
         "MaxAgeSeconds": 86400
       }
     ]
   }
   ```

   and apply it, using your bucket's endpoint:

   ```sh
   aws s3api put-bucket-cors --bucket=<BUCKETNAME> --endpoint-url=https://s3.<REGION>.backblazeb2.com --cors-configuration=file://cors.json
   ```

4. On the configuration page, set the application key's ID and key, the bucket name, the region (the part of the endpoint after `s3.`, such as `us-west-004`), and both endpoints to `https://s3.<REGION>.backblazeb2.com`.

### MinIO and other S3-compatible services

Most S3-compatible services work with **path-style requests** enabled and both endpoints set to the service's S3 API address. If AnthroRMS reaches the service by a different address than browsers do (for example MinIO's container name in Docker), put the address browsers use in the browser endpoint and the one the server uses in the server endpoint, or use Server mode so browsers never need to reach it. MinIO's S3 API is on port 9000 by default; port 9001 is its web console.

### Thumbnails {#thumbnails}

When a picture is uploaded, AnthroRMS makes two smaller copies of it, 400 and 1000 pixels along the longest side, and keeps them beside it in the same location. Pages that show pictures small, such as lists of assets, load those instead of the whole picture. They are made for `jpg`, `jpeg`, `jfif`, `png`, `gif` and `webp` files of up to 50MB and 60 megapixels. Animations, and pictures that are small already, are shown as they are.

Thumbnails follow their picture: the same people can see them, they move with it, and they are removed with it. They don't count towards a business's storage limit or the number of files. In a [read-only](#read-only) location none are added.

Pictures uploaded before AnthroRMS made thumbnails keep loading whole until you make theirs: click **Make thumbnails** on the File storage page, under **Look after stored files**, or run:

```sh
docker exec -it --user www-data adamrms php bin/file-storage.php thumbnails
```

`--all` makes every picture's again, and `--limit=100` works in batches. If you don't use the Docker image, PHP's `gd` extension needs JPEG and WebP support for pictures of those kinds.

### Cloudflare Image Transformations

If your site is on Cloudflare, [Cloudflare Image Transformations](https://developers.cloudflare.com/images/transform-images/) can resize images and keep them in Cloudflare's cache. Set **Cloudflare Image Transformation Domain** to a domain on your Cloudflare account that has transformations turned on, such as `https://cdn.yourdomain.com`, without a trailing slash.

Links to images (`jpg`, `jpeg`, `png`, `gif`, `webp`, `avif`, `svg`, `bmp`, `tiff`, `tif` and `ico` files) then go through that domain:

```
https://cdn.yourdomain.com/cdn-cgi/image/onerror=redirect/<ORIGINAL_URL>
```

where `<ORIGINAL_URL>` is the link to the file, or to its [thumbnail](#thumbnails) if it has one that is large enough. Where AnthroRMS shows an image small, it asks for a smaller copy:

| Size | Cloudflare options |
|------|-------------------|
| `tiny` | `width=50,fit=scale-down` |
| `small` | `width=100,fit=scale-down` |
| `medium` | `width=500,fit=scale-down` |
| `large` | `width=1000,fit=scale-down` |

so a small image's link starts `https://cdn.yourdomain.com/cdn-cgi/image/onerror=redirect,width=100,fit=scale-down/`. If Cloudflare can't transform an image, `onerror=redirect` sends the browser to the original. Other files are downloaded directly.

## Keeping some files in each place

With more than one location set up, rules can send some new files to one and the rest to others: for example, pictures on the server where they load quickly, and large files in the bucket where space is cheap.

Click **Server admin** at the bottom of the menu on the left, then **File storage**, and set the rules under **Where new files go**. You need the **Change the server configuration** server permission (`CONFIG:SET`). There are three kinds of rule, and the first that applies to a file decides where it is kept:

1. **By business**: every new file of a business goes to the place chosen for it, whatever its kind or size.
2. **By kind of file**: such as asset type pictures, project files, invoices or vendor paperwork.
3. **By size**: files of at least a number of megabytes go to one place. Enter `0` for no rule by size.

A file that none of the rules covers goes to the location chosen for **Everything else**. That is the same as the **File storage driver** setting on the configuration page. Click **Save rules** to store them.

Rules apply to files uploaded from then on. Files already stored stay where they are, and the page says how many are somewhere other than the rules would now put them: **Move files to match the rules**, under **Move files**, moves just those.

A few things to know:

- A rule can only send files to a place that is set up, so fill in its settings first.
- A [read-only](#read-only) location is never offered.
- A location with [public links](#public-links) is only offered for the kinds of file that are shown without a login.
- A file that is kept anywhere but a bucket is uploaded through AnthroRMS, as is one for a bucket whose uploads go through the server, so it can be no larger than [your server's limit](#large-uploads). Sending large files to a bucket that browsers upload straight to avoids that limit.

## Moving files between locations {#moving-files-between-drivers}

Files can be moved from any location to any other whenever you like: for example to stop paying for a bucket, or to move to one as your files outgrow the server's disk. Both need to be set up first. The exceptions are [read-only](#read-only) locations, which files can only be copied out of.

### From the File storage page

Click **Server admin** at the bottom of the menu on the left, then **File storage**. You need the **Change the server configuration** server permission (`CONFIG:SET`). The page shows how many files each place holds and which one new uploads go to.

Under **Move files**, click the button for the location you want files moved to. To move only some files, first choose a **Business**, a **Kind of file**, or a **Size** (at least, or smaller than, a number of megabytes) above the buttons, which then say how many files that leaves. **Move files to match the rules** instead moves every file that isn't where the [rules](#keeping-some-files-in-each-place) would put it, in whichever direction each needs.

Each file is copied to its new home and read from there from then on. People can keep using AnthroRMS while files move. Keep the page open until it finishes: **Stop** pauses the move, and clicking the button again later carries on with the files that are left.

The originals are left where they were, so you can check everything works before removing them. To remove each one as soon as it has been copied, tick **Delete each file from where it was once it has been copied** before you start, and make sure you have a backup.

Any file that couldn't be moved is listed when the move finishes, and is still read from where it was. Moving files doesn't change where new uploads go: after moving everything, choose the same place for **Everything else** under **Where new files go**.

Moving to a location with [public links](#public-links) only takes the kinds of file it may hold, and leaves the rest where they are.

### From the command line

`bin/file-storage.php` copies files to a location from all the others, and records the move so each file is then read from its new home. Run it on the AnthroRMS server, with the same environment variables as the web server. In Docker, use `docker exec` (or `docker compose exec`) with your container's name:

```sh
# How many files each location holds, with its id, and whether the local folder can be written to
docker exec -it adamrms php bin/file-storage.php status

# List what would be moved, then move every file from S3 to local storage
docker exec -it adamrms php bin/file-storage.php migrate --to=Local --dry-run
docker exec -it adamrms php bin/file-storage.php migrate --to=Local

# Check every file is where AnthroRMS expects it to be
docker exec -it adamrms php bin/file-storage.php verify
```

`S3` and `Local` are the built-in locations. For any other, give the id that `status` shows, such as `--to=3`.

`migrate` moves every file the other locations hold, whatever the rules say: to move only some, use the File storage page. It leaves the original files where they were, so you can check everything works before removing them, or add `--delete-source` to delete each one once it has been copied. It can be stopped and run again at any time, and `--limit=100` moves files in batches. `verify --driver=S3` (or `--driver=Local`) checks only one location's files. After moving files, change **File storage driver** so that new uploads go to the same place.

When both S3 and local storage are set up, files can be moved either way (`--to=S3` moves local files into the bucket).

The command exits with `0` when everything worked, `1` if a file was missing or couldn't be moved, and `2` if the command was mistyped.

## Backup copies {#backup-copies}

One location can hold a second copy of every file, so that losing the first (a failed disk, a deleted bucket) doesn't lose the files. Choose it on the File storage page, under **Backup copies**.

The location holds files of every kind, those that need a login included, so it must be private: one with [public links](#public-links) is never offered. It can be of any type, including the built-in bucket or folder if you don't use it for anything else. It must also:

- hold no files of its own, and not be where any rule sends files;
- not be [read-only](#read-only);
- be a different bucket or folder from every other location. AnthroRMS can only compare settings, so make sure yourself that it isn't the same disk by another route.

From then on:

- **New files** are copied there as they are uploaded, which makes uploads take a little longer. A file over 100MB that a browser sends straight to a bucket is left for the next run of the command below. If a copy can't be made, the upload still works: the page shows why, and the copy is tried again the next time you run a backup. If the location stopped answering, uploads don't wait for it for the next 10 minutes.
- **Files already stored** are copied when you click **Back up now**, or run `bin/file-storage.php backup`. Both only copy files that have no copy yet. Run the command on a schedule, such as every night with cron, to catch any copy that failed:

  ```sh
  docker exec --user www-data adamrms php bin/file-storage.php backup
  ```

  `--user www-data` runs it as the web server does, so that both can write to the folders it makes.
- **Deleted files** keep their copy until [the purge](#removing-deleted-files) removes them for good, which removes the copy too. That is also how the copies of files in buckets are removed.
- Moving a file between locations leaves its copy as it is.

Copies are laid out as the files are, so you can also copy them back with other tools. [Thumbnails](#thumbnails) aren't copied, as they can be made again. If you choose another location, or none, the copies already made stay where they are, and can still be restored until the file has a copy in the new place.

This isn't a backup of the database, without which the files can't be matched to anything, and it doesn't keep older versions. [Back up the database](./upgrading) as well.

### Missing files and restoring {#restoring-files}

Under **Look after stored files**, **Look for missing files** checks that every file is where it should be, as `bin/file-storage.php verify` does. The page then lists any that aren't, and says which have a backup copy. To put those back:

```sh
# List what would be put back, then do it
docker exec -it --user www-data adamrms php bin/file-storage.php restore --dry-run
docker exec -it --user www-data adamrms php bin/file-storage.php restore
```

Files in a location that can't be reached are left alone, as they may well still be there. If the location is gone for good, put its files somewhere else, giving the location as `status` shows it:

```sh
docker exec -it --user www-data adamrms php bin/file-storage.php restore --to=Local
```

For a bucket, the key needs permission to list it (`s3:ListBucket`), or the bucket won't say that a file is missing, only that it can't be read.

## Removing deleted files

When a file is deleted in AnthroRMS it disappears straight away, but is kept so it could be restored. To permanently remove files that were deleted more than 30 days ago from every location but buckets, run:

```sh
docker exec -it adamrms php bin/file-storage.php purge
```

`--days=90` changes how long deleted files are kept, and `--dry-run` lists the files that would be removed without removing them. You may want to run this on a schedule, for example weekly with cron. For files in a bucket, use the bucket's lifecycle rules instead. Files in a [read-only](#read-only) location are never removed.

It also removes the [backup copies](#backup-copies) of all files deleted that long ago, including those in buckets.
