---
sidebar_position: 2
title: Simple Docker Compose
---

This Docker Compose setup runs AnthroRMS and a MySQL database on one computer, for trying AnthroRMS out. It serves plain `http` on port 8080, so for a real installation use [Docker Compose with HTTPS](./production-docker-compose) instead.

Uploaded files are kept in a Docker volume, using [local file storage](./s3-storage#local-storage).

## Files

Put these two files in an empty folder.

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
    ports: # AnthroRMS listens on port 80 inside the container; this makes it port 8080 on this computer
      - 8080:80
    environment:
      # The address you will open AnthroRMS at. Change it if you browse from another computer
      - CONFIG_ROOTURL=http://localhost:8080
      - DB_HOSTNAME=db
      - DB_DATABASE=adamrms
      - DB_USERNAME=adamrms
      - DB_PASSWORD=${DB_PASSWORD}
      - DB_PORT=3306
      # Keep uploaded files in the adamrms_files volume
      - CONFIG_FILES_ENABLED=Enabled
      - CONFIG_FILES_STORAGE_DRIVER=Local
    volumes:
      - adamrms_files:/var/www/html/storage
volumes:
  db_data: {}
  adamrms_files: {}
```

### `.env`

```bash
# Passwords for the database - make up two long random ones
DB_PASSWORD=CHANGE-ME
DB_ROOT_PASSWORD=CHANGE-ME-TOO
```

## Start it

From the folder, run:

```sh
docker compose up -d
```

The first start takes a minute or so while MySQL sets itself up and AnthroRMS creates its tables. `docker compose logs -f adamrms` shows how it's getting on: it is ready once it says `AnthroRMS - Starting Apache2`.

## Log in

Open [http://localhost:8080](http://localhost:8080) and log in with the username `username` and the password `password!`, then change the password straight away. See [The first login](./intro#the-first-login) for what to do next.

:::note
Over plain `http`, browsers only allow camera barcode scanning on `localhost`. To scan with a phone or tablet's camera, AnthroRMS needs to be served over HTTPS: see [Docker Compose with HTTPS](./production-docker-compose). USB and Bluetooth barcode scanners work either way.
:::

## Stopping and removing it

`docker compose down` stops AnthroRMS and keeps your data in the two volumes. `docker compose down -v` also deletes the volumes, and with them the database and every uploaded file.
