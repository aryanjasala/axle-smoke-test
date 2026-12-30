=== Axle Smoke Test ===
Contributors: aryanjasala
Tags: smoke test, updates, rollback, performance, opcache
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Checks your key pages after every update or deploy, finds what broke and which plugin broke it, and rolls it back.

== Description ==

An update or a deploy breaks checkout, wp-admin or a page template, and the first person to notice is a customer. WordPress itself only checks the home page for a fatal error, and only after automatic updates. The tools that do more need a SaaS account and a site the public can reach.

Axle Smoke Test checks your key pages from your own server, right after the change, and tells you what broke and which plugin or theme broke it. Nothing leaves your site.

Part of Axle by AryanX, a family of plugins for running WordPress sites safely.

**When it runs:**

* After plugin, theme, core and translation updates, manual or automatic.
* After a plugin is installed or activated, and after a theme switch.
* After a deploy: every 5 minutes it compares the versions and file dates of every plugin and theme, plus every git checkout (`.git/HEAD`, the branch file a pull moves and `packed-refs`) and `composer.lock`. Code changed outside WordPress starts a run too.
* When you press Run now, from WP-CLI (`wp axle-smoke-test run`, which exits with 1 on red for deploy pipelines), or the REST API.
* A batch of updates makes one run, 60 seconds after the last change.

**What it checks, from the server:**

* Each key URL loads with the status you expect: the home page, the latest post and page, a category, search, a page that should be a 404, the feed, the REST API, the login page, the dashboard and the Plugins screen. With WooCommerce also the shop, a product in stock, cart, checkout and my account, each with rules for what it must show. Add your own URLs, up to 25.
* Fatal errors, through the same check WordPress uses for its own auto-update rollback, and core's "critical error" page.
* New PHP warnings and notices, with the plugin or theme that raised them.
* Blank pages, missing scripts and stylesheets, and visible text that changed past a threshold.
* Pages that load fine but are empty: each page learns what it is made of (header, menu, footer, forms, Add to cart buttons, counts of links and images). When a part goes missing, the page turns red and says what is gone: "The page no longer has a form. It had 1." Accept a finding on its own when the change was meant.
* Your own rules per page: text or a simple CSS selector that it must contain or must not contain.
* wp-admin screens as a signed-in admin, with a login that works once, for one screen, for 60 seconds.

**What it checks in your browser:**

When you have wp-admin open, the same pages load in a hidden frame. It records JavaScript errors (with the plugin whose script threw them), files and images that failed to load, and where the landmarks sit on the page. A run started by cron waits for the next admin page view, and says so.

**One page for every block, shortcode and template:**

Twelve key URLs miss the page that breaks. A gallery plugin update can break only the posts that have a gallery. So a background scan reads your published content in small batches and remembers the newest page for every block type, shortcode and template your site uses. After the key URLs, each run also opens those pages and blames what it finds the same way. The Runs screen says what is covered: "Checks 38 pages covering 61 block types, 7 shortcodes, 9 templates." Switch it off under Settings, or limit it with filters.

**Verdicts:**

* A finding that shows on many pages is one finding: "1 fatal error on 6 pages", with the pages folded under it.
* Red: an unexpected 4xx or 5xx, a fatal error, the critical error page, a blank page, a header, form or button that went missing, or a broken rule.
* Amber: new PHP warnings, new JavaScript errors, missing files, far fewer links, images or text, a landmark moved, or the text changed a lot.
* Green: the page looks like its baseline, the last green run. A redesign is not a failure: accept the run as the new baseline.

**Shops and multilingual sites:**

With WPML, Polylang or TranslatePress the home page of each language, and its shop pages, are offered as suggested pages with one click, never added by themselves. Pages are only loaded: nothing is submitted, added to a cart or ordered.

**Checks as a role:**

Some pages break for an editor or a customer and not for you. Switch on Check as a role, pick a role and the dashboard, profile and WooCommerce account pages are opened as a test user with that role. The user is made by the plugin, has no password and cannot sign in. It gets the same one-page, 60 second login as the wp-admin checks, and it is removed when you switch the feature off or uninstall the plugin. Pages are only viewed.

**Find the culprit:**

