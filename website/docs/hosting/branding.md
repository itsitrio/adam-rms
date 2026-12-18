---
sidebar_position: 6
title: "Branding (White-label)"
---

# Branding (White-label)

If you host AdamRMS for your own organisation or customers, you can replace the AdamRMS images and the look of the login page with your own. Branding is server-wide: it applies to every business and every visitor on your installation. (Each business's own logo on its quotes, invoices and other documents is set separately, by that business.)

To change it, click **Server admin** at the bottom of the menu on the left, then **Branding**. You need the `CONFIG:SET` server permission, the same as for the [configuration page](./configuration-reference). The name of the site is the **Whitelabel project name override** (`PROJECT_NAME`) on the configuration page's Customisation tab.

Every branding setting is empty to begin with, and an empty setting keeps AdamRMS's own image or look, so nothing changes until you set something. Each image shows a preview beside its box as you type, on the background it will be shown on (light and dark for the menu icon). **Preview login page** shows the login page as visitors see it with the saved settings, with a link back to the Branding page.

## Giving an image

Give each image as either:

- a web address starting with `https://` (or `http://`), such as an image in your website or a public storage bucket, or
- a path starting with `/` for a file served alongside AdamRMS, such as `/static-assets/img/logo.png` (the site's root URL is added in front of it).

Images aren't uploaded through AdamRMS, so branding works whether or not [file storage](./s3-storage) is set up. Only the characters allowed in a web address are accepted, without quotes, brackets, spaces or backslashes (use `%20` for a space). If your site uses `https://`, use `https://` addresses for images too, or browsers may refuse them.

If the **Content Security Policy** is enabled (Security & Login tab of the configuration page), AdamRMS allows the sites your branding images come from automatically once they are saved.

## Settings

| Setting | Key | Default | Description |
|---------|-----|---------|-------------|
| Login page logo | `BRANDING_LOGIN_LOGO` | AdamRMS logo | At the top of the login, sign-up and password pages, on a white box. Shown up to 5em high. |
| Icon | `BRANDING_ICON` | AdamRMS icon | The small square icon beside the site name at the top of the menu, on a light background. Also on the login page's "Create new account" button. |
| Icon for dark themes | `BRANDING_ICON_DARK` | The **Icon**, or the white AdamRMS icon if that is empty too | The menu icon for people using a dark theme. Check that it can be seen on a dark background. |
| Favicon | `BRANDING_FAVICON` | AdamRMS favicons | The icon in the browser tab (PNG, ICO or SVG, 32x32 pixels or larger). |
| Home screen icon | `BRANDING_APP_ICON` | The **Favicon**, or the AdamRMS icons if that is empty too | The icon shown when the site is added to a phone or tablet's home screen (180x180 pixels). |
| Login page background image | `BRANDING_LOGIN_BACKGROUND` | AdamRMS spotlight | Covers the whole login page behind the box. |
| Login page background colour | `BRANDING_LOGIN_BACKGROUND_COLOUR` | AdamRMS spotlight | A colour such as `#1a2b3c`, shown instead of the spotlight and behind the background image while it loads. |
| Login page heading | `BRANDING_LOGIN_HEADING` | None | A heading under the logo, such as a welcome (up to 100 characters). |
| Login page message | `BRANDING_LOGIN_MESSAGE` | None | A line of text under the heading, such as who to contact for an account (up to 500 characters). |
| Login page link text | `BRANDING_LOGIN_LINK_TEXT` | None | The words of an extra link at the bottom of the login page, such as "Help". Shown when both the text and the address are set. |
| Login page link address | `BRANDING_LOGIN_LINK_URL` | None | Where the extra link goes (`http://` or `https://` only). |
| Login page About link | `BRANDING_LOGIN_ABOUT_URL` | `https://adam-rms.com` | Where the About link at the bottom of the login page goes. Clear it to hide the link. |
| Version number on the login page | `BRANDING_LOGIN_VERSION` | Show | Whether the login page shows the AdamRMS version number in its bottom corner. |
| Email logo | `BRANDING_EMAIL_LOGO` | White AdamRMS logo | At the top of every email, on a dark grey (`#222222`) background, 200 pixels wide. It must be reachable from the internet, or recipients won't see it. |
| Barcode label logo | `BRANDING_LABEL_LOGO` | AdamRMS logo | The platform logo a business can choose to print on asset barcode labels. |

When a background image or colour is set, the login page's spotlight animation is turned off and the links at the bottom get a dark strip behind them so they stay readable.

The heading, message and link text are shown as plain text: HTML in them is shown as typed, not run. These settings have no environment variable fallbacks.
