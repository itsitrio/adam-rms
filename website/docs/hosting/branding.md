---
sidebar_position: 14
title: "Branding (White-label)"
help_for:
  - server/branding.php
  - server/brandingPreview.php
---

If you host AnthroRMS for your own organization or customers, you can replace the AnthroRMS images and the look of the login page with your own. Branding is server-wide: it applies to every business and every visitor on your installation. (Each business's own logo on its quotes, invoices and other documents is set separately, by that business.)

To change it, click **Server admin** at the bottom of the menu on the left, then **Branding**. You need the **Change the server configuration** server permission, the same as for the [configuration page](./configuration-reference). The name of the site is the **Whitelabel project name override** (`PROJECT_NAME`) on the configuration page's [Customisation](./configuration-reference#customisation) tab.

Every branding setting is empty to begin with, and an empty setting keeps AnthroRMS's own image or look, so nothing changes until you set something. Each image shows a preview beside its box as you upload or type, on the background it will be shown on (light and dark for the menu icon). **Preview login page** shows the login page as visitors see it with the saved settings, with a link back to the Branding page.

![The Branding page, with the server admin menu on the left and boxes for the login page logo, icon, icon for dark themes and favicon, each with Upload and remove buttons and a preview beside it](/img/screenshots/server-branding.png)

## Giving an image

Each image has an **Upload** button beside its box. Choose a PNG, JPEG, GIF, WebP, ICO or SVG file of up to 4MB: it is uploaded straight away, its address is put in the box (starting `/api/branding/image.php`) and its preview is shown. An uploaded image is used once you click **Save**. The **×** button empties a box, to go back to the built-in image.

Uploaded branding images are kept in AnthroRMS's database, so uploading works whether or not [file storage](./s3-storage) is set up, and they are included in your database backups. Anyone can view them without logging in, as they have to be for the login page and emails. When you save, any uploaded image that no setting uses any more (one you replaced, or uploaded and didn't save) is removed.

Instead of uploading, you can type an image's address in its box:

- a web address starting with `https://` (or `http://`), such as an image in your website or a public storage bucket, or
- a path starting with `/` for a file served alongside AnthroRMS, such as `/static-assets/img/logo.png` (the site's root URL is added in front of it).

Only the characters allowed in a web address are accepted, without quotes, brackets, spaces or backslashes (use `%20` for a space). If your site uses `https://`, use `https://` addresses for images too, or browsers may refuse them.

If the **Content Security Policy** is enabled (Security & Login tab of the configuration page), AnthroRMS allows the sites your branding images come from automatically once they are saved.

## Settings

| Setting | Key | Default | Description |
|---------|-----|---------|-------------|
| Login page logo | `BRANDING_LOGIN_LOGO` | AnthroRMS logo | At the top of the login, sign-up and password pages, on a white box. Shown up to 5em high. |
| Icon | `BRANDING_ICON` | AnthroRMS icon | The small square icon beside the site name at the top of the menu, on a light background. Also on the login page's "Create new account" button. |
| Icon for dark themes | `BRANDING_ICON_DARK` | The **Icon**, or the AnthroRMS icon if that is empty too | The menu icon for people using a dark theme. Check that it can be seen on a dark background. |
| Favicon | `BRANDING_FAVICON` | AnthroRMS favicons | The icon in the browser tab (PNG, ICO or SVG, 32x32 pixels or larger). |
| Home screen icon | `BRANDING_APP_ICON` | The **Favicon**, or the AnthroRMS icons if that is empty too | The icon shown when the site is added to a phone or tablet's home screen (180x180 pixels). |
| Login page background image | `BRANDING_LOGIN_BACKGROUND` | AnthroRMS spotlight | Covers the whole login page behind the box. |
| Login page background colour | `BRANDING_LOGIN_BACKGROUND_COLOUR` | AnthroRMS spotlight | A color such as `#1a2b3c`, shown instead of the spotlight and behind the background image while it loads. |
| Login page layout | `BRANDING_LOGIN_LAYOUT` | Box in the centre | Where the login box sits: see [Login page layouts](#login-page-layouts). |
| Login page heading | `BRANDING_LOGIN_HEADING` | None | A heading under the logo, such as a welcome (up to 100 characters). |
| Login page message | `BRANDING_LOGIN_MESSAGE` | None | A line of text under the heading, such as who to contact for an account (up to 500 characters). |
| Login page link text | `BRANDING_LOGIN_LINK_TEXT` | None | The words of an extra link at the bottom of the login page, such as "Help". Shown when both the text and the address are set. |
| Login page link address | `BRANDING_LOGIN_LINK_URL` | None | Where the extra link goes (`http://` or `https://` only). |
| Login page About link | `BRANDING_LOGIN_ABOUT_URL` | `https://github.com/itsitrio/adam-rms` | Where the About link at the bottom of the login page goes. Clear it to hide the link. |
| Version number on the login page | `BRANDING_LOGIN_VERSION` | Show | Whether the login page shows the AnthroRMS version number in its bottom corner. |
| Email logo | `BRANDING_EMAIL_LOGO` | White AnthroRMS logo | At the top of every email, on a dark gray (`#222222`) background, 200 pixels wide. It must be reachable from the internet, or recipients won't see it. |
| Barcode label logo | `BRANDING_LABEL_LOGO` | AnthroRMS logo | The platform logo a business can choose to print on asset barcode labels. |

## Login page layouts

The **Login page layout** chooses where the login box sits on a computer screen. The Branding page shows a small sketch of the one you pick.

| Layout | What visitors see |
|--------|-------------------|
| Box in the centre | The login box floats in the middle of the page, over the background. This is the default. |
| Box on the left | The same box, toward the left of the page. |
| Box on the right | The same box, toward the right of the page. |
| Panel on the left | A white column the full height of the page on the left holds the login form, with the background filling the rest of the page. |
| Panel on the right | The same, with the column on the right. |

The side layouts suit a background image with its subject off to one side. On phones and other narrow screens (under 768 pixels wide) every layout shows the box in the center. The layout also applies to the other pages that share the login page's look, such as sign-up and two-step verification.

When a background image or color is set, the login page's spotlight animation is turned off and the links at the bottom get a dark strip behind them so they stay readable.

The heading, message and link text are shown as plain text: HTML in them is shown as typed, not run. These settings have no environment variable fallbacks.
