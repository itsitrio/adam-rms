---
sidebar_position: 10
title: "Configuration Reference"
help_for: [server/config.php]
---

# Configuration reference

The configuration page holds the settings that apply to the whole server: every business and every user on it.

To open it, click **Server admin** at the bottom of the menu on the left, then **Configuration**. You need the **Change the server configuration** server permission (`CONFIG:SET`). The settings are grouped into tabs, and the one **Save** button at the bottom stores the settings on every tab. If a setting can't be saved, nothing is saved, and the tab holding it is marked with a red icon.

![The configuration page, open on its General tab: Root URL and Timezone, with the tabs Email, File Storage, Authentication, Security & Login, Businesses, Customisation and Error Handling along the top, and Save below](/img/screenshots/server-config.png)

Logos, icons and the login page's look are on their own **Branding** page: see [Branding (white-label)](./branding).

## Where a setting's value comes from

For each setting, AnthroRMS uses the first of these that is there:

1. the value saved on the configuration page;
2. its environment variable (the **Environment variable** column below), if it has one and it is set;
3. its default.

So a value saved on the configuration page always wins over the environment variable. Environment variables are handy for setting up a new installation (as in the [Docker Compose guides](./production-docker-compose)); once you change a setting on the page, the page's value is used from then on. An environment variable is ignored if it is shorter or longer than the setting allows, and it isn't checked the way a value typed on the page is, so type carefully.

A new installation needs a **Root URL** and a **JWT Key** before anything else works. If neither a saved value nor an environment variable gives them, a "Welcome to AnthroRMS" page asks for them (and the other required settings) the first time you open the site.

:::note Secrets
Settings of the **Secret** type (API keys, client secrets, passwords and private keys) are never shown again once saved: the box is left empty, with a note that a value is saved. Leave the box empty to keep the saved value, or type a new one to replace it. Tick **remove it** to delete the saved value, after which the setting falls back to its environment variable, if it has one. The JWT Key is required, so it can be replaced but not removed.
:::

## General

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Root URL | `ROOTURL` | None: asked for on first run | `CONFIG_ROOTURL` | The address of the site, used for every link, redirect and email. It is probably `https://yourdomain.com`, `https://yourdomain.com/adamrms` or `http://localhost:8080`, and must not end in a slash (one typed at the end is removed). Required. |
| Timezone | `TIMEZONE` | `Europe/London` | None | The timezone AnthroRMS works in, chosen from the standard (IANA) list, such as `America/Chicago`. Required. |

:::caution
If the **Root URL** is wrong, pages load without their styling, and logging in sends you to the wrong address or doesn't work at all. Check it after any change of domain or proxy. If you can't log in to fix it, set `CONFIG_ROOTURL` and delete the saved value from the database: `DELETE FROM config WHERE config_key = 'ROOTURL';`
:::

## Email

See [Emails](./email) for setting up each provider.

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Email sending | `EMAILS_ENABLED` | `Disabled` | `CONFIG_EMAILS_ENABLED` | Whether AnthroRMS sends emails. When `Enabled`, a provider must be set up below, and new users have to verify their email address when they sign up. Options: `Enabled`, `Disabled`. |
| Email provider | `EMAILS_PROVIDER` | `SMTP` | `CONFIG_EMAILS_PROVIDER` | Which service sends the emails. Ignored while email sending is disabled. Options: `Sendgrid`, `Mailgun`, `Postmark`, `SMTP`, `Cloudflare`. |
| From email address | `EMAILS_FROMEMAIL` | None (the box suggests `adamrms@example.com`) | `CONFIG_EMAILS_FROM_EMAIL` | The address emails are sent from. Must be a valid email address. |
| Email Service API key | `EMAILS_PROVIDERS_APIKEY` | None | `bCMS__SendGridAPIKEY` | Secret. The API key or token for Sendgrid, Mailgun, Postmark or Cloudflare. |
| Mailgun Server Location | `EMAILS_PROVIDERS_MAILGUN_LOCATION` | None, which uses `US` | None | For Mailgun: whether your Mailgun account is in the `US` or `EU` region. |
| Cloudflare Account ID | `EMAILS_PROVIDERS_CLOUDFLARE_ACCOUNT_ID` | None | `CONFIG_EMAILS_CLOUDFLARE_ACCOUNT_ID` | For Cloudflare: your Cloudflare account ID. |
| SMTP server address | `EMAILS_SMTP_SERVER` | None (the box suggests `smtp.example.com`) | `CONFIG_EMAILS_SMTP_SERVER` | For SMTP: the mail server's host name. |
| SMTP server username | `EMAILS_SMTP_USERNAME` | None (the box suggests `user@example.com`) | None | For SMTP: the username to log in to the mail server with. |
| SMTP server password | `EMAILS_SMTP_PASSWORD` | None | None | Secret. For SMTP: the password to log in to the mail server with. AnthroRMS only logs in when both a username and a password are set. |
| SMTP server port | `EMAILS_SMTP_PORT` | `465` | `CONFIG_EMAILS_SMTP_PORT` | For SMTP: the mail server's port. |
| SMTP encryption type | `EMAILS_SMTP_ENCRYPTION` | `SSL` | None | For SMTP: `SSL` (encrypted from the start, usually port 465), `TLS` (STARTTLS, usually port 587) or `None`. |
| Email Footer | `EMAILS_FOOTER` | A line saying what AnthroRMS is, with a link to its source code | None | Text added to the bottom of every email. HTML is allowed. Empty it for no footer. |

