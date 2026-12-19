---
sidebar_position: 4
title: Advanced Docker Compose
---

This setup builds on [Docker Compose with HTTPS](./production-docker-compose) for a larger installation. As well as AnthroRMS and MySQL, it runs:

- **cloudflared**, a [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/), which serves AnthroRMS over HTTPS at your domain without opening any ports on the server;
- **mysql-backup**, which dumps the database every hour to an S3 bucket;
- **Datadog**, for monitoring and logs;
- **Watchtower**, which installs new versions of the images as they are released.

Leave out any of them you don't want. Without cloudflared, put your own reverse proxy in front of AnthroRMS, as in the [HTTPS guide](./production-docker-compose#using-your-own-reverse-proxy).

## Files

Put these two files in an empty folder, then run `docker compose up -d`.

### `docker-compose.yml`

```yaml
services:
  db:
    image: mysql:8.0
    restart: unless-stopped
    environment:
      - MYSQL_DATABASE=adamrms
      - MYSQL_USER=adamrms
      - MYSQL_PASSWORD=${DB_PASSWORD}
      - MYSQL_ROOT_PASSWORD=${DB_ROOT_PASSWORD}
    volumes:
      - db_data:/var/lib/mysql
    healthcheck:
      test: ["CMD-SHELL", "mysqladmin ping -h localhost -u root -p$$MYSQL_ROOT_PASSWORD"]
      interval: 10s
      timeout: 5s
      retries: 12
  adamrms:
    image: ghcr.io/itsitrio/adam-rms:latest
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      - CONFIG_ROOTURL=https://${DOMAIN}
      - DB_HOSTNAME=db
      - DB_DATABASE=adamrms
      - DB_USERNAME=adamrms
      - DB_PASSWORD=${DB_PASSWORD}
      - DB_PORT=3306
      - CONFIG_FILES_ENABLED=Enabled
      - CONFIG_FILES_STORAGE_DRIVER=Local
    volumes:
      - adamrms_files:/var/www/html/storage
  # Serves AnthroRMS at your domain through Cloudflare. Remove it if you use your own reverse proxy
  cloudflared:
    image: cloudflare/cloudflared:latest
    restart: unless-stopped
    command: tunnel run
    environment:
      - TUNNEL_TOKEN=${TUNNEL_TOKEN}
  # Dumps the database to an S3 bucket every hour
  mysql-backup:
    image: databack/mysql-backup:1.0.0-rc5
    restart: unless-stopped
    command: dump
    depends_on:
      db:
        condition: service_healthy
    environment:
      - DB_SERVER=db
      - DB_PORT=3306
      - DB_USER=adamrms
      - DB_PASS=${DB_PASSWORD}
      - DB_NAMES=adamrms
      - NO_DATABASE_NAME=true
      - DB_DUMP_FREQUENCY=60
      - DB_DUMP_BEGIN=+2
      - COMPRESSION=gzip
      - DB_DUMP_SAFECHARS=true
      - NICE=true
      - DB_DUMP_TARGET=${BACKUP_TARGET}
      - AWS_ACCESS_KEY_ID=${BACKUP_AWS_ACCESS_KEY_ID}
      - AWS_SECRET_ACCESS_KEY=${BACKUP_AWS_SECRET_ACCESS_KEY}
      - AWS_ENDPOINT_URL=${BACKUP_AWS_ENDPOINT_URL}
      - AWS_DEFAULT_REGION=${BACKUP_AWS_DEFAULT_REGION}
  # Monitoring and logs. Remove it if you don't use Datadog
  datadog:
    image: datadog/agent:7
    restart: unless-stopped
    pid: host
    environment:
      - DD_API_KEY=${DD_API_KEY}
      - DD_SITE=datadoghq.com
      - DD_LOGS_ENABLED=true
      - DD_LOGS_CONFIG_CONTAINER_COLLECT_ALL=true
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock:ro
      - /proc/:/host/proc/:ro
      - /sys/fs/cgroup:/host/sys/fs/cgroup:ro
      - /var/lib/docker/containers:/var/lib/docker/containers:ro
  # Installs new image versions as they are released. Remove it to upgrade by hand
  watchtower:
    image: containrrr/watchtower:1.7.1
    restart: unless-stopped
    environment:
      - WATCHTOWER_CLEANUP=true
      - WATCHTOWER_POLL_INTERVAL=3600
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock
volumes:
  db_data: {}
  adamrms_files: {}
```

### `.env`

```bash
# The domain name AnthroRMS will be served at, without https://
DOMAIN=rms.example.com

# Passwords for the database - make up two long random ones
DB_PASSWORD=CHANGE-ME
DB_ROOT_PASSWORD=CHANGE-ME-TOO

# The Cloudflare Tunnel's token, from the Cloudflare dashboard
TUNNEL_TOKEN=

# Where mysql-backup puts the dumps, and the keys for that bucket
BACKUP_TARGET=s3://your-backup-bucket
BACKUP_AWS_ACCESS_KEY_ID=
BACKUP_AWS_SECRET_ACCESS_KEY=
BACKUP_AWS_ENDPOINT_URL=https://s3.us-east-1.amazonaws.com
BACKUP_AWS_DEFAULT_REGION=us-east-1

# Datadog's API key
DD_API_KEY=
```

## Setting up the tunnel

1. In the Cloudflare dashboard, create a tunnel (**Networks → Tunnels**) of the **cloudflared** type, and copy its token into `TUNNEL_TOKEN`.
2. Add a **public hostname** to it: your domain, with the service `http://adamrms:80`.

Cloudflare provides the HTTPS certificate, and tells AnthroRMS each visitor's real address in the `CF-Connecting-IP` header. Keep uploads under Cloudflare's request size limit (100MB on the free plan).

## Things to know

- Keep a copy of the backups somewhere other than the bucket's own account, and try restoring one now and then: see [Backups & Upgrades](./upgrading).
- The database dumps don't include uploaded files. Back up the `adamrms_files` volume as well, or use [S3 storage](./s3-storage) for files.
- Watchtower upgrades AnthroRMS as soon as a release comes out, without asking. To upgrade when you choose instead, remove it, or replace `latest` with a release number: see [Choosing your version](./upgrading#choosing-your-version).
