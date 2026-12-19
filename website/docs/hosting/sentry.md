---
sidebar_position: 23
title: Error Reporting (Sentry)
---

AnthroRMS can send the errors it hits to [Sentry](https://sentry.io/), so you can see what went wrong, on which page and in which version, without searching your server's logs. It's optional: without it, errors are written to the web server's error log (`docker compose logs adamrms` for the Docker image).

## Turning it on

1. In Sentry, create a project for the **PHP** platform. Sentry shows the project's **DSN**, an address that looks like `https://0123abcd@o123456.ingest.sentry.io/1234567`. You can also find it later in the project's settings, under **Client Keys (DSN)**.
2. In AnthroRMS, click **Server admin** at the bottom of the menu on the left, then **Configuration**, and open the **Error Handling** tab.
3. Paste the DSN into **Sentry.io API key** and click **Save**.

Instead of the configuration page, you can give the DSN in the `bCMS__SENTRYLOGIN` environment variable. A DSN saved on the configuration page wins over the environment variable (see [Configuration Reference](./configuration-reference#error-handling)).

Errors are sent from the next page load. Each one is tagged with the AnthroRMS version number as its release, so you can tell which errors an upgrade fixed.

## What is sent

AnthroRMS sends uncaught errors and exceptions using Sentry's PHP SDK with its default settings. An error report can include the address of the page, the server's details and the code where the error happened, so choose a Sentry organization (or a [self-hosted Sentry](https://develop.sentry.dev/self-hosted/)) you are happy to hold that.

Nothing is sent while `DEV_MODE` is `true`, as development mode shows the full error on the page instead.

To stop sending errors, open the **Error Handling** tab, tick **remove it** beside **Sentry.io API key** and click **Save** (and remove `bCMS__SENTRYLOGIN` if you set it).

## Reporting a bug

If an error looks like a bug in AnthroRMS rather than in your setup, [open an issue on GitHub](https://github.com/itsitrio/adam-rms/issues/new) with the error message and the steps that led to it. Remove anything private, such as addresses, names and keys, before you post it.