When a batch update turns a run red and no page names the plugin, "Find the culprit" rolls back half of the updated plugins, checks, and narrows it down to one. It uses the backups made before the update, zips the new files first, and always ends with every new version back. It assumes one plugin is to blame.

**What the site lost:**

Pages can all be green while an update removes a shortcode, a block, a REST route or a recurring cron event. Each run reads what is registered on the site, in a request the plugin makes to its own front page with a one-time token, and compares it with the last run that lost nothing. What disappeared is shown with the plugin or theme that registered it, and the run turns amber. Press "This was meant" when it was.

**Shop walk (WooCommerce):**

The run adds the cheapest in-stock product to a throwaway cart, works out the totals, lists the payment methods and builds the checkout fields. It stops before payment: no order is made, no payment method is called, and the cart and its session are deleted. A failed step turns the run amber.

**Rollback:**

Before each plugin or theme update, the current files are zipped (up to 100 MB each, 500 MB in all, the last 2 per item, for 14 days). A red run offers "Roll back Smoke Fixture to 1.1": it puts the old files back, clears OPcache and runs the check again. If a backup cannot be made (too big, too many files, too slow, no disk space), the update goes ahead and the run says so. Auto rollback is there too, off by default: it only acts when the errors are blamed on the updated item, and it checks the failing pages once more first. Database changes the new version made are not undone, and the run lists the version options that changed so you know. Core updates are never rolled back.

**The server too:**

Once a day it checks the server from inside a real web request: whether OPcache caches wp-content or skips it, whether the object cache keeps what it is given, PHP support and limits, autoloaded options, slow queries, cron and loopback. Each problem comes with the fix for your host and a support ticket to paste. Turn it off under Settings > Server checks and nothing of it runs.

**Which update made the site slower:**

Your key pages are timed every day and after each update. When one gets slower you read which update it was: "Home page server time went from 180 ms to 520 ms after Elementor 3.25 to 3.26 on Tuesday." If several updates came in, "Confirm it" loads the page once without one plugin to see if that plugin adds the time. Nothing is deactivated.

**What stops the page cache:**

The page cache test loads your key pages twice as a visitor who is not logged in, and names the cookie, header or plugin that makes them skip the cache.

**Compare two servers:**

Put the report of staging next to production and see what differs. Paths, hostnames, email addresses and IP addresses are taken out first.

**Alerts:**

Email, a webhook (generic JSON or Slack), an admin notice, and a Site Health test. The same broken page sends at most one alert an hour.

**Works with the other Axle plugins:**

* Activity Log with Undo logs runs and rollbacks.
* Update Rehearsal is suggested for the next update of what broke.
* Axle Read-Only Mode blocks rollbacks while plugins and themes are frozen. A "Content only" freeze leaves them open.
* Axle Staging Guard's password gate lets this plugin's own checks through.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= WP-CLI =

* `wp axle-smoke-test run [--urls=<keys>] [--reason=<text>] [--wait]` runs a check now and exits with 1 on red.
* `wp axle-smoke-test doctor check`, `fix <check-id>`, `history`, `slow-queries`, `timing run|list`, `updates`, `confirm <update-id>`, `page-cache`, `autoload off|on <option>`, `export`, `compare <file>` and `settings` for the server checks. `check` exits with 1 when a check is critical. `doctor on`, `off` and `migrate` switch them and copy the data of Axle Runtime Doctor, which has to be deactivated first (`wp plugin deactivate axle-runtime-doctor`).
* `wp axle-smoke-test list`, `show <id>`, `urls list|add|remove`, `rules list|set|clear`, `findings accept|restore`, `suggestions list|add`, `coverage status|rescan`, `role-checks status|on|off`, `baseline accept <run-id> [--url-key=<key>]`, `rollback <run-id> [--item=<plugin>]`, `backups list|purge` and `purge`.

= For developers =

