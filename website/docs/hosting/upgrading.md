---
sidebar_position: 8
title: Backups & Upgrades
---

## What to back up

Everything AnthroRMS knows is in two places:

- **The database.** Every record, every setting on the configuration page, and the images uploaded on the [Branding](./branding) page.
- **Uploaded files.** With [local storage](./s3-storage#local-storage), the storage folder (in Docker, the volume mounted at `/var/www/html/storage`). With S3 storage, the bucket: use your provider's versioning or replication.

Back up both regularly, and always before an upgrade. Keep your `docker-compose.yml` and `.env` (or `/etc/adamrms.env` without Docker) too, as they hold the database password and any settings given as environment variables.

With the [Docker Compose with HTTPS](./production-docker-compose) setup, from the folder holding `docker-compose.yml`:

```sh
# The database
docker compose exec db sh -c 'mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction adamrms' > adamrms-$(date +%F).sql

# Uploaded files, from the adamrms_files volume
docker compose run --rm --no-deps --user root -v "$PWD":/backup --entrypoint tar adamrms -czf /backup/adamrms-files-$(date +%F).tar.gz -C /var/www/html storage
```

The [Advanced Docker Compose](./advanced-docker-compose) setup includes a container that backs up the database every hour.

To restore the database, load the dump into an empty database before starting AnthroRMS:

```sh
docker compose up -d db
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" adamrms' < adamrms-2026-12-19.sql
```

## Upgrading with Docker

1. Read the [release notes](https://github.com/itsitrio/adam-rms/releases) for every version since yours.
2. Back up the database and files.
3. Get the new image and restart:

   ```sh
   docker compose pull
   docker compose up -d
   ```

4. Watch `docker compose logs -f adamrms`. The container applies the new version's database migrations before it starts; when it says `AnthroRMS - Starting Apache2`, the upgrade is done.

If a migration fails, the container stops with the reason in its log, and the site stays down rather than running on a half-upgraded database. Restore your backup and use the previous version's image while you find out why (and please [report it](https://github.com/itsitrio/adam-rms/issues)).

Migrations change the database, so you can't go back to an older version on an upgraded database: going back means restoring the backup you took before upgrading.

### Choosing your version

`ghcr.io/itsitrio/adam-rms:latest` is always the newest release, so `docker compose pull` moves you to it. To decide for yourself when to upgrade, name a release instead, such as `ghcr.io/itsitrio/adam-rms:v1.209.2`, and change it when you're ready.

Tools that update containers by themselves (such as Watchtower in the [Advanced](./advanced-docker-compose) and [Synology](./synology-docker-compose) setups) upgrade you as soon as a release comes out, without a backup first. If you use one, make sure database backups run often.

## Upgrading without Docker

See [Installing without Docker](./bare-metal#upgrading).

## Changes that upgrades make for you

Some releases change a default. Where that would change how an existing installation behaves, the upgrade keeps the old behavior:

- **Email provider**: the default is now SMTP. An installation that sent email with a Sendgrid API key, and never chose a provider, has **Email provider** set to `Sendgrid` when it upgrades. The upgrade only sees the API key if it was saved on the configuration page or given as `bCMS__SendGridAPIKEY` to the container that ran the upgrade.
- **Days to keep page view history**: new installations keep 90 days. An installation that already had page view history when it upgraded keeps everything until you change the setting (unless `CONFIG_ANALYTICS_RETENTION_DAYS` was set).

## Moving to a new server

1. On the old server, stop AnthroRMS and back up the database and files.
2. Install AnthroRMS on the new server, with the same database name, user and password (or update them), but don't open it yet.
3. Restore the database and files there, then start AnthroRMS.
4. If the address has changed, update **Root URL** (or `CONFIG_ROOTURL`, if it was never saved on the configuration page), and the redirect addresses for [Google and Microsoft sign-in](./auth). Passkeys only work on the domain they were made on.