## File Storage

See [File & Image Storage](./s3-storage) for how to set up each driver and bucket. These settings are for the built-in folder and bucket. [Other storage locations](./s3-storage#storage-locations) are added on the File storage page, not here.

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| File storage enabled | `FILES_ENABLED` | `Disabled` | `CONFIG_FILES_ENABLED` | Whether people can upload files. Options: `Enabled`, `Disabled`. |
| File storage driver | `FILES_STORAGE_DRIVER` | `S3` | `CONFIG_FILES_STORAGE_DRIVER` | Where new uploads are kept: `S3`, an S3-compatible bucket, or `Local`, a folder on this server. It can also be the number of a [storage location](./s3-storage#storage-locations) you added, which is easiest to choose on the File storage page; one with public links, or a read-only one, is not accepted. Changing it only affects new uploads; existing files stay where they are and can be [moved](./s3-storage#moving-files-between-drivers) on the File storage page. |
| Local file storage folder | `FILES_LOCAL_PATH` | `storage` in the AnthroRMS folder (`/var/www/html/storage` in Docker) | `CONFIG_FILES_LOCAL_PATH` | For the Local driver: the absolute path of the folder to keep files in. When saved on the page, the folder is created if it doesn't exist, and must be writable by the web server. Keep it outside the web root, and back it up. |
| File transfer mode | `FILES_TRANSFER_MODE` | `Direct` | `CONFIG_FILES_TRANSFER_MODE` | For the S3 driver. `Direct`: browsers upload to and download from the bucket themselves, using the browser endpoint. `Server`: every upload and download goes through AnthroRMS, which uses the server endpoint, so browsers never need to reach the bucket. A bucket can be given [its own choice](./s3-storage#delivery) on the File storage page. Server mode uses more of your server's bandwidth. |
| Largest file uploaded through the server, in megabytes | `FILES_UPLOAD_MAX_MB` | `1024` | `CONFIG_FILES_UPLOAD_MAX_MB` | The largest file that can be uploaded through AnthroRMS, for files that don't go straight from the browser to a bucket. Files over 25MB are [sent in parts](./s3-storage#large-uploads), which are put together in PHP's temporary folder. `25` turns uploads in parts off. |
| Size of each part of a large upload, in megabytes | `FILES_UPLOAD_PART_MB` | `10` | `CONFIG_FILES_UPLOAD_PART_MB` | How much of a large file is sent in one request. Lower it if a proxy in front of the server refuses requests of this size. PHP's `upload_max_filesize` and `post_max_size` can make parts smaller than this, but not larger. |
| Storage driver for each kind of file | `FILES_STORAGE_KINDS` | _(none)_ | `CONFIG_FILES_STORAGE_KINDS` | Set on the [File storage page](./s3-storage#keeping-some-files-in-each-place), not the configuration page. The kinds of file kept somewhere other than the file storage driver, as JSON: the file type's number, then `S3`, `Local` or a storage location's number, such as `{"3":"Local","20":"S3"}`. |
| Size of a large file, in megabytes | `FILES_STORAGE_LARGE_MB` | `0` | `CONFIG_FILES_STORAGE_LARGE_MB` | Set on the File storage page. Files of at least this size are kept by the storage driver for large files. `0` for no rule by size. |
| Storage driver for large files | `FILES_STORAGE_LARGE_DRIVER` | `S3` | `CONFIG_FILES_STORAGE_LARGE_DRIVER` | Set on the File storage page. Where files of at least the size of a large file are kept: `S3`, `Local` or a storage location's number. |
| AWS Server Key | `AWS_S3_KEY` | None | `CONFIG_AWS_S3_KEY` | The access key ID for the bucket. |
| AWS Server Secret Key | `AWS_S3_SECRET` | None | `CONFIG_AWS_S3_SECRET` | Secret. The secret access key for the bucket. |
| AWS S3 Bucket Name | `AWS_S3_BUCKET` | None | `CONFIG_AWS_S3_BUCKET` | The bucket's name. |
| AWS S3 Bucket Browser Endpoint | `AWS_S3_BROWSER_ENDPOINT` | `https://s3.us-east-1.amazonaws.com` | `CONFIG_AWS_S3_BROWSER_ENDPOINT` | The bucket's S3 endpoint as browsers reach it. Must be reachable from the internet in Direct mode. Not used in Server mode. |
| AWS S3 Bucket Server Endpoint | `AWS_S3_SERVER_ENDPOINT` | `https://s3.us-east-1.amazonaws.com` | `CONFIG_AWS_S3_SERVER_ENDPOINT` | The bucket's S3 endpoint as the AnthroRMS server reaches it. Usually the same as the browser endpoint; it differs when, for example, the server reaches MinIO by its Docker container name. |
| Should path-style requests be sent to the upload endpoint? | `AWS_S3_ENDPOINT_PATHSTYLE` | `Disabled` | `CONFIG_AWS_S3_ENDPOINT_PATHSTYLE` | Whether to put the bucket name in the path (`endpoint/bucket/file`) rather than the host name (`bucket.endpoint/file`). Leave it disabled for AWS; MinIO and Cloudflare R2 need it enabled. |
| AWS S3 Bucket Region | `AWS_S3_REGION` | `us-east-1` | `CONFIG_AWS_S3_REGION` | The bucket's region, such as `us-east-1`, or `auto` for Cloudflare R2. |
| AWS CloudFront Enabled | `AWS_CLOUDFRONT_ENABLED` | `Disabled` | None | Whether files are downloaded through an AWS CloudFront distribution, with signed links. Options: `Enabled`, `Disabled`. |
| AWS CloudFront Private Key | `AWS_CLOUDFRONT_PRIVATEKEY` | None | None | Secret. The private key CloudFront links are signed with. |
| AWS CloudFront Key Pair ID | `AWS_CLOUDFRONT_KEYPAIRID` | None | None | The ID of CloudFront's key pair for that key. |
| AWS S3 CDN Endpoint | `AWS_CLOUDFRONT_ENDPOINT` | None | `CONFIG_AWS_CLOUDFRONT_ENDPOINT` | The address files are downloaded from when CloudFront is enabled: the distribution's address, or another CDN's. |
| Cloudflare Image Transformation Domain | `CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN` | None | `CONFIG_CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN` | A domain on Cloudflare, such as `https://cdn.yourdomain.com`, to resize and cache images through [Cloudflare Image Transformations](./s3-storage#cloudflare-image-transformations). |

## Authentication

Sign-in with Google and Microsoft accounts. See [Authentication Providers](./auth). Each provider is offered on the login page once both its ID and its secret are set.

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Google Auth Key | `AUTH_PROVIDERS_GOOGLE_KEYS_ID` | None | None | The OAuth client ID from Google Cloud. |
| Google Auth Secret | `AUTH_PROVIDERS_GOOGLE_KEYS_SECRET` | None | None | Secret. The OAuth client secret from Google Cloud. |
| Google Auth Scope | `AUTH_PROVIDERS_GOOGLE_SCOPE` | `https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email` | None | What AnthroRMS asks Google for. Leave it as it is. |
| Microsoft Auth App ID | `AUTH_PROVIDERS_MICROSOFT_APP_ID` | None | None | The application (client) ID of the app registration in Microsoft Entra. |
| Microsoft Auth Secret | `AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET` | None | None | Secret. A client secret's value from the same app registration. |

## Security & Login

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| User Signup | `AUTH_SIGNUP_ENABLED` | `Enabled` | `CONFIG_SIGNUP_ENABLED` | Whether people can create their own account from the login page (or by signing in with Google or Microsoft). With `Disabled`, nobody can create a new account, not even one a business wants to add (a business can only add people who already have an account), so turn it on while new people sign up. Required. |
| JWT Key | `AUTH_JWTKey` | None: generated on first run | `CONFIG_AUTH_JWTKey` | Secret. The key logins and file links are signed with: exactly 64 characters, capital letters `A`-`Z` and digits only. Required. |
| Next password hashing algorithm | `AUTH_NEXTHASH` | `sha256` | None | How new passwords are stored: `sha256` or `sha512`. Changing it doesn't make anyone change their password; it applies the next time each person sets one. |
| Content Security Policy | `CSP_ENABLED` | `Disabled` | `CONFIG_CSP_ENABLED` | Whether every page is sent with a `Content-Security-Policy` header, which stops the browser loading scripts and other content from sites AnthroRMS doesn't expect. Options: `Enabled`, `Disabled`. |
| Content Security Policy extra sources | `CSP_EXTRA_SOURCES` | None | `CONFIG_CSP_EXTRA_SOURCES` | Other sites pages may load scripts, styles, fonts, images and frames from, and connect to, while the policy is enabled, separated by spaces (400 characters at most). For example: `https://analytics.example.com https://*.example.org` |

:::caution
**Changing the JWT Key logs everyone out of the mobile app**, and breaks any link to a locally stored file that was handed out before. Only change it if you think it has leaked.
:::

When the Content Security Policy is enabled, browsers may only load from this installation, the CDNs AnthroRMS itself uses (`cdnjs.cloudflare.com` and Google Fonts), YouTube (for training modules), your file storage and the sites your [branding](./branding) images come from. The file storage addresses are worked out from the **File Storage** settings (the browser endpoint, with and without the bucket name in front, the CDN endpoint when CloudFront is enabled, and the Cloudflare image transformation domain) and from the storage locations you add (a bucket's endpoint if browsers reach it, and its public URL), so S3-compatible providers work without extra setup.

If you add something that loads from another site, such as a tracker in **Analytics Tracking Links**, list that site in **Content Security Policy extra sources**. Each entry is a host name, optionally with `https://` (or `http://`, `wss://`, `ws://`) in front, a leading `*.` and a port; paths aren't accepted.

## Businesses

What happens when someone creates a new business.

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Allow all users to create new instances | `NEW_INSTANCE_ENABLED` | `Enabled` | None | With `Enabled`, anyone with an account can create a business from the account menu in the top bar. With `Disabled`, only users with the **Businesses: Create** server permission (`INSTANCES:CREATE`) can; everyone else sees "Contact support to add new businesses". |
| Suspend new instances by default | `NEW_INSTANCE_SUSPENDED` | `Do not suspend` | None | With `Suspended`, every new business starts suspended, so it can't be used until a server administrator enables it on the [Businesses](./server-businesses) page. Options: `Do not suspend`, `Suspended`. |
| Suspension reason for new instances | `NEW_INSTANCE_SUSPENDED_REASON` | None (the box suggests "until a server administrator has approved it.") | None | The reason shown to the people in a new business while it is suspended, up to 180 characters. Say what they need to do, and who to ask. |

## Customisation

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Whitelabel project name override | `PROJECT_NAME` | `AnthroRMS` | `CONFIG_PROJECT_NAME` | The name the site calls itself: in page titles, the menu, emails (as the sender's name) and messages. 2 to 20 characters: letters, numbers, spaces and underscores only. |
| User guide URL | `LINKS_USERGUIDEURL` | `https://open-source.adam-rms.com/docs/v1/user-guide/` | None | Where the **Help** buttons on the assets list, the new asset page and the training page go. It must end in `/`, as page names are added to it. The rest of the app opens the [help built into AnthroRMS](./intro#help-inside-the-app). |
| Support URL | `LINKS_SUPPORTURL` | `https://open-source.adam-rms.com/support/` | None | Where the **Support** link in the menu, the "Contact support" button on a suspended business's page, and the link in error messages go. Set it to your own help page or `mailto:` address, or empty it to hide those links. |
| Terms of service URL | `LINKS_TERMSOFSERVICEURL` | None | None | When set, the login page links to it as **Terms & Privacy**. |
| Analytics Tracking Links | `FOOTER_ANALYTICS` | None | None | HTML added to the bottom of every page, such as an analytics script (up to 2000 characters). It is added as it is, so only put code you trust here, and list its site in **Content Security Policy extra sources** if the policy is enabled. |
| Days to keep page view history | `ANALYTICS_RETENTION_DAYS` | `90` | `CONFIG_ANALYTICS_RETENTION_DAYS` | Every page view and API call is recorded for the [Page views](./server-activity#page-views) page. Records older than this many days are deleted automatically, a few thousand at a time. `0` keeps them forever. An installation that already had older history when it was upgraded to the version with this setting keeps everything (`0`) until you change it. |

The defaults of **User guide URL** and **Support URL** point at the website of the original AdamRMS project, so change them to your own pages.

## Error Handling

| Setting | Key | Default | Environment variable | Description |
|---------|-----|---------|----------------------|-------------|
| Sentry.io API key | `ERRORS_PROVIDERS_SENTRY` | None | `bCMS__SENTRYLOGIN` | Secret. The DSN of a Sentry project to send errors to. See [Sentry](./sentry). |

## Branding

The settings whose keys start `BRANDING_` are on the [Branding](./branding) page rather than this one. None of them has an environment variable.
