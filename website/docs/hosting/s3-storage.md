---
sidebar_position: 22
title: File & Image Storage
help_for: [server/fileStorage.php]
---

AnthroRMS can keep uploaded images and files (asset photos, project documents, invoices, user pictures and so on) in one of two places, chosen with the **File storage driver** setting on the **File Storage** tab of the [configuration page](./configuration-reference#file-storage):

- **Local**: a folder on the AnthroRMS server. Nothing else needs setting up, which makes it the simplest choice for most self-hosted installations. Keep the folder on a volume (in Docker) and back it up along with the database.
- **S3**: a bucket in [AWS S3](https://aws.amazon.com/s3/) or an S3-compatible service such as [Cloudflare R2](https://developers.cloudflare.com/r2/), [Backblaze B2](https://www.backblaze.com/), [DigitalOcean Spaces](https://www.digitalocean.com/products/spaces) or MinIO.

Whichever you choose, set **File storage enabled** to `Enabled`, or nobody can upload files.

AnthroRMS remembers which driver holds each file, so changing the driver only affects files uploaded from then on: existing files keep working from where they are. To move them, see [Moving files between drivers](#moving-files-between-drivers).

Both can be in use at once. Once both are set up, you can keep some files in the bucket and some on the server: see [Keeping some files in each place](#keeping-some-files-in-each-place).

A server administrator can also limit how much each business stores, or turn files off for one business, on the [Businesses](./server-businesses) page.

## Local storage

Set these on the configuration page, or with the environment variables shown:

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

Uploads pass through the web server, so they are limited by PHP's `upload_max_filesize` and `post_max_size` settings (64MB in the Docker image), and by any limit on request sizes in a proxy in front of AnthroRMS.

## S3 storage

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

How files get between people's browsers and the bucket:

- **Direct** (the default): browsers upload files straight to the bucket, and download them from it, using links signed by AnthroRMS that expire. Files don't pass through your server. The **browser endpoint** must be reachable from people's browsers, and the bucket needs a CORS policy that allows uploads from your site (see the examples below).
- **Server**: every upload and download goes through AnthroRMS, which reaches the bucket using the **server endpoint**. Browsers are never told the bucket's address, the bucket can stay private, and it needs no CORS policy. Files can be up to 25MB, and all file traffic passes through your server, so allow for the extra bandwidth. Browsers keep the files they're sent for up to an hour, so a picture shown on many pages is fetched from the bucket at most once an hour per browser; links therefore last until the end of the hour after they're made, rather than for exactly as long as asked.

Server mode is the simplest way to use [Cloudflare R2](#cloudflare-r2), and a good choice for a bucket on a private network. With the Local driver, files always go through AnthroRMS, whatever this setting says.

### Cloudflare R2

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
         "Action": ["s3:PutObject", "s3:GetObject", "s3:DeleteObject"],
         "Resource": "arn:aws:s3:::<BUCKETNAME>/*"
       }
     ]
   }
   ```

   `s3:DeleteObject` is only used when you move files out of the bucket and choose to delete the originals; leave it out if you prefer.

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

### Cloudflare Image Transformations

If your site is on Cloudflare, [Cloudflare Image Transformations](https://developers.cloudflare.com/images/transform-images/) can resize images and keep them in Cloudflare's cache. Set **Cloudflare Image Transformation Domain** to a domain on your Cloudflare account that has transformations turned on, such as `https://cdn.yourdomain.com`, without a trailing slash.

Links to images (`jpg`, `jpeg`, `png`, `gif`, `webp`, `avif`, `svg`, `bmp`, `tiff`, `tif` and `ico` files) then go through that domain:

```
https://cdn.yourdomain.com/cdn-cgi/image/onerror=redirect/<ORIGINAL_URL>
```

where `<ORIGINAL_URL>` is the signed link to the bucket or CloudFront. Where AnthroRMS shows an image small, it asks for a smaller copy:

| Size | Cloudflare options |
|------|-------------------|
| `tiny` | `width=50,fit=scale-down` |
| `small` | `width=100,fit=scale-down` |
| `medium` | `width=500,fit=scale-down` |
| `large` | `width=1000,fit=scale-down` |

so a small image's link starts `https://cdn.yourdomain.com/cdn-cgi/image/onerror=redirect,width=100,fit=scale-down/`. If Cloudflare can't transform an image, `onerror=redirect` sends the browser to the original. Other files are downloaded directly.

## Keeping some files in each place

With both the bucket and the local folder set up, rules can send some new files to one and the rest to the other: for example, pictures on the server where they load quickly, and large files in the bucket where space is cheap.

Click **Server admin** at the bottom of the menu on the left, then **File storage**, and set the rules under **Where new files go**. You need the **Change the server configuration** server permission (`CONFIG:SET`). There are three kinds of rule, and the first that applies to a file decides where it is kept:

1. **By business**: every new file of a business goes to the place chosen for it, whatever its kind or size.
2. **By kind of file**: such as asset type pictures, project files, invoices or vendor paperwork.
3. **By size**: files of at least a number of megabytes go to one place. Enter `0` for no rule by size.

A file that none of the rules covers goes to the **File storage driver** chosen on the configuration page. Click **Save rules** to store them.

Rules apply to files uploaded from then on. Files already stored stay where they are, and the page says how many are somewhere other than the rules would now put them: **Move files to match the rules**, under **Move files**, moves just those.

A few things to know:

- A rule can only send files to a place that is set up, so both need their settings filled in first.
- A file that is kept on the server is uploaded through AnthroRMS, so it can be no larger than PHP's upload limit (64MB in the Docker image). Sending large files to the bucket, with **File transfer mode** set to `Direct`, avoids that limit.
- With **File transfer mode** set to `Server`, files for the bucket also pass through AnthroRMS, which limits them to 25MB when all files of their kind go to the bucket, and to PHP's upload limit otherwise.

## Moving files between drivers

Files can be moved from the bucket to the local folder, or from the local folder to the bucket, whenever you like: for example to stop paying for a bucket, or to move to one as your files outgrow the server's disk. Both need to be set up first: the bucket's details filled in, and a local folder the web server can write to.

### From the File storage page

Click **Server admin** at the bottom of the menu on the left, then **File storage**. You need the **Change the server configuration** server permission (`CONFIG:SET`). The page shows how many files each place holds and which one new uploads go to.

Under **Move files**, click the button for the direction you want. To move only some files, first choose a **Business**, a **Kind of file**, or a **Size** (at least, or smaller than, a number of megabytes) above the buttons, which then say how many files that leaves. **Move files to match the rules** instead moves every file that isn't where the [rules](#keeping-some-files-in-each-place) would put it, in whichever direction each needs.

Each file is copied to its new home and read from there from then on. People can keep using AnthroRMS while files move. Keep the page open until it finishes: **Stop** pauses the move, and clicking the button again later carries on with the files that are left.

The originals are left where they were, so you can check everything works before removing them. To remove each one as soon as it has been copied, tick **Delete each file from where it was once it has been copied** before you start, and make sure you have a backup.

Any file that couldn't be moved is listed when the move finishes, and is still read from where it was. Moving files doesn't change where new uploads go: after moving everything, change **File storage driver** on the [configuration page](./configuration-reference#file-storage) so they go to the same place.

### From the command line

`bin/file-storage.php` copies files from one driver to the other, and records the move so each file is then read from its new home. Run it on the AnthroRMS server, with the same environment variables as the web server. In Docker, use `docker exec` (or `docker compose exec`) with your container's name:

```sh
# How many files each driver holds, and whether the local folder can be written to
docker exec -it adamrms php bin/file-storage.php status

# List what would be moved, then move every file from S3 to local storage
docker exec -it adamrms php bin/file-storage.php migrate --to=Local --dry-run
docker exec -it adamrms php bin/file-storage.php migrate --to=Local

# Check every file is where AnthroRMS expects it to be
docker exec -it adamrms php bin/file-storage.php verify
```

`migrate` moves every file the other driver holds, whatever the rules say: to move only some, use the File storage page. It leaves the original files where they were, so you can check everything works before removing them, or add `--delete-source` to delete each one once it has been copied. It can be stopped and run again at any time, and `--limit=100` moves files in batches. `verify --driver=S3` (or `--driver=Local`) checks only one driver's files. After moving files, change **File storage driver** so that new uploads go to the same place.

When both S3 and local storage are set up, files can be moved either way (`--to=S3` moves local files into the bucket).

The command exits with `0` when everything worked, `1` if a file was missing or couldn't be moved, and `2` if the command was mistyped.

## Removing deleted files

When a file is deleted in AnthroRMS it disappears straight away, but is kept so it could be restored. To permanently remove locally stored files that were deleted more than 30 days ago, run:

```sh
docker exec -it adamrms php bin/file-storage.php purge
```

`--days=90` changes how long deleted files are kept, and `--dry-run` lists the files that would be removed without removing them. You may want to run this on a schedule, for example weekly with cron. For files in a bucket, use the bucket's lifecycle rules instead.
