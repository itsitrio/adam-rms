#!/bin/bash

# This file is used by the docker container to build the database schema and seed the database with initial data

# Stop at the first command that fails, so the server is never started on a database that failed to migrate
set -euo pipefail

cd /var/www/html

# Validate expected environment variables
echo "AnthroRMS - Checking for Environment Variables"
if [[ ! -v DB_HOSTNAME ]] || [[ ! -v DB_DATABASE ]] || [[ ! -v DB_USERNAME ]] || [[ ! -v DB_PASSWORD ]]; then
    echo "AnthroRMS - Expected Environment Variables not set"
    exit 1
fi

# Wait for the database to accept connections, for at most DB_WAIT_SECONDS (default 60)
echo "AnthroRMS - Waiting for the database"
DB_WAIT_SECONDS="${DB_WAIT_SECONDS:-60}"
DB_WAIT_UNTIL=$((SECONDS + DB_WAIT_SECONDS))
until DB_ERROR=$(php -r '
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    if (!@$db->real_connect(getenv("DB_HOSTNAME"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), getenv("DB_DATABASE"), (int) (getenv("DB_PORT") ?: 3306))) {
        echo mysqli_connect_error();
        exit(1);
    }
'); do
    if ((SECONDS >= DB_WAIT_UNTIL)); then
        echo "AnthroRMS - Could not connect to the database after ${DB_WAIT_SECONDS} seconds: ${DB_ERROR}"
        exit 1
    fi
    sleep 2
done

# Database migration & seed
echo "AnthroRMS - Starting Migration Script"

# Stop rather than start the app on a database that isn't migrated: the pages would fail on missing tables
if ! php vendor/bin/phinx migrate -e production; then
    echo "AnthroRMS - Database migration failed, not starting"
    exit 1
fi
if ! php vendor/bin/phinx seed:run -e production; then
    echo "AnthroRMS - Database seeding failed, not starting"
    exit 1
fi

APACHE_ARGUMENTS=()
if [[ "${DEV_MODE:-}" == 'true' ]]; then
    echo "AnthroRMS - Running in DEV MODE"
    # Lets docker/apache.conf turn on OPcache's check for changed files
    APACHE_ARGUMENTS+=(-DADAMRMS_DEV_MODE)
fi

# Start Server. exec replaces this script with Apache, so that Apache receives the container's stop signal and
# shuts down cleanly, rather than being killed once docker's stop timeout runs out
echo "AnthroRMS - Starting Apache2"
exec apache2-foreground "${APACHE_ARGUMENTS[@]}"
