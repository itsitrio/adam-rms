---
sidebar_position: 3
title: Writing Content
---

## Writing Content

:::note

When writing content don't forget to consider the [Style Guide](./../style-guide)

:::

The site uses Docusaurus flavoured Markdown and MDX - [checkout their docs](https://docusaurus.io/docs)

## Help inside the app

The User guide (`docs/user-guide/`) and Self Hosting (`docs/hosting/`) pages are also shown inside AnthroRMS, under **Help** in the menu and from the **?** in the top bar, so the help always matches the version that's running. The app reads the same Markdown files (`src/common/libs/Help/Help.php`), so there's one copy of each page. Self Hosting is only shown to users with a server permission. The contributor guide stays on the website.

The app understands ordinary Markdown, tables, admonitions (`:::note`, `:::tip`, `:::info`, `:::caution`, `:::warning`, `:::danger`, with an optional title), heading ids (`## A heading {#an-id}`), links to other pages (relative, such as `./maintenance` or `../account#notifications`) and pictures in `static/img/` (`/img/...`) or next to the page. It leaves out MDX `import` lines, and shows each tab of a `<Tabs>` block one after another under its label. Anything else written in MDX or HTML shows as text in the app, so avoid it in these pages.

These front matter keys are for the app, and the website ignores them:

```yaml
help_for: [maintenance/index.php, maintenance/job.php] # the app pages (paths inside src/) whose "?" opens this page
help_server_permission: CONFIG:SET                     # only show this page to users with this server permission
help_instance_permission: MAINTENANCE_JOBS:VIEW         # only show it to users with this permission in their business
help_hide: true                                         # leave this page out of the app
```

When two pages name the same app page in `help_for`, its **?** opens the one that comes first in the menu. An app page that no help page names opens the introduction.

The e2e check `static/help.spec.ts` fails if a page links to a page or picture that doesn't exist, names an app page in `help_for` that isn't there, or names a permission that doesn't exist. Run it with `npx playwright test static/help.spec.ts` from `e2e/`.
