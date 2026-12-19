---
sidebar_position: 2
title: Getting Started
help_for: [instances/join.php, instances/new.php]
---

# Getting started

AnthroRMS runs on a server that your organization, or someone it works with, looks after. Ask them for the address to open in your browser. This page takes you from that address to your first business.

## Create an account

![The AnthroRMS login page, with a "Create new AnthroRMS account" button above boxes for a username or email and a password, and "Reset my password" and "Login" buttons.](/img/screenshots/login.png)

If your installation lets people sign themselves up, the login page has a **Create new AnthroRMS account** button. If it doesn't, ask an administrator to create an account for you.

To sign up with an email address:

1. Choose **Create new AnthroRMS account**.
2. Enter your email address, a username (at least 6 characters), a password (at least 12 characters), and your first and last names.
3. Choose **Sign Up**. You're logged in straight away.

If your installation has Google or Microsoft sign-in set up, the login page also has **Login or Signup with Google** and **Login or Signup with Microsoft** buttons (just "Login with" when sign-ups are off). They log you in to the account with the same email address as your Google or Microsoft account, or create one if there isn't one and sign-ups are allowed.

## Log in

1. Enter your username or email address, and your password.
2. Choose **Login**.

If your account has [two-step verification](./account#two-step-verification) turned on, you're then asked for a code from your authenticator app, or to **Use a passkey**.

**Forgotten your password?** Type your username or email address into the first box and choose **Reset my password**. If the account exists, AnthroRMS emails a link to set a new one.

After too many wrong passwords in a row, the login page asks you to wait 5 minutes before trying again.

To log out, choose your picture at the top right of any page, then **Log out**.

### Before you get in

The first time you log in, and now and then afterwards, AnthroRMS may ask you to do something before it shows you anything else:

- **Accept the terms**: if your installation has terms of use, read them from the link and choose **I accept**.
- **Verify your email address**: if your installation sends email, open the link in the email it sent you. Check your spam folder if you can't find it, or choose **Re-send verification email**.
- **Set up two-step verification**: a business you belong to requires it. See [Two-step verification](./account#two-step-verification).
- **Change your password**: an administrator has asked you to choose a new one.
- **Choose a business**: you've asked to pick a business each time you log in. You can change this under **Profile** on your [account page](./account#business-when-you-log-in).

## Join a business

Everything in AnthroRMS, from assets and projects to clients, belongs to a business. One account can belong to several businesses, and what you can do in each depends on the role you're given there.

Until you belong to a business, AnthroRMS shows a welcome page with a **Join Business** box. There are two ways in:

- **A business inviting you**: if a business trusts your email address's domain (for example, everyone `@wrenfoldstage.com`), it's listed under "Business inviting you to join". Choose **Join** next to it. You need to have verified your email address first.
- **A signup code**: if a business has given you a code, type it into **Business Signup Code** and choose **Join**.

An administrator of the business can also add you to it from their side.

To join another business later, open the account menu at the top right (your picture) and choose **Join business**. Businesses that trust your email domain are listed in that menu as "Available to join".

## Create a business

If your installation allows it, the welcome page and the account menu offer **Create new business**. Fill in:

- **Business Name**
- **Address**, website, email and phone (optional)
- **Currency**: the currency your prices and invoices use
- **Your Role in Business**: a label for your job, such as "Manager", shown next to the business in the account menu

Choose **Create**. You become a member of the new business with the **Administrator** role, which has every permission in it. From there, set the business up in [Business settings](./business/business-settings) and invite others through [User management](./business/user-management).

If the menu says "Contact support to add new businesses" instead, only an administrator of the installation can create one.

## Switch between businesses

If you belong to more than one business, open the account menu at the top right (your picture). Under "Switch business" it lists them, with your role in each and a tick by the one you're in: choose one to move into it. You stay in that business until you switch again, and by default AnthroRMS opens the one you used last when you log in.

## Next steps

- [Dashboard and navigation](./dashboard): find your way around
- [Your account](./account): add a picture, turn on two-step verification and choose your notifications
- [Glossary](./glossary): what the words used in AnthroRMS mean
