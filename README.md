<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Smoke Test</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-smoke-test"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-smoke-test/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-smoke-test?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-smoke-test/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">Checks your key pages after every update or deploy, finds what broke and which plugin broke it, and rolls it back.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="A plugin update on the Plugins screen breaks the front end: the check turns red, names the plugin, and one click rolls it back" width="880">
</p>

---

An update or a deploy breaks checkout, wp-admin or a page template, and the first person to notice is a customer. WordPress itself only checks the home page for a fatal error, and only after automatic updates. The tools that do more need a SaaS account and a site the public can reach. Axle Smoke Test checks your key pages from your own server right after every change, tells you what broke and which plugin or theme broke it, and rolls it back. Nothing leaves your site.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- Runs by itself after plugin, theme, core and translation updates (manual or automatic), plugin installs and activations, theme switches and deploys (a five-minute code fingerprint check). Also on demand, from WP-CLI with an exit code for pipelines, the REST API
- Server checks of each key URL: expected status, fatal errors (core's own scrape check), PHP warnings, the critical error page, blank pages, missing scripts and stylesheets, a header, form or Add to cart button that went missing, your own must-contain rules, and text changes. wp-admin screens open as a signed-in admin with a single-use, 60-second login
- Browser checks in a hidden frame of an admin's browser: JavaScript errors, failed files and images, and where the landmarks sit. Cron runs wait for the next admin page view
- Red, amber, green against a baseline, with every error blamed on the plugin or theme it came from. Accept a run as the new baseline after a redesign
- Pages that are fine but empty: each key URL learns a structure fingerprint (header, menu, footer, forms and where they post, Add to cart buttons, search and login forms, bucketed counts of links, images and buttons, the size of the text). A part that disappears turns the page red in plain words ("The page no longer has a form. It had 1."), big drops are amber, and each finding can be accepted on its own
- Coverage: after the key URLs, a run also opens the newest page for every block type, shortcode and template your site uses, found by a background scan, so a gallery update that breaks only posts with a gallery is caught. The same error on many pages is one finding with the pages folded under it
- Page rules: "must contain" and "must not contain" per URL, as text or a simple CSS selector, edited next to the URL. The browser also checks that a required element is visible
- Shops and multilingual sites: WooCommerce shop, an in-stock product, cart, checkout and account pages come with rules for what they must render. WPML, Polylang and TranslatePress sites are offered each language's home page (and shop pages) with one click, never added silently
- Checks as a role: open the dashboard, profile and WooCommerce account pages as a test user with the role you choose (editor, customer, any but administrator), to catch a page that breaks for them and not for admins. The user is made by the plugin, has no password and cannot sign in, and goes away when you switch it off or uninstall. View only
- **Key URLs** picked from the site (home, latest post and page, a category, search, a 404, feed, REST API, login, dashboard, Plugins screen, WooCommerce pages) plus your own, each with its expected status
- Rollback: every plugin and theme is zipped before its update. One click (or WP-CLI, or auto rollback, off by default) puts it back, clears OPcache and checks again. Version options that changed are listed, since the database is not undone
- Shop walk: on WooCommerce sites, adds the cheapest product to a throwaway cart, works out the totals, lists the payment methods and builds the checkout fields, and stops before payment. No order is made
- Find the culprit: after a batch update turns a run red, one button rolls back half of the updated plugins, checks, and narrows it down to one, then puts every new version back. Twelve plugins take five checks
- What the site lost: pages can be green while an update removes a shortcode, block, REST route or recurring cron event. Each run compares what is registered with the last run and names the plugin that registered what disappeared
- Alerts by email, webhook (JSON or Slack), admin notice and Site Health, rate-limited per page
- Works with the Axle family: Activity Log with Undo logs runs, Update Rehearsal is suggested for the next update, Axle Read-Only Mode blocks rollbacks during a freeze
- An external worker contract for real screenshots from your own machine or CI, with a reference Playwright script
- Privacy export and erase, no page contents stored, secrets encrypted, WP-CLI for everything, read-only abilities, and multisite
- **The server too**: once a day it checks OPcache (and whether it skips wp-content), the object cache, PHP support and limits, the database, cron, loopback and files, from inside a real web request. Each problem comes with the fix for your host and a support ticket to paste
- **Which update made the site slower**: key pages are timed every day and after each update, and a slowdown is matched to the updates in between. "Confirm it" loads the page once without one plugin to see if that plugin adds the time
- **What stops the page cache**: loads your key pages twice as a visitor and names the cookie, header or plugin that makes them skip the cache
- **Compare two servers**: put the report of staging next to production, with paths, hostnames, email addresses and IP addresses taken out

## Install

1. Download `axle-smoke-test.zip` from the [latest release](https://github.com/aryanjasala/axle-smoke-test/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-smoke-test/releases/latest/download/axle-smoke-test.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-smoke-test](https://try.axlewp.com/axle-smoke-test) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Update a plugin from the Plugins screen and the check runs right there. Or from a deploy pipeline:

```sh
wp plugin update --all
wp axle-smoke-test run --reason="Deploy 4f2a9c1"
# url          tier    status  ms   verdict  reasons
# home         server  500     81   red      Fatal error: Uncaught Error: Call to undefined function ... [plugin:coffee-shop]
# Verdict: red (done)
# exit code 1

wp axle-smoke-test rollback 12 --yes
# Success: Rolled back Coffee Shop to 2.4.0. Run #13 after the rollback: green.
```

See what the server gets wrong, and which update made a page slower:

```sh
wp axle-smoke-test doctor check --status=critical,recommended
wp axle-smoke-test doctor fix opcache_coverage
wp axle-smoke-test doctor updates
```

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="A red run after an update: the fatal error grouped across pages, the plugin that caused it, and the one-click rollback"><br><sub>A red run after an update: the fatal error grouped across pages, the plugin that caused it, and the one-click rollback</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="The latest run, what the coverage check covers, and every run before it"><br><sub>The latest run, what the coverage check covers, and every run before it</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="Right after an update on the Plugins screen, the check runs and shows the verdict"><br><sub>Right after an update on the Plugins screen, the check runs and shows the verdict</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="An amber run: a new JavaScript error, found by the check in your browser"><br><sub>An amber run: a new JavaScript error, found by the check in your browser</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="Settings: key URLs, what to check and how to be told"><br><sub>Settings: key URLs, what to check and how to be told</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="Server: the checks, with OPcache skipping wp-content and the blacklist that causes it"><br><sub>Server: the checks, with OPcache skipping wp-content and the blacklist that causes it</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-7.png" alt="Which update made the site slower, named on the timeline"><br><sub>Which update made the site slower, named on the timeline</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-8.png" alt="The page cache test: the cookie that makes every page skip the cache, and the plugin behind it"><br><sub>The page cache test: the cookie that makes every page skip the cache, and the plugin behind it</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | Tiers, triggers, key URLs, verdicts, baselines, rollback, alerts, server checks, page timing, the page cache test, comparing two servers, hooks, read-only abilities, REST API and the worker, WP-CLI, security and data |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-smoke-test.php      plugin header and PSR-4 autoloader
early.php                loaded by the optional early must-use plugin
src/
├── Plugin.php           creates the services
├── Schema.php           tables, schedules, activation
├── Settings.php         settings, secrets, the capability
├── Urls.php             key URLs
├── Checker.php          the server tier
├── Analyzer.php         HTML hash, text, landmarks, assets
├── Structure.php        structure fingerprint, rules, findings
├── Rules.php            per-URL rules, accepted findings
├── Presets.php          shop and language pages
├── ErrorCollector.php   PHP errors during a loopback
├── DebugLog.php         new lines in debug.log
├── AdminSession.php     the single-use wp-admin login
├── RoleUser.php         the test user for checks as a role
├── Verdict.php          red, amber, green
├── Attribution.php      which plugin or theme
├── Coverage.php         one page per block, shortcode and template
├── Runner.php           queue, run, baseline
├── Runs.php             the two tables
├── Triggers.php         updates, installs, theme switches, deploys
├── Fingerprint.php      the deploy check
├── Backups.php          zips before updates
├── Rollback.php         restore, OPcache, auto rollback
├── Alerts.php           email, webhook, notice
├── Family.php           the other Axle plugins
├── Browser/Injector.php the browser tier's collector
├── Rest/Controller.php  REST API and worker contract
├── Admin/               Tools > Smoke Test, the panel, Network Admin
├── Health/SiteHealth.php
├── Abilities.php
├── Privacy.php
├── Cli/Command.php      wp axle-smoke-test
└── Doctor/              the server checks: Module.php is the switch, Import.php copies Runtime Doctor's data
data/doctor/             fixes per host, PHP and database support dates
assets/                  runner, collector, shared logic, styles
docs/worker/             reference Playwright worker (not in the zip)
tests/
├── Unit/                PHPUnit
├── js/                  Node tests for the shared logic
└── e2e/                 Playwright specs, fixtures and the Docker site
.wordpress-org/          screenshots
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