Every default, limit, list and message has a filter, and every step fires an action: `axle_smoke_test_run_finished`, `axle_smoke_test_rolled_back`, `axle_smoke_test_verdict` and many more. The browser runner has `wp.hooks` filters and actions too. There are read-only abilities for agents (WordPress 6.9+) to read runs and results and a REST contract for an external worker, for real screenshots from your own machine or CI. The full list is in [the reference](https://github.com/aryanjasala/axle-smoke-test/blob/main/docs/REFERENCE.md).

= Why WordPress 6.6 =

6.6 added the rollback of failed automatic plugin updates, which uses the same fatal error check. From 6.6 the plugin works next to it instead of against it. The read-only abilities need 6.9 and are only added there.

== Privacy ==

Runs remember which administrator started them. Page contents are never stored: only a hash, a text fingerprint and a short outline of each page. Runs are deleted after 30 days (or 200 runs). Alert emails go to the addresses you set. The webhook URL and the basic-auth password are stored encrypted. The plugin adds text to Settings > Privacy and takes part in Export and Erase Personal Data. The server checks store counts, memory use and query shapes with every value taken out, never visitor data. Their alert addresses are part of Export and Erase Personal Data too.

== External services ==

None by default, apart from your own site. If you add a webhook URL in the settings, a red (or, if you ask, amber) run sends the site URL, the run's verdict, what changed and the broken pages to that URL. That is a service you choose and run; its terms and privacy policy apply.

The PHP patch-level check can compare your PHP version with the release list on php.net. It is **off by default**. When you turn it on in the settings, the plugin requests https://www.php.net/releases/index.php?json&version=<major> at most once a week, from the server, while the checks run. Nothing about your site is sent: the request only names the PHP major version, such as 8. php.net's terms: https://www.php.net/license/ and privacy policy: https://www.php.net/privacy.php.

Direct mode, for comparing two sites, makes one request when an administrator pastes a one-time code under Compare with another site and chooses "Fetch the report". The request goes to the site address inside the code, over https, and carries only the code's token. The other site answers with its server report, which has paths, hostnames, email addresses and IP addresses replaced. Nothing is sent without that action, and you can turn direct mode off with the axle_smoke_test_doctor_direct_enabled filter.

== Frequently Asked Questions ==

= Does it slow my site down? =

No. The page checks run in the background after a change, one request per key URL and a HEAD request per script and stylesheet on it. The server checks run once a day, and note cache hits and peak memory on 1 in 50 front-end requests. You can turn that sample off, or the server checks as a whole.

= My host blocks loopback requests. =

Then the server checks cannot run. The run fails with core's own loopback test result from Site Health, so you know why. Sites behind a server password prompt work: add the username and password in the settings. Staging Guard's gate lets the checks through by itself. If a check gets HTTP 401, the run says a password screen is the likely cause.

= A page says it is fine but a form is missing. Will it notice? =

Yes. Each page's parts are learned at baseline. When a header, footer, menu, form or Add to cart button disappears, the page turns red and the run says what is gone. If the change was meant, accept that one finding. You can also add rules per page, such as a must-contain selector.

= Does it check every page of my site? =

No. It checks your key URLs, plus one page for each block type, shortcode and template in use: the newest published one. That is usually a few dozen pages, inside a 90-second budget. Pages that do not fit are skipped, and the run says how many.

= Can I accept a broken page as the baseline? =

No. A page that failed on status or a fatal error never becomes the baseline. Other changes can be accepted, and you can undo that from the notice right after.

= Does it take screenshots? =

Not on the server: a server cannot render pages without a headless browser, and most hosts have none. The browser check measures the layout instead. For real screenshots, run the reference Playwright worker from the GitHub repo on your own machine or in CI; the plugin stores and shows what it uploads.

= What does a rollback not undo? =

Database changes. If the new version changed its tables or settings, the old version may not understand them. The run lists options like `woocommerce_db_version` that changed during the update, so you can decide.

= Will the hidden browser check click or buy anything? =

No. It only loads pages and reads them. It never submits forms or completes a checkout.

= Does checking as a role create a user? =

Yes, one test user for the role you pick, flagged as the plugin's. It has a random password nobody sees and cannot sign in, reset a password or get an application password. It is deleted when you switch the feature off, pick another role or uninstall the plugin. If a user with that name already exists and is not the plugin's, it is left alone.

= Which files does it write? =

Before each plugin or theme update it zips the current folder into `uploads/axle-smoke-test-<random>/backups/`, a folder with a random name that is closed to the web with deny rules. Worker screenshots go into the same folder. A rollback puts the old files back into the plugin or theme folder, the way core's updater does, through a temporary folder in `wp-content/upgrade`. If you press "Install the early collector" it also adds one small file, `mu-plugins/axle-smoke-test-early.php`, which you can remove from the same screen. "Confirm it", off by default, adds `mu-plugins/axle-smoke-test-doctor-confirm.php` while it is on. Uninstalling removes all of it.

= I use Axle Runtime Doctor. What now? =

Its checks are part of Smoke Test now. Open Tools > Smoke Test > Server and use the Deactivate link on the card, or deactivate Runtime Doctor on the Plugins screen. Smoke Test copies settings, history, timings and saved reports on the next page you open and says what it could not move. "Confirm it" starts switched off, so turn it on again if you use it.

= Does Confirm it deactivate a plugin? =

No. It loads one page, once, from the server, without one plugin, through a must-use file that reads a single-use token. The plugin stays active and every visitor gets it. The file is only written when you turn Confirm it on, and it is removed when you turn it off, turn the server checks off, deactivate Smoke Test or delete it.

= The checks say the site could not call itself. =

The loopback request goes to your home URL from the server. If the server cannot reach its own public address, point the probe somewhere it can with the axle_smoke_test_doctor_loopback_url filter, for example http://127.0.0.1.

= Is an exported report safe to send? =

It holds each check's verdict and a list of PHP, OPcache and WordPress settings. Paths, hostnames, email addresses and IP addresses are replaced, and check details and raw data are left out. Read the file before you send it: you know your own site best. The axle_smoke_test_doctor_export_replacements filter replaces other text, such as a private hostname.

= How does the page cache test know which plugin sets a cookie? =

Often it does not, and it says so. A call to nocache_headers() from a plugin or theme is seen for sure. A cookie, a session or DONOTCACHEPAGE is only placed in the WordPress hook where it appeared. If one plugin has code on that hook, the result says "probably" that plugin. If several do, it lists them as "one of these". A cookie name that matches a known plugin, such as WooCommerce, adds a note that the name points at it.

= Does it send anything to another site? =

No. See External services above.

= Does it work on multisite? =

Yes, per site. Network Admin > Settings > Smoke Test shows the latest verdict of every site. The server is shared by all sites, so its checks and settings are on that network screen, for network admins. Admins of a single site get no server screen.

== Screenshots ==

1. A red run after an update: the fatal error grouped across pages, the plugin that caused it, and the one-click rollback.
2. The latest run, what the coverage check covers, and every run before it.
3. Right after an update on the Plugins screen, the check runs and shows the verdict.
4. An amber run: a new JavaScript error, found by the check in your browser.
5. Settings: key URLs, what to check and how to be told.
6. Server: the checks, with OPcache skipping wp-content and the blacklist that causes it.
7. Which update made the site slower, named on the timeline.
8. The page cache test: the cookie that makes every page skip the cache, and the plugin behind it.

== Changelog ==

= 1.3.1 =
* Fix: keep a retest on one network site out of the shared server report

= 1.3.0 =
* New: check the server and find the update that made the site slower

= 1.2.2 =
* Fix: drop a deleted site's tables on multisite

= 1.2.1 =
* Fix: escape badges and times where they are printed
* Fix: print only JSON or YAML from run --format
* Fix: print run IDs for list --format=ids
* Fix: finish a rollback started from WP-Cron or the REST API
* Fix: stop widget changes raising a Dashboard text alarm

= 1.2.0 =
* Fix: check the nonce before the capability on every form
* Fix: keep backups in the uploads folder
* Fix: offer only read-only abilities
* New: check that a shop can still add to cart and reach checkout
* New: find which updated plugin broke the site
* New: see what an update removed from the site
* Fix: show the failed-run notice on plugin and update screens only
* Fix: explain the limit of the disk space check in Settings
* Fix: stop clearing the plugin cache on every deploy check
* Fix: store backups and thumbnails in a random folder name
* Fix: report a backup that was not made, with a file and time cap
* Fix: auto rollback needs a blamed update and a second look
* Fix: notice a plain git pull in the deploy check

= 1.1.0 =
* New: wrap long code values on small screens and prefix the UI asset handles

= 1.0.1 =
* Fix: accept one URL's baseline from WP-CLI with --url-key

= 1.0.0 =
* First release.
