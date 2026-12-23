---
sidebar_position: 20
title: Emails
---

AnthroRMS sends emails for password resets, email address verification, the mobile app's login links, the notifications people choose on their account page, and [purchase orders](../user-guide/business/purchase-orders#sending) sent to vendors. It can send them through any SMTP server, or through the API of Sendgrid, Mailgun, Postmark or Cloudflare.

Until email is set up, AnthroRMS sends nothing, and new users don't have to verify their email address. Purchase orders can't be sent from their pages, which say so.

## Turning email on

1. Click **Server admin** at the bottom of the menu on the left, then **Configuration**, then the **Email** tab.
2. Choose the **Email provider** and fill in its settings, as described below.
3. Set **From email address** to the address emails come from. It should be on a domain your provider is allowed to send for, or emails are likely to be refused or end up as spam. Emails show the site's name (the **Whitelabel project name override** on the Customisation tab) as the sender's name.
4. Set **Email sending** to `Enabled`, and click **Save**.

To check it works, log out, type your email address on the login page and click **Reset my password**.

If an email can't be sent, the page that sent it carries on, and the reason is written to the server's error log (`docker logs` for the Docker image).

The **Email Footer** setting is added to the bottom of every email, and the **Email logo** on the [Branding](./branding) page is shown at the top.

### Emails to vendors

An email that sends a purchase order comes from your from address, but shows the business's name instead of the site's name and logo, and replies go to the user who sent it. It has the PDF attached, up to 10MB, so your provider needs to accept messages of that size (about 14MB once encoded). The user is shown the reason if it can't be sent.

Your server's PHP limits apply to the PDF too: `upload_max_filesize` and `post_max_size`.

A business can choose to add a link where the vendor confirms the purchase order. It opens `/public/purchaseOrder.php` on your site, so that address has to be reachable from outside your network if businesses use it.

## SMTP

SMTP is the default provider, and works with any mail server or relay, including the SMTP relays of the providers below.

| Setting | What to put |
|---------|-------------|
| SMTP server address | The mail server's host name, such as `smtp.example.com` |
| SMTP server port | Usually `465` with `SSL`, or `587` with `TLS` |
| SMTP encryption type | `SSL` (encrypted from the start), `TLS` (STARTTLS: starts plain, then encrypts) or `None` |
| SMTP server username and SMTP server password | The login for the mail server. Leave either empty to send without logging in, for a relay that accepts mail from your server's address |

AnthroRMS gives up on a mail server that doesn't answer within 15 seconds.

## Sendgrid

1. In [Sendgrid](https://sendgrid.com/), set up [domain authentication](https://www.twilio.com/docs/sendgrid/ui/account-and-settings/how-to-set-up-domain-authentication) for the domain of your from address.
2. Create an [API key](https://app.sendgrid.com/settings/api_keys) with permission to send mail.
3. Set **Email provider** to `Sendgrid` and put the key in **Email Service API key**.

## Mailgun

1. In [Mailgun](https://www.mailgun.com/), add and verify the domain of your from address. AnthroRMS sends through the domain in the from address, so they must match.
2. Create an API key for your account's region: [US](https://app.mailgun.com/settings/api_security) or [EU](https://app.eu.mailgun.com/settings/api_security).
3. Set **Email provider** to `Mailgun`, put the key in **Email Service API key**, and set **Mailgun Server Location** to `US` or `EU` to match. If it's empty, the US region is used.

## Postmark

1. In [Postmark](https://postmarkapp.com/), choose a server (the default **My First Server** is fine) and copy the **Server API token** of its transactional stream.
2. Add a [sender signature or domain](https://account.postmarkapp.com/signature_domains) for your from address.
3. Set **Email provider** to `Postmark` and put the token in **Email Service API key**.

## Cloudflare

AnthroRMS can send through [Cloudflare's Email Service](https://developers.cloudflare.com/email-service/).

1. Set up email sending for the domain of your from address in the Cloudflare dashboard.
2. Create an API token that may send email for your account.
3. Set **Email provider** to `Cloudflare`, put the token in **Email Service API key**, and your Cloudflare account ID (shown in the dashboard's sidebar and in its URL) in **Cloudflare Account ID**.

## Environment variables

These email settings can also be given as environment variables, which are used until a value is saved on the configuration page:

| Setting | Environment variable |
|---------|----------------------|
| Email sending | `CONFIG_EMAILS_ENABLED` |
| Email provider | `CONFIG_EMAILS_PROVIDER` |
| From email address | `CONFIG_EMAILS_FROM_EMAIL` |
| Email Service API key | `bCMS__SendGridAPIKEY` (for every provider that uses an API key, despite its name) |
| Cloudflare Account ID | `CONFIG_EMAILS_CLOUDFLARE_ACCOUNT_ID` |
| SMTP server address | `CONFIG_EMAILS_SMTP_SERVER` |
| SMTP server port | `CONFIG_EMAILS_SMTP_PORT` |

The SMTP username, password and encryption type, and the Mailgun location, can only be set on the configuration page.

If there is a provider you'd like to use that isn't here, please [ask for it on GitHub](https://github.com/itsitrio/adam-rms/issues/new?labels=enhancement&title=%5BFEATURE%5D+%3Ctitle%3E).
