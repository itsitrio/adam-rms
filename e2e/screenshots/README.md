# Documentation screenshots

This folder makes the screenshots the documentation uses. It sets up a demo
business with realistic, hand-written data, opens each screen in Chromium and
saves a PNG of it to `website/static/img/screenshots/`. Run it again before a
release so the screenshots match the app.

It isn't part of the e2e test suite: `npm test` and CI never run it.

## Running it

```bash
cd e2e
npm install                       # once
npm run screenshots               # set PHP_BINARY=php8.3 if `php` isn't 8.3
```

It takes about two minutes and overwrites the PNGs in
`website/static/img/screenshots/`. Look over `git diff --stat` and a few of the
pictures before committing them.

It needs the same things as the e2e tests (PHP 8.3 with the Dockerfile's
extensions, `composer install`, MySQL with the devcontainer credentials), and
port 8080 free (or set `E2E_PORT`), so stop any e2e server first.

## The database

The screenshots use their own database, `adamrms_screenshots` (set
`SCREENSHOTS_DB_DATABASE` to use another; its name must contain
`screenshots`). It is **dropped and created again on every run**, so never
point it at a database you want to keep. The other connection settings come
from the same `DB_*` variables as the e2e tests.

The MySQL user needs to be able to create and drop that database. The
devcontainer's `user` can only use `db`, so as MySQL's root user run:

```sql
GRANT ALL ON `adamrms_screenshots`.* TO 'user'@'localhost';
```

changing the host part to match how that user is defined.

## What happens on a run

`globalSetup.ts`:

1. `reset.php` drops and creates the database.
2. Phinx runs the migrations and the default seeds, as a new installation does.
3. `seed.php` fills it with the demo business, Wrenfold Stage Rentals, Inc., a
   stage and AV rental company in Chicago: its users, clients, vendors, venues, gear,
   projects, crew, maintenance, training and so on. It charges in US dollars,
   shows weights in pounds, and prints its documents on US Letter paper. Everything is fixed except dates, which are relative to the day of the
   run, so the dashboard and calendar always have something on. It also sets
   the server's name (AnthroRMS) and branding from the images in `branding/`.
4. `finance.php` records the payments clients have made, using the totals the
   app itself works out (`src/api/projects/data.php`), and fills each project's
   finance cache the same way the app does.

The app then runs on PHP's built-in server, without `DEV_MODE`, and
`capture.shots.ts` takes each screenshot logged in as the business's director,
Rachel Thornbury (`rachel@wrenfoldstage.com`, password `password!`). The
version number, page loader, animations and the text cursor are hidden so
screenshots only change when the app does.

The window is 1440×900 at 2× pixel density, in the light theme, with US
English and Chicago time (the business's time zone).

To look around the demo business yourself, run the steps above once and then
start a server on that database, for example:

```bash
cd src
DB_DATABASE=adamrms_screenshots php -S 127.0.0.1:8080
```

## Adding a screenshot

Add a line to the list in `shots.ts`:

```ts
{ name: "maintenance-list", url: () => "/maintenance/" },
```

- `name` is the file name, so `maintenance-list.png`. Docs link to
  `/img/screenshots/<name>.png`; don't rename one without updating the docs.
- `url` is a function given the seed's output (IDs of projects, assets,
  users and so on), which many of the existing lines use.
- `before` runs on the page before the screenshot, to open a tab or a dialog.
- `clip` takes a CSS selector to capture just that element, and `fullPage`
  captures the whole page rather than the window.
- `loggedOut` takes it without logging in (as for the login page).

If the screen needs data the demo business doesn't have, add it to `seed.php`,
keeping it believable: invented company and people names, real manufacturers'
kit, sensible US prices.

You can take just one screenshot with
`npx playwright test --config screenshots/playwright.config.ts -g "<name>"`
(it still rebuilds the database first).
