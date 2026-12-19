---
sidebar_position: 21
title: Sign-in & Authentication
---

People always log in to AnthroRMS with a username or email address and a password. As the server administrator you can also let them sign in with a Google or Microsoft account. Two-step verification and passkeys need no setting up on the server.

## How logins work

- A login lasts 12 hours, then the person logs in again.
- Each login is tied to the IP address it started from. Behind a reverse proxy, AnthroRMS reads the visitor's address from the `X-Forwarded-For` header (or `CF-Connecting-IP` behind Cloudflare), so the proxy must send it: see [Using your own reverse proxy](./production-docker-compose#using-your-own-reverse-proxy).
- To log someone out everywhere, use the button on the [Users](./server-users) page.
- **User Signup** on the configuration page's Security & Login tab decides whether people can create their own account. See the [configuration reference](./configuration-reference#security--login).

## Google

1. In the [Google Cloud console](https://console.cloud.google.com/), create a project (or choose one), and set up its **OAuth consent screen** with your site's name.
2. Under **APIs & Services → Credentials**, create an **OAuth client ID** of the type **Web application**.
3. Add both of these as **Authorized redirect URIs**, replacing `rms.example.com` with your Root URL's address:
   - `https://rms.example.com/login/oauth/google.php`
   - `https://rms.example.com/api/account/oauth-link/google.php`
4. In AnthroRMS, click **Server admin**, then **Configuration**, then the **Authentication** tab. Put the client ID in **Google Auth Key** and the client secret in **Google Auth Secret**, and click **Save**. Leave **Google Auth Scope** as it is.

## Microsoft

1. In the [Microsoft Entra admin center](https://entra.microsoft.com/) (or the Azure portal), go to **App registrations** and create a **New registration**.
2. Under **Supported account types**, choose **Accounts in any organizational directory and personal Microsoft accounts**: AnthroRMS signs in through Microsoft's shared (`common`) endpoint, which needs this.
3. Under **Redirect URI**, choose **Web** and add both of these, replacing `rms.example.com` with your Root URL's address:
   - `https://rms.example.com/login/oauth/microsoft.php`
   - `https://rms.example.com/api/account/oauth-link/microsoft.php`
4. Under **Certificates & secrets**, create a client secret, and copy its **Value** (not its ID).
5. In AnthroRMS, on the **Authentication** tab of the configuration page, put the registration's **Application (client) ID** in **Microsoft Auth App ID** and the secret's value in **Microsoft Auth Secret**, and click **Save**.

Microsoft client secrets expire. Make a note to create a new one, and save it in AnthroRMS, before the old one runs out.

## What happens when someone signs in with Google or Microsoft

Once a provider's ID and secret are both saved, the login page offers a button for it.

- If the Google or Microsoft account is already linked to an AnthroRMS account, the person is logged in.
- If an AnthroRMS account has the same email address but isn't linked, AnthroRMS doesn't link them by itself. The person is asked to log in with their password, then link the account from their account page (**Sign-in & security**, **Link to Google Account** or **Link to Microsoft Account**).
- If there's no matching account and **User Signup** is `Enabled`, a new account is created from the Google or Microsoft profile. If signup is disabled, the person is told to ask their business's administrator.

Google and Microsoft sign-ins don't ask for a two-step verification code, as those providers do their own.

## Two-step verification and passkeys

Each person can turn on two-step verification for their own password logins (with an authenticator app, and recovery codes), and add passkeys, from **Sign-in & security** on their account page. A business can require everyone in it to use two-step verification from its own settings.

There's nothing to set up on the server, but:

- Passkeys belong to your site's domain, taken from the **Root URL**. If you move AnthroRMS to a different domain, everyone's passkeys stop working there and they need to add new ones. Browsers only allow passkeys over `https` (or on `localhost`).
- Authenticator app codes depend on the time, so keep the server's clock right (with NTP).
- If someone loses their device and their recovery codes, a server administrator with the **Users: Edit** server permission can open their account from the [Users](./server-users) page and click **Turn off two-step verification** on their **Profile**, so they can log in with just their password and set it up again.

## The mobile app

The AdamRMS mobile app logs in to your server with the same accounts. Logins in the app are signed with the **JWT Key**, so changing that key logs everyone out of the app.
