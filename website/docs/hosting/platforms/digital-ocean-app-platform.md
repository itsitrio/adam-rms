---
sidebar_position: 1
title: DigitalOcean App Platform
---

AnthroRMS can be deployed on the [DigitalOcean App Platform](https://www.digitalocean.com/products/app-platform/), a Platform as a Service (PaaS) offering that allows you to deploy, manage, and scale applications without needing to manage the underlying infrastructure.

The App Specification below is an example of deploying AnthroRMS on the App Platform. It builds AnthroRMS from its GitHub repository as a PHP service, runs the [database migrations](../upgrading) and seeds each time it starts (the seeds add the first administrator account and the starting data, and do nothing once they have run), and connects to a DigitalOcean Managed MySQL database. Replace `DATABASEID`, `DATABASEPORT` and `DATABASESECRET` with your database's details, and give `DB_PASSWORD` as an encrypted (secret) variable. If you deploy from your own fork, change `repo` to it.

```yaml
alerts:
  - rule: DEPLOYMENT_FAILED
  - rule: DOMAIN_FAILED
envs:
  - key: CONFIG_ROOTURL
    scope: RUN_AND_BUILD_TIME
    value: ${APP_URL}
  - key: DB_HOSTNAME
    scope: RUN_AND_BUILD_TIME
    value: DATABASEID.db.ondigitalocean.com
  - key: DB_DATABASE
    scope: RUN_AND_BUILD_TIME
    value: adamrms
  - key: DB_USERNAME
    scope: RUN_AND_BUILD_TIME
    value: adamrms
  - key: DB_PORT
    scope: RUN_AND_BUILD_TIME
    value: "DATABASEPORT"
  - key: VERSION_NUMBER
    scope: RUN_AND_BUILD_TIME
    value: ${_self.COMMIT_HASH}
  - key: DB_PASSWORD
    scope: RUN_AND_BUILD_TIME
    type: SECRET
    value: DATABASESECRET
ingress:
  rules:
    - component:
        name: adam-rms
        rewrite: /src/
      match:
        path:
          prefix: /
name: adam-rms
services:
  - environment_slug: php
    github:
      branch: main
      deploy_on_push: true
      repo: itsitrio/adam-rms
    health_check:
      http_path: /src/api/onlineCheck.php
      initial_delay_seconds: 10
      period_seconds: 5
      timeout_seconds: 1
    http_port: 8080
    instance_count: 1
    name: adam-rms
    run_command:
      "php vendor/bin/phinx migrate -e production && php vendor/bin/phinx
      seed:run -e production && heroku-php-apache2 -F /php-fpm.conf"
    source_dir: /
```

`CONFIG_ROOTURL` gives AnthroRMS the app's address, so the [first-run setup](../intro#the-first-login) has it filled in. Once AnthroRMS is running, open the app's address to finish setting it up.

The App Platform doesn't keep files written to the app's disk, so set up an [S3-compatible bucket](../s3-storage) for uploaded files rather than using local storage, and make sure your managed database has backups turned on.

These screenshots, from DigitalOcean's control panel, show where the settings above go. They were taken before the seed command was added: use the run command from the App Specification above. The web addresses shown under some boxes are those of the app the screenshots were taken from; yours show your app's own address.

![The App Platform's Commands settings: an empty Build Command and a Run Command that runs the migrations and starts heroku-php-apache2](/img/hosting-docs/digital-ocean/commands.png)

![The App Platform's App-Level Environment Variables: CONFIG_ROOTURL, DB_HOSTNAME, DB_DATABASE, DB_USERNAME, DB_PORT, VERSION_NUMBER and an encrypted DB_PASSWORD](/img/hosting-docs/digital-ocean/env-vars.png)

![The App Platform's HTTP request routes, sending / to the app with the path rewritten to /src/](/img/hosting-docs/digital-ocean/http-routes.png)

![The App Platform's port and health check settings, with port 8080 and the health check path /src/api/onlineCheck.php](/img/hosting-docs/digital-ocean/ports-health.png)
