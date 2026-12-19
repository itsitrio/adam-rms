---
sidebar_position: 5
title: Synology NAS Docker Compose
---

This Docker Compose setup runs AnthroRMS and a MySQL database in Container Manager on a Synology NAS, with hourly database backups.

Uploaded files and database backups are kept in folders next to the `docker-compose.yml` file (`files` and `backups`), using [local file storage](./s3-storage#local-storage), so no S3 service is needed and both are included when you back up the folder with Hyper Backup. If you would rather keep files in an S3-compatible service, see [File & Image Storage](./s3-storage).

Upload the `docker-compose.yml` file in the same directory as the `.env` on your Synology, and create the `files` and `backups` folders next to it. Change the database password `passDocker` to a long random one, in all three places it appears, and change `CONFIG_ROOTURL` to your NAS's address.

```yaml
services:
  adamrms_db:
    image: index.docker.io/mysql/mysql-server:8.0
    command: --default-authentication-plugin=mysql_native_password --innodb-thread-concurrency=0 --sort_buffer_size=512K
    container_name: adamrms_db
    #ports: # Disable this if you would like to keep the database on the local machine only (recommended)
    #  - 3306:3306
    volumes:
      - adamrms_db_data:/var/lib/mysql
      - /etc/localtime:/etc/localtime:ro
    restart: always
    environment:
      - MYSQL_DATABASE=adamrms
      - MYSQL_ROOT_HOST=%
      - MYSQL_USER=userDocker
      - MYSQL_PASSWORD=passDocker
    env_file:
      - .env
    healthcheck:
      test:
        [
          "CMD",
          "mysqladmin",
          "ping",
          "-h",
          "localhost",
          "-u",
          "root",
          "-p$$MYSQL_ROOT_PASSWORD",
        ]
      timeout: 20s
      retries: 10
  adamrms:
    image: ghcr.io/itsitrio/adam-rms:latest
    container_name: adamrms
    restart: always
    depends_on:
      adamrms_db:
        condition: service_healthy
    environment:
      - DB_HOSTNAME=adamrms_db
      - DB_DATABASE=adamrms
      - DB_USERNAME=userDocker
      - DB_PASSWORD=passDocker
      - DB_PORT=3306
      # The address you will open AnthroRMS at: your NAS's address and port 8089, or your domain if a reverse proxy serves it
      - CONFIG_ROOTURL=http://192.168.1.10:8089
      - CONFIG_FILES_ENABLED=Enabled
      - CONFIG_FILES_STORAGE_DRIVER=Local
    volumes:
      - ./files:/var/www/html/storage
    user: root
    ports:
    - "8089:80"
  adamrms_mysql-backup:
    image: index.docker.io/databack/mysql-backup:1.0.0-rc5
    restart: unless-stopped
    container_name: adamrms_mysql-backup
    command: dump
    environment:
      - DB_SERVER=adamrms_db
      - DB_PORT=3306
      - DB_USER=userDocker
      - DB_PASS=passDocker
      - DB_NAMES=adamrms
      - NO_DATABASE_NAME=true
      - DB_DUMP_FREQUENCY=60 #Hourly
      - DB_DUMP_BEGIN=+2
      - COMPRESSION=gzip
      - DB_DUMP_SAFECHARS=true
      - NICE=true
      - DB_DUMP_TARGET=/db
    env_file:
      - .env
    depends_on:
      adamrms_db:
        condition: service_healthy
    user: root
    volumes:
      - /etc/localtime:/etc/localtime:ro
      - ./backups:/db
  adamrms_watchtower:
    image: index.docker.io/containrrr/watchtower:1.7.1
    container_name: adamrms_watchtower
    restart: always
    environment:
      - WATCHTOWER_CLEANUP=true
      - WATCHTOWER_POLL_INTERVAL=60
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock
volumes:
  adamrms_db_data: {}
```

## Environment Variables

Place the following environment variables in a `.env` file in the same directory as the `docker-compose.yml` file.

```bash
# A long random password for the database's root user
MYSQL_ROOT_PASSWORD=

```

## Create the Project

In Container Manager, go to **Project** and click **Create**.

Give it a name, choose the folder where you stored `docker-compose.yml`, and choose to use the existing file.


Once the project has started, AnthroRMS is available on port 8089 of your NAS, and files can be uploaded straight away. Log in with the username `username` and the password `password!`, and change the password straight away: see [The first login](./intro#the-first-login).

Over plain `http`, phones and tablets can't use their camera to scan barcodes. To serve AnthroRMS over HTTPS, use the NAS's reverse proxy (**Control Panel → Login Portal → Advanced → Reverse Proxy**) with a certificate for your domain, and set `CONFIG_ROOTURL` to the `https://` address.

The `adamrms_watchtower` container installs new versions of AnthroRMS as soon as they are released. Remove it to upgrade by hand instead: see [Backups & Upgrades](./upgrading).

## Moving from MinIO

Earlier versions of this guide stored files in MinIO. To move them into the `files` folder:

1. Create the `files` folder, and add it to the `adamrms` service as above (`./files:/var/www/html/storage`), but keep MinIO and the `CONFIG_AWS_S3_*` settings for now. Make sure `CONFIG_AWS_S3_SERVER_ENDPOINT` uses MinIO's S3 API port, `http://adamrms_minio:9000` - earlier versions of this guide gave port 9001, which is MinIO's web console.
2. Copy the files across:

   ```sh
   docker exec -it adamrms php bin/file-storage.php migrate --to=Local
   ```

3. Switch to the configuration above, which stores new uploads locally, and remove MinIO once you are happy everything is there.

See [moving files between drivers](./s3-storage#moving-files-between-drivers) for more.
