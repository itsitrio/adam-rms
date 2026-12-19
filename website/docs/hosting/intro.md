---
sidebar_position: 1
title: Self-Hosting
---

# Self-hosting AnthroRMS

AnthroRMS is open source software that you run on your own server. This section covers installing it, keeping it running and upgrading it, and the **Server admin** pages inside the app, which change things for every business on the server.

:::info
AnthroRMS is distributed under the [GNU Affero General Public License v3.0](https://github.com/itsitrio/adam-rms/blob/main/LICENSE) and is provided "as is". If something here is wrong or unclear, please [open an issue](https://github.com/itsitrio/adam-rms/issues/new?labels=documentation&title=%5BDocs+Issue%5D+%3Ctitle%3E). Help for self-hosted installations is through [GitHub issues](https://github.com/itsitrio/adam-rms/issues) only.
:::

## What you need

- A server that can run Docker containers (amd64 or arm64), or a server with PHP 8.3 if you'd rather [install without Docker](./bare-metal)
- A MySQL 8 or MariaDB database
- A domain name, such as `rms.example.com`, and an HTTPS certificate for it. Browsers only allow camera barcode scanning and passkeys on `https` sites (and on `localhost`), and Google and Microsoft only send people back to `https` addresses after signing in.

You can add these later:

- [File storage](./s3-storage), so people can upload images and documents: in a folder on the server, or in S3-compatible storage
- [An email provider](./email), for notifications, password resets and email verification
- [Google and Microsoft sign-in](./auth)
- [Sentry](./sentry), for error reports

## Choose how to install

| Guide | For |
|-------|-----|
| [Simple Docker Compose](./minimal-docker-compose) | Trying AnthroRMS out on your own computer |
| [Docker Compose with HTTPS](./production-docker-compose) | A production server on the internet: AnthroRMS, MySQL, and a web server that gets its own HTTPS certificate |
| [Advanced Docker Compose](./advanced-docker-compose) | A larger setup with a Cloudflare tunnel, scheduled database backups and monitoring |
| [Synology NAS](./synology-docker-compose) | Container Manager on a Synology NAS |
| [Installing without Docker](./bare-metal) | A server or virtual machine where you install PHP, MySQL and a web server yourself |
| [DigitalOcean App Platform](./platforms/digital-ocean-app-platform) | DigitalOcean's managed app hosting |

## The Docker image

The image is published at `ghcr.io/itsitrio/adam-rms`, for amd64 and arm64. Each [release](https://github.com/itsitrio/adam-rms/releases) is tagged with its version number (such as `v1.209.2`), and `latest` is always the newest release.

```sh
docker pull ghcr.io/itsitrio/adam-rms:latest
```

The image runs PHP 8.3 with Apache. It listens on port 80 inside the container, over plain `http`, so put a reverse proxy that provides HTTPS in front of it (the [Docker Compose with HTTPS](./production-docker-compose) guide does this for you).

Each time the container starts, it:

1. checks that `DB_HOSTNAME`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` are set, and stops if they aren't;
2. waits up to 60 seconds for the database to accept connections;
3. applies any database migrations, then, if the database is empty, adds the first user and the built-in lists (asset categories, manufacturers and maintenance job statuses);
4. starts Apache.

If the database can't be reached or a migration fails, the container stops with the reason in its log, rather than serving a half-upgraded site.

PHP errors are written to the container's log (`docker logs`) and never shown to visitors. The image has a health check, so `docker ps` shows the container as `healthy` once it answers requests and can reach the database.

With [local file storage](./s3-storage#local-storage), uploaded files are kept in `/var/www/html/storage`. Mount a volume there so they outlive the container. The container runs as the `www-data` user (user id 33).

### Environment variables

| Variable | Required | Description |
|----------|----------|-------------|
| `DB_HOSTNAME` | Yes | The database server's host name, as the container can reach it |
| `DB_DATABASE` | Yes | The database's name |
| `DB_USERNAME` | Yes | The database user. It needs full rights on that database, as migrations create and change tables |
| `DB_PASSWORD` | Yes | The database user's password |
| `DB_PORT` | No | The database's port. Defaults to `3306` |
| `DB_WAIT_SECONDS` | No | How long the container waits for the database when it starts. Defaults to `60` |
| `CONFIG_ROOTURL` | Recommended | The address people open AnthroRMS at, such as `https://rms.example.com`, without a trailing slash. See [Root URL](./configuration-reference#general) |
| `DEV_MODE` | No | `true` turns on development mode: errors are shown on the page, templates are compiled again on every request, nothing is sent to Sentry, and the login page warns that the site is for testing. Never use it on a real installation |
| `VERSION_NUMBER` | No | Replaces the version number shown in the footer, for an installation that isn't built from a release |
| `VERSION_RELEASES_URL` | No | Replaces where the version number in the footer links to, for a server that runs changed code. The AGPL asks you to offer the source of your changed version to its users, and this link is a way to do that |

Most other settings are made on the [configuration page](./configuration-reference) once AnthroRMS is running. Many of them can also be given as `CONFIG_...` environment variables, which the configuration reference lists.

## The first login

A new installation creates one user, with the username `username` and the password `password!`. This user is a server administrator with every server permission.

1. Open your site. If the **Root URL** or the **JWT Key** hasn't been given by an environment variable, a "Welcome to AnthroRMS" page asks for the required settings first. Check that **Root URL** is the address you are using, choose your **Timezone**, leave the generated **JWT Key** as it is, and click **Save**.
2. Log in with the username `username` and the password `password!`.
3. Change the password straight away: click your name at the top of the menu, then **Sign-in & security**. Until you do, the login page warns everyone that the default account is enabled.
4. Under **Profile**, change the username, name and email address to your own, so you can reset the password if you forget it.
5. Create your business: open the account menu (your picture, at the right of the top bar) and click **Create new business**.

## Server admin

The **Server admin** link at the bottom of the menu on the left opens the pages that affect the whole server. You only see it, and the pages in it, if you have the server permissions they need.

![The Server admin pages: a menu of Configuration, Branding, Businesses, Users, Permissions, Audit log, Page views and Database tables beside the configuration page, open on its General tab with the Root URL and Timezone](/img/screenshots/server-config.png)

| Page | What it's for | Server permission needed |
|------|---------------|-------------------|
| [Configuration](./configuration-reference) | Every server-wide setting: root URL, email, file storage, sign-in and more | Change the server configuration |
| [Branding](./branding) | Your own logos, icons and login page | Change the server configuration |
| [Businesses](./server-businesses) | Every business on the server: limits, suspension and deletion | Businesses: View |
| [Users](./server-users) | Every user account on the server | Users: View |
| [Permissions](./server-users#server-permissions) | What each server position may do | Permissions: View |
| [Audit log, Page views and Database tables](./server-activity) | What has happened on the server | View the audit log; View analytics |

These pages are separate from each business's own **Settings**, which that business's administrators look after.

## Help inside the app

The pages of this guide are also inside AnthroRMS, under **Help**, for anyone with a server permission. They always match the version that is running.
