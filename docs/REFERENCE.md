# Reference

## Runs

A run checks every key URL in up to three tiers, and says which tier found what.

| Tier | Where it runs | What it finds |
| --- | --- | --- |
| Server | A loopback request from the site to itself, from cron, WP-CLI, the REST API or the screen | Status and redirect, time, size, fatal errors (core's scrape check, as the auto-update rollback uses), PHP warnings and notices, core's critical error page, blank pages, missing same-origin scripts and stylesheets, landmark counts, a structure fingerprint of the page, a hash of the normalised HTML and a fingerprint of the visible text |
| Browser | A hidden same-origin frame in an admin's browser, on the Smoke Test screen, the update screens, or any admin page while a run waits | JavaScript errors, unhandled promise rejections, `console.error`, CSP violations, files and images that failed, and the position, size and visibility of the landmarks |
| Worker | Your own machine or CI, through the REST API (see below) | Whatever it uploads: the same fields as the browser tier, plus a PNG screenshot |

A run's life: **queued** (60 seconds after the last change, so a batch of updates makes one run), **running** (the server tier), **waiting_browser** (the next admin page view picks it up, with a notice), **done**, or **failed** (the site could not load itself; the run shows core's own loopback test result). A run that waits a day for a browser is closed with the server results.

The run names the change that started it: "WooCommerce 9.8.1 to 9.9.0", "Theme Twenty Twenty-Four to Twenty Twenty-Five", or the plugins whose version changed in a deploy.

### Run triggers

| Trigger | When |
| --- | --- |
| `update` | `upgrader_process_complete` for plugins, themes, core and translations, manual or automatic, and `automatic_updates_complete` |
| `install` | A plugin installed or activated (`activated_plugin`) |
| `theme` | `switch_theme` |
| `deploy` | The five-minute check: the version and main-file date of every plugin and theme, each git checkout (`.git/HEAD`, the branch file a `git pull` moves, and `packed-refs`) and `composer.lock` changed outside WordPress |
| `manual`, `cli`, `rest`, `schedule`, `rollback` | Run now, `wp axle-smoke-test run` or the REST API, the optional daily run, and the run after a rollback |

With `DISABLE_WP_CRON`, a queued run starts at the end of the request that caused it, after the response was sent (`fastcgi_finish_request` where PHP-FPM has it). While core's `.maintenance` file exists, a queued run waits.

### Key URLs

Picked from the site (each type can be switched off): the home page, the latest post, the latest page that is not the front page, the busiest category, a search, a page that does not exist (expects 404), the feed, the REST API index, the login page, the dashboard and the Plugins screen. With WooCommerce also the shop, a product that is in stock, the cart, checkout (expects 200 or 302 with an empty cart) and my account, each with rules for what it must render (the product an Add to cart control, the cart and checkout their block or shortcode output, not raw shortcode text). You add your own with expected statuses, up to 25 URLs in total.

wp-admin URLs open as a signed-in user: the admin who pressed Run now, or for cron and WP-CLI runs the cron user from the settings, when "wp-admin checks from cron" is on (off by default). Without a user they are checked as "sends a signed-out visitor to the login page".

### Structure and rules

At baseline each HTML page gets a fingerprint, read with PHP's DOMDocument (no extra dependency; without the dom extension the older tag counts are used): which of header, nav, main and footer it has, its title and h1, the forms and where each posts (search and login forms are told apart), Add to cart controls, the number of links in the menu, and bucketed counts of links, images and buttons and of the text size. Buckets keep small content changes from flapping the verdict.

Each run compares with the baseline. A landmark, a form, an Add to cart control or the menu that disappeared is **red**, in words: "The page no longer has a form. It had 1." A count or the text that fell by more than half is **amber**. Each finding has a signature and can be accepted on its own (button, WP-CLI or REST API): later runs stop reporting it for that URL until the URL gets a new baseline. Accepting the last open finding makes the page the new baseline, and Undo puts the old one back.

Per URL you can add rules, one per line, under Settings. A rule is plain text (matched in the visible text, ignoring case) or a simple CSS selector: it starts with `.`, `#` or `[`, is a tag name such as `form` or `footer`, or starts with `css:`. Selectors support tags, `#id`, `.class`, `[attr]`, `[attr=value]`, `[attr*=value]`, `[attr^=value]`, `[attr$=value]`, descendant and child combinators and comma lists. Start a rule with `text:` to force text, for example `text:[woocommerce_cart]`. A page that breaks a rule is red, from the first run. The browser tier also checks that each required selector is visible.

### Suggested pages

Shops and multilingual sites get a "Suggested pages" card on the Settings tab: the shop pages while the WooCommerce box is off, and with WPML, Polylang or TranslatePress the home page of each language (labelled with the language, checked for a header and a footer) and its shop, cart and checkout pages. One button adds them with their rules. Pages are only loaded: nothing is submitted, added to a cart or ordered.

### Checks as a role

Some pages break for editors or customers and not for admins. Switch on "Check as a role" on the Settings tab, pick a role (every role but administrator) and the pages: the dashboard, the profile and, with WooCommerce, My account. Each run then opens them as a test user with that role and judges them like any other key URL, against their own baseline. Pages are only viewed: nothing is submitted, and they are not part of the browser tier.

The test user belongs to the plugin and is never a real person's account. It has a random password nobody sees, and every password way in is refused for it (login, password reset, application passwords). The only way in is the same single-use login as the wp-admin checks: 60 seconds, one path, GET only. If a user with the test user's name exists and is not the plugin's, it is left alone and the check says so. Switching it on needs the permission to create users and to give the role. The user is removed when you switch the feature off, when you pick another role and when you uninstall the plugin.

A role that WooCommerce or another plugin keeps out of wp-admin turns the dashboard red with its redirect: that is what a customer would see. Untick the page if it is meant.

### Coverage

Key URLs miss the page that breaks. A gallery plugin update can break only the posts that have a gallery, and none of your key URLs has one. So after the key URLs, a run also opens the newest published page for every block type, shortcode and template the site uses, and blames what it finds the same way.

- **How the set is built.** A background scan reads published content in WP-Cron batches (100 posts, five seconds apart). It looks for block comments (`<!-- wp:gallery -->`), registered shortcode tags and the page template (a post type without one counts as its `single-<type>` template). For each, the newest published item wins. The set is found again when a picked post changes, is trashed or deleted, and once a day. The old set stays in use until a new scan finishes. A newly published post is added at once when it uses something newer.
- **What a run does.** Pages are checked in the order of how much they cover, up to 60, inside a 90-second budget that starts after the key URLs. Pages left over are skipped, and the run says how many. A run of chosen URLs (`--urls`) skips coverage. Coverage pages are checked on the server only, with the same baseline, verdict and blame as key URLs, under the key `cov-<post ID>`. Password-protected posts are never picked.
- **The card.** The Runs screen says "Checks 38 pages covering 61 block types, 7 shortcodes, 9 templates", when it last scanned, and has a button to scan again. The same line is on each run.
- **Switch it off** under Settings > Checks > Coverage check.

### Finding the culprit

A batch update turns the run red, no page shows a fatal error and twelve plugins were updated. On a red or amber run that updated at least two plugins or themes with a backup, "Find the culprit" narrows it down:

1. The current files of every updated item are zipped (so every step can be undone). If any of that fails, nothing is changed.
2. Every update is rolled back and the run is checked. If it is still red, these updates are not the cause and the search ends.
3. Half of the suspects are rolled back (the rest have their new version) and the run is checked. Green means the culprit is in that half, otherwise in the other. Repeat until one is left: twelve plugins take five checks.
4. Every new version is put back and the answer is written on the run: "The culprit is X". Roll it back with the normal button.

One step runs per WP-Cron event, or all at once with `wp axle-smoke-test culprit <run-id>`. The state is one option, a search that has not moved for 30 minutes is given up and undone, "Stop the search" (or `culprit abort`) puts the new versions back at once, and only one search runs at a time. Database changes the updates made are not undone or redone, as with any rollback. It assumes one culprit: with two the check stays red until both are rolled back, and the search ends with a wrong answer or "not these updates". The test runs are marked and send no alerts.

### What the site can do

Every page can be green while an update quietly removes a shortcode, a block, a REST route or a recurring cron event. Each run asks the site, in a clean front-end request, what is registered now: post types, taxonomies, blocks, shortcodes, REST routes and recurring cron hooks (one-off events are left out, they come and go). It compares that with the list from the last run that lost nothing.

- **What you see.** A card on the run, "What the site lost": "The pages load, but 3 things the site could do before are gone", by type, with the names and the plugin or theme whose code registered them (found from the file of the callback). The run turns amber, never red, and the blame counts toward the plugin, so the Roll back button is offered for it.
- **When it was meant.** "This was meant" takes the run's list as the new one. Until then the old list stays, so the same loss is reported again on the next run. A run that lost nothing replaces the list, so new things are learned silently.
- **Not compared:** a type that one of the two lists does not have, and the rewrite rule count. The first run only stores the list.
- **How the list is read.** The request carries a one-time token in an `X-Axle-Smoke-Capabilities` header (stored hashed for two minutes). Late in that request, after every plugin has loaded, the plugin answers with JSON instead of the page. Without a valid token nothing changes. A page cache or firewall that blocks the request makes the check say it was not compared.
- **Switch it off** under Settings > Checks > What the site can do.

### Shop walk

On a site with WooCommerce, the product page loads, the cart page loads and Add to cart is dead. Each run asks the site, in a clean front-end request, to buy the cheapest in-stock simple product that can be bought: add it to a throwaway cart, work out the totals, list the payment methods a visitor sees and build the checkout fields. It stops there. No order is made, no payment method is called, and the cart, its notices and its session are deleted before the request ends.

- **What you see.** A failed step turns the run amber (never red, so it never starts an automatic rollback) and the run shows "The shop walk broke" with each step and the shop's own error message.
- **What it is not.** It runs the shop's code on the server. It does not click through the pages with a browser or run the JavaScript cart fragments, and it does not use a real customer's cart. A product with options (variable, bundles) is not picked: the `axle_smoke_test_shop_product_args` filter changes the choice.
- **Switch it off** under Settings > Checks > Shop walk (shown when WooCommerce is active). It uses the same one-time token request as the check above, with an `X-Axle-Smoke-Shop` header.

### Verdicts

| Verdict | When |
| --- | --- |
| Red | A header, footer, menu, form or Add to cart control that was on the page at baseline is gone, a "must contain" or "must not contain" rule is broken, no response, an unexpected 4xx or 5xx, a fatal error, core's critical error page, a blank page (under 40 bytes of visible text by default), a broken feed or REST response |
| Amber | New PHP warnings or notices, new JavaScript errors, new missing files or images, a count of links, images or buttons or the text size fell by half, a required element is hidden in the browser, a landmark moved or resized past 40 px, more than 60% of the visible text changed, or an unexpected status under 400 |
| Green | None of the above, compared with the baseline |

"New" means not in the baseline: the last green result for that URL and tier. A green result becomes the baseline by itself. After an intended change, such as a redesign, accept a run (or one URL of it) as the new baseline. Numbers in error messages are ignored when comparing, so a warning on a different line is not new.

Errors are blamed on a plugin, must-use plugin or theme by file path (PHP) or script URL (JavaScript, missing files).

### Rollback

Before each plugin or theme update (`upgrader_pre_install`), the current folder is zipped into `uploads/axle-smoke-test-<random>/backups/`. The folder name has 32 random characters, kept in the `axle_smoke_test_store_key` option, so a server that ignores `.htaccess` does not serve a guessable URL. Backups made by older versions are still found in `wp-content/axle-smoke-test-<random>/` and `wp-content/axle-smoke-test/`. Folders over 100 MB or 5000 files are skipped, and so is a backup that takes over 20 seconds to zip (the update goes ahead, and the run says that no backup was made and why), as is any zip when the disk has less than twice its size plus 50 MB free, the last 2 backups per item are kept, for 14 days, and all backups together stay under 500 MB (the oldest go first). Site Health checks that the newest zip cannot be downloaded from the web. The folder gets an `index.php`, an `.htaccess` deny rule and a `web.config`. On nginx, add:

```nginx
location ~* ^/wp-content/(uploads/)?axle-smoke-test(-[A-Za-z0-9]+)?/ { deny all; }
```

A red or amber run with a backup of the version before its update offers "Roll back <item> to <version>". It unzips the backup to a temp folder in `wp-content/upgrade`, swaps the folders (the current one comes back if anything fails), clears OPcache for those files in the web server's PHP too (through a one-time loopback, since WP-CLI and cron have their own OPcache), and runs the check again as a `rollback` run.

A rollback puts files back, not the database. The run lists the options ending in `_version` or `_db_version` that changed during the update. Core is never rolled back. While Axle Read-Only Mode has the site's code frozen, rollbacks are refused. A "Content only" freeze leaves plugins and updates open, so rollbacks go on. The `axle_smoke_test_rollback_in_freeze` filter lets a freeze that waits for a green run allow them.

**Auto rollback** (off by default) rolls back after a red run only when the errors are blamed on the updated item. Before it acts, it checks the red pages once more after a short pause (5 seconds), so a slow first request after an update does not undo the update. If the pages are fine on the second look, nothing is rolled back and the run says so. An update that nothing blames is never rolled back by itself. It never rolls back the run after a rollback.

The free disk space check looks at the backups folder only. If the plugins folder or `wp-content/upgrade` sits on another disk or quota, an update can still run out of room.

### Accepting a baseline

"Accept" makes a page as it is in a run the baseline that later runs compare with. A page that failed on status, a fatal error, the critical error screen or no answer is never accepted: it shows "Failed, so it cannot be the baseline", and accepting a whole run leaves it out. Accepting can be undone right after, from the notice, and the old baseline and the findings accepted against it are back in force.

### Findings

A run groups the same finding across pages: "1 fatal error on 6 pages", with the pages folded under it. The results table then says "Same as the finding above" instead of repeating the message.

### On a gated copy

Loopback requests carry the signed Axle loopback header, so a site behind Staging Guard's password gate is still checked. If a check still gets HTTP 401, the run says the likely cause is a password screen, such as Staging Guard's gate or server Basic auth.

### Alerts

When a run is red (or amber, if you ask): an email (the addresses in the settings, or the site admin email), a webhook (generic JSON or a Slack message) and an admin notice that stays until it is dismissed or a green run follows. The same URL and verdict alert at most once an hour. Site Health gets a "Last smoke test" test.

## Server checks

The Server tab checks the server the site runs on, once a day and when you ask. It is on by default. Turn it off under Settings > Server checks, or with `wp axle-smoke-test doctor off`: then its schedule is gone and none of its code loads. The reports stay until you turn it on again or uninstall the plugin.

On multisite the server is shared by every site, so the checks and their settings are for network admins, under Network Admin > Settings > Smoke Test. A network admin who opens a site's Tools > Smoke Test > Server sees the checks about that site. Admins of a single site get no server screen.

### Coming from Axle Runtime Doctor

These checks were a plugin of their own, Axle Runtime Doctor. While it is active, Smoke Test does not run its copy and the Server tab says so, with a link to the Deactivate action of WordPress for that plugin, shown to people who may use it. Smoke Test never deactivates another plugin itself. Once the old plugin is deactivated, from that link, the Plugins screen or `wp plugin deactivate axle-runtime-doctor`, the data is copied by itself on the next admin request. The Server tab then shows one message with the result and anything that was left behind.

Copied: settings, snapshots, the last report, samples, page timings and updates, Confirm it results, saved reports of other sites, the last page cache test, and what each person dismissed. Existing data is never replaced. "Confirm it" comes in switched off, because it writes a must-use file. The old plugin's data stays until you delete that plugin.

`wp axle-smoke-test doctor migrate` copies again what is missing, and `--overwrite` replaces what is there. It does not deactivate the old plugin: run `wp plugin deactivate axle-runtime-doctor` first.

Hooks, commands and abilities have new names: `axle_runtime_doctor_*` is `axle_smoke_test_doctor_*`, `wp axle-runtime-doctor` is `wp axle-smoke-test doctor`, and `axle-runtime-doctor/get-report` is `axle-smoke-test/doctor-get-report`. The old hook names are not called any more, so update code that uses them. Two still count, so that nobody gains access by the move: `axle_runtime_doctor_capability` and `axle_runtime_doctor_confirm_capability`. They are deprecated.

On multisite the screen, the REST routes and the abilities now ask for `manage_network_options` too, because they return the report of the shared server. In the old plugin any site admin could call them.

Three more hooks belong to the switch:

| Hook | Type | What |
| --- | --- | --- |
| `axle_smoke_test_doctor_enabled` | filter | `( bool $on )`. Whether the server checks run on this site |
| `axle_smoke_test_doctor_switched` | action | `( bool $on )`. After they were turned on or off |
| `axle_smoke_test_doctor_imported` | action | `( string[] $copied )`. After data of Axle Runtime Doctor was copied |

### Running the checks

Every check runs inside a web request, because WP-CLI runs a different PHP from the one visitors get (OPcache is usually off on the command line, and the ini values differ).

- **The screen** calls `POST /axle-smoke-test/v1/doctor/run`, which runs the checks in that request.
- **WP-CLI, the daily run from a system cron, and abilities called from WP-CLI** issue a single-use token (stored hashed, valid 60 seconds) and call `POST /axle-smoke-test/v1/doctor/probe` on the site itself. The probe runs the checks and returns the report. When the site cannot reach itself, WP-CLI says so, runs what it can in its own PHP, and marks the checks that need the web server.
- **The object cache roundtrip** writes a random key in one request and reads it in a second probe request.
- **OPcache coverage** asks `opcache_is_script_cached()` about files every request includes: `wp-includes/plugin.php`, this plugin's main file, the theme's `functions.php` and the first must-use plugin. Core cached and wp-content not cached in two requests in a row is critical. Files changed in the last few seconds are left out, as OPcache does not cache those yet. When `opcache.restrict_api` hides OPcache from the site, the result is inferred from timing and labelled so.
- **The page cache test** asks the home page, the latest post and a page twice with no cookies, through the public address first, so a CDN in front of the site is part of the test. It falls back to the loopback address and says so. See the section below.
- **Slow queries** load the key pages (home, latest post, latest page, biggest category, a search) with `SAVEQUERIES` on for that request only, and group the queries by shape with every literal taken out.

Loopback requests go to the home URL. Servers that cannot reach their own public address can point them elsewhere with `axle_smoke_test_doctor_loopback_url`.

### Comparing two sites

**Compare with another site**, on the Server tab, puts two runtime reports side by side. Use it when staging is fast, production is slow and the host says both are the same plan.

1. Run the checks on both sites.
2. On the other site, open Compare and choose **Download the report** (or run `wp axle-smoke-test doctor export`).
3. Here, under **Add another site's report**, choose the file or paste its text, name it and import it. Or, if the other site runs this plugin too, make a **one-time code** there and paste it under **Fetch a report with a code**.
4. Pick two reports and choose **Compare reports**.

The comparison lists differences first: a check with another verdict on each site, or a setting that differs, with a sentence on what it means. Example: "OPcache holds 2,000 files on Staging and 10,000 on Production: Staging runs out of slots first and recompiles PHP it could have kept." Checks with the same verdict but other numbers, and everything identical, are folded away below.

What an export holds: each check's id, label, status, summary, value and expected value, and these settings read in the web request: PHP version and how PHP runs, `memory_limit`, `max_execution_time`, `max_input_vars`, upload and post size, `display_errors`, the realpath cache, the OPcache settings (`enable`, `memory_consumption`, `interned_strings_buffer`, `max_accelerated_files`, `validate_timestamps`, `revalidate_freq`, `save_comments`, `jit`, `jit_buffer_size`, `file_cache_only`), the web server name, the WordPress version, multisite, whether a persistent object cache is in use, `WP_DEBUG`, `DISABLE_WP_CRON`, the memory constants, the number of active plugins and the database server version. Check details and raw data are left out. Paths become `{abspath}`, `{content}`, `{plugins}` or `{path}/<file name>`, the site's hostnames become `{site}`, and email addresses and IP addresses become `{email}` and `{ip}`.

An import is read as data only. The text is cut off above 256 KB before it is decoded, decoded with a depth limit, never unserialized or run, and rebuilt from the fields this plugin knows: ids, statuses and groups are checked against lists, every string is stripped of markup and cut to length, and unknown fields are dropped. Up to 10 reports are kept (filterable), named and dated, and each can be removed. A removed report can be put back for 15 minutes.

**One-time codes.** Site A makes a code, site B pastes it. The code holds A's address and a random token, plus a checksum that catches typos and cut-off pastes. A keeps only a hash of the token, accepts it once, and stops accepting it after 10 minutes (filterable). B calls `GET /wp-json/axle-smoke-test/v1/doctor/share` over https with the token in the `X-Axle-Smoke-Test-Doctor-Probe` header, through the safe HTTP functions, so private and local addresses are refused. Turn it off with the `axle_smoke_test_doctor_direct_enabled` filter.

### Page cache blockers

The Page cache tab, `wp axle-smoke-test doctor page-cache` and the `page_cache` check all run one test.

1. Each key page (home, latest post, a page; filterable) is requested twice in a row, as a visitor: no cookies, no cache-busting header. The second answer says whether a cache holds the page.
2. The headers are read for a hit or a miss. Known are `CF-Cache-Status`, `X-Cache`, `X-Cache-Status`, `X-Proxy-Cache`, `X-Kinsta-Cache`, `X-LiteSpeed-Cache`, `X-Hcdn-Cache-Status`, `X-Ac`, `CDN-Cache`, `X-Varnish`, `X-Cache-Group`, `X-FastCGI-Cache`, `X-Rocket-Nginx-Serving-Time` and `Age`. A chain such as `MISS, HIT` is read from its last entry. The list is filterable.
3. Each page is checked for what stops a cache: a `Set-Cookie` on a page for a visitor who is not logged in (cookie names only, never values), `PHPSESSID` or the headers of `session_start()`, `Cache-Control` with `no-store`, `private`, `no-cache` or `max-age=0`, `Vary: Cookie` or `Vary: *`, and an `Expires` date in the past.
4. A page that no cache answered is requested once more, with a single-use token and a new query string, and traces itself. The tracer takes a snapshot of the response (cookies, cache headers, `DONOTCACHEPAGE`, a started session) around nine WordPress hooks. PHP has no hook for `setcookie()`, `header()` or `define()`, so a change is blamed on the window it appeared in:
   - A call to `nocache_headers()` is seen directly (WordPress filters it, so the caller is in the backtrace). The plugin or theme is named for sure.
   - A cookie, header, session or `DONOTCACHEPAGE` that appeared during a hook is blamed on the plugins and themes that have callbacks on that hook. With one candidate the result says "probably", with several "one of these", and with none it says it cannot name a plugin.
   - A change that appeared while the plugin files loaded, or between two hooks, cannot be traced, and the result says so.
   - A cookie name that matches a known plugin (WooCommerce, WPML and a few more, filterable) adds "the name points at", marked as coming from the name.
5. `DONOTCACHEPAGE` sends no header, so only the trace finds it. Cache plugins such as WP Super Cache, W3 Total Cache and WP Rocket skip a page that defines it.

The result is critical when a cache is in place and every page skips it, recommended when some pages skip it, when a cache did not answer the second request, or when pages carry cookies or headers that would stop a cache that was not detected (marked inferred), and good when a cache answered every page. A cache that answered despite a cookie is good, and the cookie is listed as not stopping it here. The tracing request is skipped for a page that was a hit. The tracer runs only on a request that carries a valid token, and costs nothing on any other request.

Up to 6 pages and 2 traces are requested (so at most 14 requests), each with a 10 second timeout, and the test stops starting new pages after 20 seconds, so it fits in one web request. The last test is stored in `axle_smoke_test_doctor_page_cache` and read by Site Health, so Site Health never sends a request itself. The daily run and any full run refresh it and keep its status in the history.

### Which update made the site slower

The Server tab, under **Compare with another day**, shows it.

- **What is timed.** The home page, the latest post and the latest page (three by default, `axle_smoke_test_doctor_timing_page_count`). Each page is loaded from the server as a visitor would load it, with no cookies, a unique query string, `Cache-Control: no-cache` and `DONOTCACHEPAGE` defined for that request. One warm-up request is thrown away, then five are timed, and the **median of the server time** is kept (the time PHP took, not the loopback). A page a cache still answered is marked, and never counted as a slowdown.
- **When.** Once a day with the daily run, and about 45 seconds after each update (`upgrader_process_complete`), after a deploy Smoke Test noticed (`axle_smoke_test_deploy_detected`), and after Smoke Test finishes a run (`axle_smoke_test_run_finished`, only its last result, `final` true). Smoke Test runs less than five minutes apart do not start another timing.
- **The match.** Updates are logged with the version before and after. A page that got slower by at least 100 ms and 30 percent since the last timing is matched to every update logged in between, and the email subject names it. With more than one update, **Confirm it** per update shows which one adds the time.
- **Confirm it.** Loads the page twice from the server, back to back: once as usual, once without the plugin. The second request carries a single-use token, which a must-use file reads to leave that one plugin out. The verdict is `confirmed` (the plugin explains at least half of the slowdown), `partly`, `not` or `inconclusive` (the plugin was not left out, or the page fails without it). Nothing is deactivated.

#### The must-use file

It is written only when you turn **Confirm it** on in the settings (or run `wp axle-smoke-test doctor settings --confirm=on`), and removed when you turn it off, when the plugin is deactivated (the setting goes off too) and when it is deleted. It is called `axle-smoke-test-doctor-confirm.php` in the must-use plugins folder, and the plugin never overwrites a file of that name that is not its own.

It does nothing unless the request is a GET on the front end and carries a 40 character token in the `X-Axle-Smoke-Test-Doctor-Probe` header that matches a row this plugin wrote less than 60 seconds ago. The row is deleted as the request starts, so a token works once. No token, a wrong token, a used or expired token, a row that cannot be read: every plugin loads. It never leaves out Smoke Test itself. Visitors cannot get a token: only an administrator's action, WP-CLI or an ability makes one, and only for one request.

### Settings to apply

For a check that a PHP setting fixes (OPcache enable, memory, strings and file slots, `memory_limit`, `max_execution_time`, `max_input_vars`, `post_max_size`, `display_errors`), the fix card shows the setting now, the new value and the value to roll back to, and one snippet per place that can hold it: the PHP configuration, `.user.ini`, `.htaccess` (Apache module only) and Nginx `fastcgi_param`. A setting PHP only reads from its configuration is left out of the places that cannot hold it. Hosts that do not allow changes (WP Engine, Pressable, WordPress.com, VIP, Pantheon, Flywheel) get the words for support instead, and panel hosts (cPanel, Plesk, Hostinger, SiteGround, Cloudways, Kinsta) name the panel page. **Test again after you applied it** runs the check again and each row says whether the value changed. The per-host data is in `data/doctor/snippets.json`.

### Changes on the timeline

The timeline holds more than updates. Each time the checks or the timing run in a web request, the plugin compares PHP, the web server, the object cache drop-in and the OPcache start time with the last look, and logs a difference as an entry: "PHP changed from 8.2.1 to 8.3.0", "OPcache restarted". The first look only sets the baseline, and one marker is logged at most once an hour, so a server that flaps does not fill the log. They count as changes for the "after ..." text of a slowdown, and the slowdown email adds one careful sentence on the likely cause: a change that touches every request is named first, a single update is named when it is alone, and the email says plainly that timing cannot prove a cause. The regression email lists the changes logged since the last run.

### Cron lag

WP-Cron runs when a visitor loads a page, so a quiet site runs events late and a blocked loopback runs none. On every WP-Cron request the plugin compares the events that were already due with the time now, and adds the lag to an hour bucket in one option. Nothing is written on front-end requests, and a cron run with nothing due writes at most every 15 minutes. There is no table.

The **Cron lag** check reads the last 24 hours: "WP-Cron ran events 14 minutes late on average; 3 events waited over 60 minutes", with the hooks that waited longest. It is critical when events are due and cron has not been seen for an hour. `wp axle-smoke-test doctor cron-lag` prints the same for any number of hours.

### Checks

| ID | Group | Critical when | Recommended when |
| --- | --- | --- | --- |
| `opcache_enabled` | OPcache | | OPcache is off (WordPress before 7.0 only; 7.0 has its own test) |
| `opcache_coverage` | OPcache | core cached, wp-content not, twice | once, or nothing cached; inferred slow plugin load |
| `opcache_memory` | OPcache | | used memory over 90% |
| `opcache_strings` | OPcache | | interned strings buffer over 95% |
| `opcache_keys` | OPcache | | fewer slots than PHP files, or slots over 90% |
| `opcache_restarts` | OPcache | cache full | out-of-memory or hash restarts |
| `opcache_hit_rate` | OPcache | | under 95% after 1,000 requests |
| `opcache_revalidate` | OPcache | | `validate_timestamps` off |
| `opcache_jit` | OPcache | | (info) |
| `object_cache_dropin` | Object cache | | drop-in present but unused, or Redis `noeviction` |
| `object_cache_roundtrip` | Object cache | a value written in one request is gone in the next | |
| `object_cache_hit_rate` | Object cache | | under 80% over 10+ samples |
| `php_branch` | PHP | no security support | security support ends within 6 months |
| `php_patch` | PHP | a newer security release exists | a newer patch exists (only when the php.net check is on) |
| `php_memory` | PHP | | peak over 80% of `memory_limit`, limit under 128M, or `WP_MAX_MEMORY_LIMIT` under `WP_MEMORY_LIMIT` |
| `php_execution_time` | PHP | | under 30 seconds |
| `php_input_vars` | PHP | | the biggest menu (12 fields per item) or settings form does not fit |
| `php_uploads` | PHP | | `post_max_size` under `upload_max_filesize` |
| `php_display_errors` | PHP | | on in production |
| `php_realpath` | PHP | | over 90% full |
| `db_autoload` | Database | | a single option over 100 KB, autoloaded transients, options of inactive plugins |
| `db_slow_queries` | Database | | a query over 50 ms on a key page |
| `db_myisam` | Database | | MyISAM tables |
| `db_tables` | Database | | (info: the 10 largest tables) |
| `db_primary_keys` | Database | | tables without a primary key |
| `db_version` | Database | end of life passed | end of life within 6 months |
| `cron_mode` | Cron and loopback | `DISABLE_WP_CRON` and the oldest due event over 15 minutes late | events late with WP-Cron |
| `cron_events` | Cron and loopback | | duplicate events (info: events nothing handles) |
| `cron_lag` | Cron and loopback | events due and cron not seen for an hour | events waited over an hour, or 15 minutes on average |
| `loopback` | Cron and loopback | a firewall challenge | through a CDN or firewall, or over 1,000 ms |
| `page_cache` | Page cache | a cache is in place and every page skips it | some pages skip it, a cache did not answer the second request, or cookies and headers would stop a cache that was not detected (inferred) |
| `fs_config` | Filesystem | | `wp-config.php` readable by everyone |
| `fs_uploads_php` | Filesystem | PHP files in uploads | |
| `fs_ownership` | Filesystem | | PHP is not the file owner, or `FS_METHOD` is not `direct` |
| `fs_content_writable` | Filesystem | | wp-content not writable |
| `fs_disk` | Filesystem | under 10% of the threshold | under 1 GB free |

Every threshold can be changed on the Settings tab or with `axle_smoke_test_doctor_thresholds`. The PHP and database support dates ship in `data/doctor/php-versions.json` and `data/doctor/db-versions.json`, refreshed each release. The fixes per host live in `data/doctor/fixes.json`.

### Server check hooks

#### Filters

| Hook | Use |
| --- | --- |
| `axle_smoke_test_doctor_capability` | `( string $capability )`. Who may open the screen, call the REST routes and run the abilities. Default `manage_options` |
| `axle_smoke_test_doctor_checks` | `( array $checks )`. Check ID => object implementing `AryanX\Axle\SmokeTest\Doctor\Checks\Check`. Add, remove or replace checks |
| `axle_smoke_test_doctor_check_result` | `( array $result, string $id, Context $context )`. One result before it is stored and shown |
| `axle_smoke_test_doctor_host` | `( array $host )`. The host after detection and the override: `id`, `label`, `type`, `server`, `evidence`, `overridden`, `detected` |
| `axle_smoke_test_doctor_hosts` | `( array $detectors )`. Host detectors, tried in order: `label`, `type`, and any of `constants`, `env`, `paths`, `software`, `files` |
| `axle_smoke_test_doctor_fixes` | `( array $fixes )`. Check ID => `ask`, and host ID => `setting`, `where`, `steps`. `generic` is the fallback |
| `axle_smoke_test_doctor_support_ticket_text` | `( string $text, array $result, array $host )`. The support ticket |
| `axle_smoke_test_doctor_php_versions` | `( array $table )`. PHP branch support dates |
| `axle_smoke_test_doctor_db_versions` | `( array $table )`. MySQL and MariaDB end-of-life dates |
| `axle_smoke_test_doctor_php_patch_check` | `( bool $on )`. Whether to ask php.net for the latest releases. Default off |
| `axle_smoke_test_doctor_thresholds` | `( array $thresholds )`. `opcache_memory_pct`, `opcache_strings_pct`, `opcache_keys_pct`, `opcache_hit_rate`, `object_hit_rate`, `autoload_single_kb`, `cron_late_minutes`, `loopback_ms`, `disk_free_mb`, `eol_warning_days`, `bootstrap_ms` |
| `axle_smoke_test_doctor_sample_rate` | `( int $rate )`. Sample 1 in N front-end requests. 0 turns sampling off. Default 50 |
| `axle_smoke_test_doctor_samples_max` | `( int $max )`. Samples kept. Default 500 |
| `axle_smoke_test_doctor_page_cache_enabled` | `( bool $enabled )`. Whether the page cache test runs. Default true |
| `axle_smoke_test_doctor_page_cache_urls` | `( string[] $urls )`. Pages the page cache test loads: home, the latest post, a page. Only this site's addresses, at most 6 |
| `axle_smoke_test_doctor_page_cache_headers` | `( array $headers )`. Lowercase header name => who sets it. The headers that say a cache answered |
| `axle_smoke_test_doctor_page_cache_cookie_hints` | `( array $hints )`. Regular expression => what sets it. Cookie names that point at a plugin |
| `axle_smoke_test_doctor_page_cache_timeout` | `( int $seconds )`. Each request of the test. Default 10. 3 to 30 |
| `axle_smoke_test_doctor_page_cache_budget` | `( int $seconds )`. How long the whole test runs before it skips the pages it has not started. Default 20. 5 to 120 |
| `axle_smoke_test_doctor_page_cache_trace_max` | `( int $max )`. Pages that get a tracing request. Default 2. 0 to 5. 0 turns tracing off |
| `axle_smoke_test_doctor_page_cache_public` | `( bool $public )`. Try the public address first, which tests a CDN in front of the site. Default true |
| `axle_smoke_test_doctor_probe_urls` | `( string[] $urls )`. Pages the slow query check loads. At most 10 |
| `axle_smoke_test_doctor_slow_query_threshold_ms` | `( float $ms )`. A query this slow counts as slow. Default 50 |
| `axle_smoke_test_doctor_snapshots_to_keep` | `( int $keep )`. Default 30 |
| `axle_smoke_test_doctor_alert_recipients` | `( string[] $emails )`. Default: the saved list, then on a single site the addresses under Pages and alerts, then the admin email. Empty for no email |
| `axle_smoke_test_doctor_alert_message` | `( array $email, array $regressions, array $report )`. `subject` and `message` of the regression email |
| `axle_smoke_test_doctor_site_health_tests` | `( string[] $ids )`. Checks added to Site Health as `axle_smoke_test_doctor_<id>` |
| `axle_smoke_test_doctor_coverage_files` | `( array $files )`. `core` and `content` files the OPcache coverage check asks about. Each must be included on every request |
| `axle_smoke_test_doctor_loopback_url` | `( string $url )`. Where loopback requests go. Default: the home URL |
| `axle_smoke_test_doctor_option_owner` | `( array $owner, string $name )`. The owner of an autoloaded option: `label`, `status` (`core`, `active`, `inactive`, `theme`, `unknown`) |
| `axle_smoke_test_doctor_autoload_top` | `( int $count )`. How many of the biggest autoloaded options are listed. Default 20 |
| `axle_smoke_test_doctor_scan_limit` | `( int $limit )`. Files the PHP-in-uploads scan looks at. Default 20,000 |
| `axle_smoke_test_doctor_environment` | `( array $settings )`. The settings a report carries for comparing: key => `label`, `group`, `value`. Keep them free of secrets, paths and hostnames |
| `axle_smoke_test_doctor_export_report` | `( array $document, array $report )`. The portable report before it is exported |
| `axle_smoke_test_doctor_export_replacements` | `( array $pairs )`. Text to find => what replaces it in an export, such as a private hostname |
| `axle_smoke_test_doctor_import_max_bytes` | `( int $bytes )`. Largest report that can be imported. Default 262,144. 10 KB to 2 MB |
| `axle_smoke_test_doctor_import_limit` | `( int $limit )`. Imported reports kept. Default 10. 1 to 50 |
| `axle_smoke_test_doctor_compare_meaning` | `( string $text, array $row )`. The sentence that says what a difference means. `$row` has `type`, `key`, `group`, `label`, `a`, `b`, `state` |
| `axle_smoke_test_doctor_compare_ignored_settings` | `( string[] $keys )`. Settings left out of a comparison. Default none |
| `axle_smoke_test_doctor_direct_enabled` | `( bool $enabled )`. Make, take and answer one-time codes. Default true |
| `axle_smoke_test_doctor_direct_code_ttl` | `( int $seconds )`. How long a code works. Default 600. 60 to 3,600 |
| `axle_smoke_test_doctor_direct_allow_http` | `( bool $allow, string $origin )`. Let a code point at plain http. Default false |
| `axle_smoke_test_doctor_direct_request_url` | `( string $url, string $origin )`. The address direct mode calls, for sites that reach each other another way |
| `axle_smoke_test_doctor_direct_timeout` | `( int $seconds )`. How long to wait for the other site. Default 30. 5 to 120 |
| `axle_smoke_test_doctor_autoload_protected` | `( bool $protected, string $name )`. Options Smoke Test will not turn autoload off for. Default true for the options WordPress creates |
| `axle_smoke_test_doctor_timing_enabled` | `( bool $on )`. Whether pages are timed daily and after updates. Default the setting, on |
| `axle_smoke_test_doctor_slow_query_budget` | `( int $seconds )`. Seconds the slow query check may spend loading key pages. Default 60, or half of `max_execution_time` when lower. Pages left over are listed as skipped |
| `axle_smoke_test_doctor_notice_screens` | `( string[] $screens )`. Screen IDs that show the regression notice. Default: the Smoke Test screen only |
| `axle_smoke_test_doctor_timing_urls` | `( string[] $urls )`. The pages that are timed. Only pages of this site are used |
| `axle_smoke_test_doctor_timing_page_count` | `( int $count )`. How many pages. Default 3, 1 to 6 |
| `axle_smoke_test_doctor_timing_samples` | `( int $samples )`. Timed requests per page after the warm-up. Default 5, 1 to 11 |
| `axle_smoke_test_doctor_timing_delay` | `( int $seconds, string $source )`. Wait after an update before timing. Default 45 |
| `axle_smoke_test_doctor_timing_min_gap` | `( int $seconds )`. Least time between two timings started by Smoke Test. Default 300 |
| `axle_smoke_test_doctor_timings_to_keep` | `( int $keep )`. Timing runs kept. Default 60 |
| `axle_smoke_test_doctor_snippet_directives` | `( array $directives, string $check, array $result )`. The PHP settings suggested for a check: setting => value |
| `axle_smoke_test_doctor_snippet_plan` | `( array $plan, array $result, array $host )`. The structured fix: `policy` (`files`, `panel`, `support`), `directives`, `targets`, `note`, `panel`, `restart` |
| `axle_smoke_test_doctor_markers` | `( array $markers )`. What is remembered about the server between runs to log a change: `php`, `server`, `object_cache`, `opcache`. Remove a key to stop watching it |
| `axle_smoke_test_doctor_likely_cause` | `( string $text, array $window )`. The careful sentence that names the likely cause of a slowdown in the email |
| `axle_smoke_test_doctor_updates_to_keep` | `( int $keep )`. Updates kept in the log. Default 100 |
| `axle_smoke_test_doctor_update_event` | `( array $event )`. An update before it is logged. Return an empty value to leave it out |
| `axle_smoke_test_doctor_cron_lag_threshold` | `( int $seconds )`. How long an event may wait before the lag report counts it as late. Default 3600, 60 to 86400 |
| `axle_smoke_test_doctor_cron_lag_hours_to_keep` | `( int $hours )`. Hours of cron lag kept. Default 168, 24 to 720 |
| `axle_smoke_test_doctor_cron_lag_hooks_per_hour` | `( int $count )`. Hooks named per hour of cron lag. Default 10, 3 to 50 |
| `axle_smoke_test_doctor_slowdown_message` | `( array $email, array $slowdowns, array $run )`. The email sent when a page got slower |
| `axle_smoke_test_doctor_confirm_capability` | `( string $capability )`. On top of the screen's capability. Default `activate_plugins` |
| `axle_smoke_test_doctor_confirm_blocked` | `( string[] $files )`. Plugin files that can never be left out |
| `axle_smoke_test_doctor_confirm_limits` | `( array $limits )`. `confirm` (share of the slowdown the plugin must explain, 0.5), `clear` (0.2) and `min_ms` (30) |

#### Actions

| Hook | Use |
| --- | --- |
| `axle_smoke_test_doctor_checks_started` | `( string[] $ids, string $source )`. Before the checks run. `$source` is `screen`, `cli`, `cron`, `ability` or `site-health` |
| `axle_smoke_test_doctor_check_finished` | `( array $result )`. After each check |
| `axle_smoke_test_doctor_checks_finished` | `( array $report )`. After the run |
| `axle_smoke_test_doctor_regression_detected` | `( string $id, string $before, string $after, array $result )`. A check got worse since the last snapshot |
| `axle_smoke_test_doctor_alert_sent` | `( string[] $recipients, array $regressions, bool $sent )`. After the regression email |
| `axle_smoke_test_doctor_autoload_changed` | `( string[] $options, array $before, array $after )`. Autoload was turned off; before and after are option => autoload value, for undo |
| `axle_smoke_test_doctor_autoload_restored` | `( string[] $options, array $before, array $after )`. Autoload was turned back on (Undo) |
| `axle_smoke_test_doctor_report_exported` | `( array $document, string $via )`. A report was exported. `$via` is `download`, `cli`, `ability` or `direct` |
| `axle_smoke_test_doctor_report_imported` | `( string $id, array $item )`. A report from another site was kept. `$item` has `id`, `name`, `added`, `source`, `report` |
| `axle_smoke_test_doctor_report_removed` | `( string $id, array $item )`. A kept report was removed |
| `axle_smoke_test_doctor_report_restored` | `( string $id, array $item )`. A removed report was put back |
| `axle_smoke_test_doctor_direct_code_created` | `( int $expires )`. A one-time code was made |
| `axle_smoke_test_doctor_direct_fetched` | `( string $origin, array $document )`. A report was fetched from another site |
| `axle_smoke_test_doctor_direct_fetch_failed` | `( WP_Error $error, string $origin )`. Direct mode could not fetch a report |
| `axle_smoke_test_doctor_page_cache_started` | `( string[] $urls )`. Before the page cache test loads the pages |
| `axle_smoke_test_doctor_page_cache_finished` | `( array $scan )`. After the test: `time` and `pages` (`url`, `status`, `via`, `answered`, `by`, `signals`, `blockers`, `cookies`, `trace`, `error`) |
| `axle_smoke_test_doctor_probe_failed` | `( WP_Error $error, string $mode, string $url )`. A loopback probe failed |
| `axle_smoke_test_doctor_settings_saved` | `( array $settings )`. After the settings are saved |
| `axle_smoke_test_doctor_timing_queued` | `( string $source, int $delay )`. A timing run was queued after an update, a deploy or Smoke Test |
| `axle_smoke_test_doctor_timing_started` | `( string $source )`. Before the pages are timed |
| `axle_smoke_test_doctor_timing_finished` | `( array $run )`. After the run is stored |
| `axle_smoke_test_doctor_slowdown_detected` | `( array $row, array $run )`. A page got slower. `$row` has `label`, `before`, `after`, `delta`, `percent`, `updates` and `summary` |
| `axle_smoke_test_doctor_slowdown_alert_sent` | `( string[] $recipients, array $slowdowns, bool $sent )`. After the slowdown email |
| `axle_smoke_test_doctor_check_retested` | `( string $id )`. A check was run again by hand with Test again |
| `axle_smoke_test_doctor_update_recorded` | `( array $event )`. An update was logged |
| `axle_smoke_test_doctor_confirm_started` | `( array $event, string $url )`. Before a page is loaded without a plugin |
| `axle_smoke_test_doctor_cron_lag_recorded` | `( int $hour, array $bucket )`. The lag of a WP-Cron run was added to its hour. `$bucket` has `runs`, `events`, `sum`, `max`, `late` and `hooks` |
| `axle_smoke_test_doctor_confirmed` | `( array $result, array $event )`. After it, with the two times and the verdict |
| `axle_smoke_test_doctor_confirm_loader_installed` | `( string $path )`. The must-use file was written |
| `axle_smoke_test_doctor_confirm_loader_removed` | `(  )`. The must-use file was removed |

#### JavaScript hooks

The screen's script reads these through `wp.hooks` on each use, so scripts loaded later can add them.

| Hook | Type | Use |
| --- | --- | --- |
| `axleSmokeTest.doctor.ticketText` | filter | `( text, checkId, hostId )`. The support ticket "Copy support ticket" puts on the clipboard. It does not run for the report text or code under Compare |
| `axleSmokeTest.doctor.checksFinished` | action | `( report )`. The checks ran from the screen, before the page reloads |
| `axleSmokeTest.doctor.pageCacheStarted` | action | `( text )`. The page cache test was started from the Page cache tab. The page reloads when it is done. `text` is what the screen tells assistive technology |

#### Examples

```php
// Our servers cannot reach their public address: send loopback requests to localhost.
add_filter( 'axle_smoke_test_doctor_loopback_url', function () {
	return 'http://127.0.0.1';
} );

// Post regressions to a Slack channel as well as email.
add_action( 'axle_smoke_test_doctor_regression_detected', function ( $id, $before, $after, $result ) {
	wp_remote_post( MY_SLACK_WEBHOOK, array( 'body' => wp_json_encode( array( 'text' => sprintf( '%s: %s', home_url(), $result['summary'] ) ) ) ) );
}, 10, 4 );

// Our own host: detect it and give our own fix for OPcache coverage.
add_filter( 'axle_smoke_test_doctor_hosts', function ( $detectors ) {
	return array( 'acme' => array( 'label' => 'Acme Cloud', 'type' => 'managed', 'constants' => array( 'ACME_SITE_ID' ) ) ) + $detectors;
} );
add_filter( 'axle_smoke_test_doctor_fixes', function ( $fixes ) {
	$fixes['opcache_coverage']['acme'] = array( 'setting' => 'OPcache scope', 'where' => 'Acme panel > PHP', 'steps' => array( 'Set OPcache scope to "whole site".' ) );
	return $fixes;
} );
```

### Server check abilities

On WordPress 6.9 and later, Smoke Test registers [abilities](https://developer.wordpress.org/apis/abilities/), which AI agents find and run through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is marked public, which the MCP adapter needs before it lists an ability, and needs the plugin's capability.

| Ability | Does |
| --- | --- |
| `axle-smoke-test/doctor-run-checks` | Read-only. Runs the checks (`checks`, `group` to narrow them) and returns each result. Nothing is stored |
| `axle-smoke-test/doctor-get-report` | Read-only. The latest stored report |
| `axle-smoke-test/doctor-list-slow-queries` | Read-only. Query shapes from the latest run, slowest total first. `limit` |
| `axle-smoke-test/doctor-get-page-cache` | Read-only. The last page cache test: whether a cache answered each page, what stops one, and the plugin or theme when the trace found it. `refresh` runs the test now and sends up to 14 requests to this site |
| `axle-smoke-test/doctor-get-fix` | Read-only. `check`, `host`: the setting, where, steps and the support ticket |
| `axle-smoke-test/doctor-export-report` | Read-only. The latest report as the portable document for comparing, with paths, hostnames and addresses taken out |
| `axle-smoke-test/doctor-list-imported-reports` | Read-only. The reports kept from other sites: `id`, `name`, `added`, `source`, `host` |
| `axle-smoke-test/doctor-compare-reports` | Read-only. `import_id` or `report` (as data), and `all`: what differs between this site and that report, worst first, with what each difference means. Nothing is stored |
| `axle-smoke-test/doctor-get-timings` | Read-only. Timing runs, the pages that got slower in the latest one, and the updates logged |

Run them over REST with `GET .../run-checks/run?input[group]=opcache`.

The abilities only read. Turning autoload off, timing the pages and confirming an update stay on the screen and in WP-CLI, so an agent cannot change the site.

### Server check commands

```sh
wp axle-smoke-test doctor check [<check-id>...] [--group=<group>] [--status=<statuses>] [--fields=<fields>] [--format=<format>]
wp axle-smoke-test doctor report [--status=<statuses>] [--format=<format>]
wp axle-smoke-test doctor history [--format=<format>]
wp axle-smoke-test doctor timing [run|list] [--format=<format>]
wp axle-smoke-test doctor updates [--format=<format>]
wp axle-smoke-test doctor confirm <update-id> [--page=<url>] [--format=<format>]
wp axle-smoke-test doctor cron-lag [--hours=<hours>] [--format=<format>]
wp axle-smoke-test doctor slow-queries [--limit=<n>] [--format=<format>]
wp axle-smoke-test doctor page-cache [--stored] [--fields=<fields>] [--format=<format>]
wp axle-smoke-test doctor fix <check-id> [--host=<host>] [--format=text|json]
wp axle-smoke-test doctor autoload <off|on> <option>...
wp axle-smoke-test doctor export [--file=<file>] [--fresh]
wp axle-smoke-test doctor compare <file-or-id> [--all] [--fresh] [--fields=<fields>] [--format=<format>]
wp axle-smoke-test doctor import <file> [--name=<name>]
wp axle-smoke-test doctor imports [--format=<format>]
wp axle-smoke-test doctor remove-import <id>
wp axle-smoke-test doctor direct-code
wp axle-smoke-test doctor fetch <code> [--name=<name>]
wp axle-smoke-test doctor hosts [--all] [--format=<format>]
wp axle-smoke-test doctor settings [--host=<host>] [--sampling=on|off] [--sample-rate=<n>] [--patch-check=on|off] [--timing=on|off] [--confirm=on|off] [--recipients=<emails>]
```

`check` runs through the web server and exits with 1 when a check is critical. A full run (no IDs, no group) is stored as a snapshot.

`page-cache` runs the test and prints a row per page and the findings. `--stored` shows the last test instead.

`confirm --page` takes the full URL of a page of this site; without it, the page the update made slowest, or the home page. It used to be called `--url`, and that never worked: WP-CLI keeps `--url` for itself to pick the site, which matters on multisite. The command never saw the value, so it always loaded the default page. Keep using `--url` to pick the site, and `--page` to pick the page.

`export` prints or writes the portable report of the latest run, and runs the checks first when there is none or with `--fresh`. `compare` takes a file from another site or the id of a kept report, lists what differs, and exits with 1 when something does, so a script can notice.

### Server check data

| Where | What |
| --- | --- |
| `axle_smoke_test_doctor_settings` | Host override, sampling, php.net check, alert recipients, thresholds |
| `axle_smoke_test_doctor_snapshots` | The last 30 runs: time, host, and the status and value of each check |
| `axle_smoke_test_doctor_report` | The latest full report, for the screen |
| `axle_smoke_test_doctor_samples` | Up to 500 front-end samples: hits, misses, peak memory. In the object cache when it is persistent |
| `axle_smoke_test_doctor_php_releases` | php.net's release list, 7 days, only when that check is on |
| `axle_smoke_test_doctor_notice` | The open regression notice |
| `axle_smoke_test_doctor_imports` | Reports kept from other sites: name, date, how they came, and the clean report. Up to 10 |
| `axle_smoke_test_doctor_page_cache` | The last page cache test: per page the verdict of the headers, cookie names (never values), what stops a cache and the trace. Per site on multisite |
| `axle_smoke_test_doctor_markers` | What the server looked like at the last run (PHP version, web server, object cache drop-in, OPcache start time), to log a change |
| `axle_smoke_test_doctor_updates` | The last 100 updates (plugins, themes, core, deploys): name, versions before and after, time |
| `axle_smoke_test_doctor_timings` | The last 60 timing runs: per page the median, the samples, the status, and the updates in between |
| `axle_smoke_test_doctor_cron_lag` | Hour buckets of cron lag, one entry per hour for 7 days: runs, events, total and longest wait, late events and the hooks behind them |
| `axle_smoke_test_doctor_confirmations` | The last result of Confirm it for each update, up to 50 |
| `axle_smoke_test_doctor_probe_*` | Single-use probe tokens (stored hashed, 60 seconds) and, for Confirm it, the one-time row the must-use file reads. Deleted when used, and by the daily clean-up |
| `wp-content/mu-plugins/axle-smoke-test-doctor-confirm.php` | Only while Confirm it is on. Removed when it is turned off, on deactivation and on uninstall |
| `axle_smoke_test_doctor_import_trash` | The report removed last, for 15 minutes, so Undo works |
| user meta `axle_smoke_test_doctor_flash`, `axle_smoke_test_doctor_compare_state`, `axle_smoke_test_doctor_cache_flash`, `axle_smoke_test_doctor_cache_state` | The notice an action leaves for the next page view, and whether the user hid or finished the Get started card |
| `axle_smoke_test_doctor_probe_*` | Probe tokens and one-time codes (hashed, single use, 60 seconds for probes, 10 minutes for codes) and probe output, removed after use and once a day |
| `axle_smoke_test_doctor_daily` | The daily cron event |

All are options with autoload off, network options on multisite. Probe tokens are options rather than transients so an object cache that forgets cannot lose them. Uninstalling removes everything.

### Server check privacy

Nothing about visitors is stored. Timing requests are made by the server to its own pages, with no cookies. The page cache test requests your own pages with no cookies and keeps the names of the cookies they set, never the values. Samples hold counts and memory use only, and query shapes have every value taken out. The only personal data is an alert recipient's email address; the privacy exporter lists it and the eraser removes it. Exported reports have paths, hostnames, email addresses and IP addresses replaced. Direct mode makes one request to the address in a code an administrator pasted, and nothing else leaves the site.

## Hooks

### Filters

| Filter | Arguments | Default |
| --- | --- | --- |
| `axle_smoke_test_capability` | `$capability` | `update_plugins`. Needed for the screen, the REST API, the read-only abilities and the panel. A rollback also needs `update_plugins` for a plugin or `update_themes` for a theme |
| `axle_smoke_test_rollback_capability` | `$capability, $candidate` | `update_plugins` or `update_themes` |
| `axle_smoke_test_rollback_in_freeze` | `$allowed, $state` | `false`. Return true to allow a rollback while Read-Only Mode freezes code |
| `axle_smoke_test_unacceptable_codes` | `$codes, $result` | `fatal`, `status`, `critical_error`, `no_response`: finding codes that keep a page from becoming the baseline |
| `axle_smoke_test_coverage_post_types` | `$types` | Every public post type except attachments |
| `axle_smoke_test_coverage_batch` | `$size` | 100 posts per scan batch, 10 to 1000 |
| `axle_smoke_test_coverage_max_pages` | `$max` | 60 pages per run, 1 to 500 |
| `axle_smoke_test_coverage_budget` | `$seconds` | 90 seconds for coverage pages after the key URLs, 5 to 900 |
| `axle_smoke_test_coverage_excluded` | `$keys` | None. Keys the set never covers: `block:core/gallery`, `shortcode:gallery`, `template:single-post` |
| `axle_smoke_test_coverage_excluded_posts` | `$ids` | None. Posts the set never picks |
| `axle_smoke_test_coverage_entries` | `$entries` | The coverage pages a run checks |
| `axle_smoke_test_coverage_in_run` | `$wanted, $run` | True for a full run, false for a run of chosen URLs |
| `axle_smoke_test_auto_urls` | `$urls` | The URLs picked from the site |
| `axle_smoke_test_urls` | `$urls` | The final list: picked plus your own |
| `axle_smoke_test_max_urls` | `$max` | 25 (1 to 200) |
| `axle_smoke_test_expected_status` | `$statuses, $url` | From the URL entry |
| `axle_smoke_test_request_args` | `$args, $url` | `wp_remote_get()` arguments of each loopback |
| `axle_smoke_test_cache_bust` | `$bust, $url` | `true`: a cache-busting query argument and `Cache-Control: no-cache` |
| `axle_smoke_test_normalise_html` | `$normalised, $html` | HTML without nonces, timestamps, `ver=` and generated ids, before hashing |
| `axle_smoke_test_ignored_php_errors` | `$patterns, $url` | None. Plain text, or `/regex/` |
| `axle_smoke_test_ignored_js_errors` | `$patterns, $url` | None. Plain text, or `/regex/` |
| `axle_smoke_test_layout_selectors` | `$selectors` | `header`, `nav`, `main`, `footer`, `h1`, `form`, `.wp-site-blocks > *`, `#page`, `#content` |
| `axle_smoke_test_layout_threshold` | `$pixels` | 40, from the settings |
| `axle_smoke_test_text_change_threshold` | `$percent` | 60, from the settings |
| `axle_smoke_test_blank_page_bytes` | `$bytes` | 40, from the settings |
| `axle_smoke_test_verdict` | `$verdict, $reasons, $subject, $level, $baseline` | Per URL (`$level` = `url`, `$subject` = the result) and per run (`run`) |
| `axle_smoke_test_attribute_error` | `$source, $location, $error` | `plugin:<folder>`, `mu-plugin:<file>`, `theme:<stylesheet>`, `core` or `unknown` |
| `axle_smoke_test_alert_recipients` | `$emails, $run` | The settings, or the admin email |
| `axle_smoke_test_alert_message` | `$message, $run` | `subject`, `body`, `lines`, `url` |
| `axle_smoke_test_webhook_payload` | `$payload, $run, $format` | Generic JSON or a Slack message |
| `axle_smoke_test_alert_rate_limit` | `$seconds` | 3600 per URL and verdict. 0 alerts every time |
| `axle_smoke_test_auto_rollback` | `$rollback, $candidate, $run` | The errors are blamed on the item and still there on a second look. Only runs with the setting on (off by default) get here |
| `axle_smoke_test_retry_pause` | `$seconds, $run` | 5, between 0 and 30. The pause before red pages are checked again ahead of an automatic rollback |
| `axle_smoke_test_auto_rollback_skipped` (action) | `$run` | Fires when a red run was green on the second look, so nothing was rolled back |
| `axle_smoke_test_capability_check` | `$enabled, $run` | The "What the site can do" setting (on) |
| `axle_smoke_test_capability_types` | `$types` | `post_types`, `taxonomies`, `blocks`, `shortcodes`, `rest_routes`, `cron_hooks` |
| `axle_smoke_test_capability_snapshot` | `$snapshot` | The list before it is compared: `types`, `owners`, `rewrite` |
| `axle_smoke_test_shop_walk_enabled` | `$enabled, $run` | The "Shop walk" setting (on) and WooCommerce being active |
| `axle_smoke_test_shop_product_args` | `$args` | `wc_get_products()` arguments: the cheapest in-stock simple product |
| `axle_smoke_test_shop_walk` | `$out` | The walk's result before it is stored |
| `axle_smoke_test_backup_max_bytes` | `$bytes, $type, $item` | 100 MB |
| `axle_smoke_test_notice_screens` | `$screens` | Plugins, Updates, Themes and the install screens. Where the failed-run notice shows |
| `axle_smoke_test_backup_max_files` | `$count, $type, $item` | 5000 files. A bigger plugin is skipped with a note |
| `axle_smoke_test_backup_time_budget` | `$seconds, $type, $item` | 20 seconds, 1 to 600. A slower backup is dropped with a note |
| `axle_smoke_test_backup_failed` (action) | `$type, $item, $error` | Fires when no backup was made before an update. The update goes ahead |
| `axle_smoke_test_backups_to_keep` | `$count` | 2 per item |
| `axle_smoke_test_retention_days` | `$days` | 30, from the settings |
| `axle_smoke_test_retention_runs` | `$runs` | 200, from the settings |
| `axle_smoke_test_debounce_seconds` | `$seconds` | 60 |
| `axle_smoke_test_fingerprint_parts` | `$parts` | Plugin and theme versions with file dates, each git checkout's `.git/HEAD`, branch file and `packed-refs`, `composer.lock`, core version |
| `axle_smoke_test_admin_loopback_enabled` | `$enabled` | `true`. `false` checks wp-admin URLs as signed out only |
| `axle_smoke_test_settle_ms` | `$ms` | 1500: the wait after `load` before the browser tier measures |
| `axle_smoke_test_triggers` | `$triggers` | `update`, `install`, `theme`, `deploy`, from the settings |
| `axle_smoke_test_admin_text_ignore` | `$selectors` | The parts of a wp-admin screen whose text is not compared: `#dashboard-widgets-wrap`, `#welcome-panel`, `.notice`, `.updated`, `.error`, `.update-nag` |
| `axle_smoke_test_structure_findings` | `$findings, $now, $base` | The findings of the structure check for one page |
| `axle_smoke_test_structure_buckets` | `$edges` | 1, 2, 3, 4, 5, 8, 12, 20, 35 and on up to a million |
| `axle_smoke_test_structure_drop_percent` | `$percent` | 50 (1 to 99): how far a count or the text may fall |
| `axle_smoke_test_max_rules` | `$max` | 10 (1 to 50) rules of each kind per URL |
| `axle_smoke_test_shop_pages` | `$pages` | The WooCommerce pages with their rules |
| `axle_smoke_test_languages` | `$languages` | Languages from WPML, Polylang or TranslatePress |
| `axle_smoke_test_role_check_roles` | `$roles` | The roles pages can be checked as (every role but administrator) |
| `axle_smoke_test_role_check_pages` | `$pages` | The pages checked as a role, each with a label, URL and rules |
| `axle_smoke_test_suggestions` | `$suggestions` | The pages suggested for adding |
| `axle_smoke_test_backups_total_max_bytes` | `$bytes` | 500 MB for all backups together |
| `axle_smoke_test_get_started_steps` | `$steps` | The steps of the Get started card |

Numbers are clamped and a filter that returns garbage falls back to the default. For example, to also check the shop's order tracking page and ignore a noisy warning:

```php
add_filter( 'axle_smoke_test_urls', function ( $urls ) {
	$urls[] = array( 'key' => 'track', 'label' => 'Track order', 'url' => '/track/', 'expected' => array( 200 ) );
	return $urls;
} );
add_filter( 'axle_smoke_test_ignored_php_errors', function ( $patterns ) {
	$patterns[] = '/^Deprecated: .*legacy-widget/';
	return $patterns;
} );
```

### Actions

| Action | Arguments | When |
| --- | --- | --- |
| `axle_smoke_test_run_queued` | `$run` | A run was queued, or a change joined a queued run |
| `axle_smoke_test_run_started` | `$run` | The server tier starts |
| `axle_smoke_test_url_checked` | `$result, $run` | One URL in one tier has a verdict |
| `axle_smoke_test_run_finished` | `$run, $results` | After the server tier, and again when the browser or a worker adds results. `$run` has `id`, `verdict` (`green`, `amber`, `red`), `source` (what started it: `update`, `deploy`, `manual`, or the slug given to `axle_smoke_test_run_now`), `finished` (Unix time), `final` (true once the status is `done`; wait for it before acting on a verdict), `status` and `summary` |
| `axle_smoke_test_run_now` | `$source` | Listened to, not fired: do this action to queue a full run now. `$source` comes back as `source` on `axle_smoke_test_run_finished` |
| `axle_smoke_test_baseline_restored` | `$changes` | An accepted baseline was taken back |
| `axle_smoke_test_coverage_scan_started` | none | A coverage scan started |
| `axle_smoke_test_coverage_scanned` | `$summary` | A coverage scan finished: `pages`, `blocks`, `shortcodes`, `templates`, `posts` |
| `axle_smoke_test_run_failed` | `$run, $error` | The site could not load itself |
| `axle_smoke_test_baseline_accepted` | `$run, $results, $url_key` | Results became the baseline |
| `axle_smoke_test_alert_sent` | `$channel, $run, $recipients, $ok` | `notice`, `email` or `webhook` |
| `axle_smoke_test_backup_created` | `$entry` | A plugin or theme was zipped before an update |
| `axle_smoke_test_culprit_started` | `$state` | A search for the culprit started |
| `axle_smoke_test_culprit_finished` | `$state` | The search ended; `result` is `found`, `not_in_batch`, `aborted`, `interrupted` or `failed`, and the new versions are back unless it failed |
| `axle_smoke_test_capabilities_lost` | `$diff, $run` | A run found registrations the site had before and no longer has |
| `axle_smoke_test_capabilities_accepted` | `$run` | A person accepted the loss as meant |
| `axle_smoke_test_capabilities`, `axle_smoke_test_capabilities_pending` options | The last accepted list of what the site can do, and the one a lossy run is waiting to have accepted |
| `axle_smoke_test_shop_walk_failed` | `$data, $run` | A step of the shop walk failed |
| `axle_smoke_test_before_rollback` | `$candidate, $run` | About to roll back |
| `axle_smoke_test_rolled_back` | `$candidate, $run` | Rolled back |
| `axle_smoke_test_rollback_failed` | `$candidate, $error, $run` | A rollback failed; nothing changed |
| `axle_smoke_test_deploy_detected` | `$changed, $items` | The code fingerprint changed outside WordPress |
| `axle_smoke_test_purged` | `$counts` | Old runs and backups were deleted |
| `axle_smoke_test_settings_saved` | `$settings, $old` | Settings were saved |
| `axle_smoke_test_url_added` | `$entry` | A key URL was added |
| `axle_smoke_test_url_removed` | `$key` | A key URL was removed |
| `axle_smoke_test_rules_saved` | `$key, $rules` | The rules of a URL were saved |
| `axle_smoke_test_finding_accepted` | `$run, $url_key, $sig, $accepted` | A finding was accepted, or taken back (`$accepted` false) |
| `axle_smoke_test_suggestions_added` | `$added` | Suggested pages were added |
| `axle_smoke_test_role_user_created` | `$user_id, $role` | The test user for a role was made |
| `axle_smoke_test_role_checks_changed` | `$on, $role` | Checks as a role were switched on or off |

```php
add_action( 'axle_smoke_test_run_finished', function ( $run ) {
	if ( 'red' === $run['verdict'] && 'done' === $run['status'] ) {
		my_pager( 'Smoke test red: ' . $run['summary']['change'] );
	}
} );
```

### JavaScript (`wp.hooks`, namespace `axleSmokeTest`)

| Hook | Kind | Arguments |
| --- | --- | --- |
| `axleSmokeTest.layoutSelectors` | filter | `selectors, url` (`url.selectors` holds the page's required elements) |
| `axleSmokeTest.ignoredJsErrors` | filter | `patterns, url` |
| `axleSmokeTest.settleMs` | filter | `ms, url` |
| `axleSmokeTest.collectResult` | filter | `data, url, run`: what is sent for one URL |
| `axleSmokeTest.urlChecked` | action | `stored, url, run` |
| `axleSmokeTest.runFinished` | action | `run` |

They are read each time they are used, so a script loaded later can add them:

```js
wp.hooks.addFilter( 'axleSmokeTest.ignoredJsErrors', 'my-site', ( patterns ) => [ ...patterns, 'ResizeObserver loop' ] );
```

## Abilities (WordPress 6.9+)

Read-only. Nothing that changes the site is offered as an ability: running a check, accepting a baseline, editing rules and rolling back stay on the screen, in WP-CLI and in the REST API.

| Ability | What it does |
| --- | --- |
| `axle-smoke-test/list-runs` | Runs, newest first. Input: `verdict`, `limit` |
| `axle-smoke-test/get-run` | One run with every result and reason |
| `axle-smoke-test/list-urls` | The key URLs |
| `axle-smoke-test/list-suggestions` | Shop and language pages not on the list yet |
| `axle-smoke-test/get-coverage` | Pages, block types, shortcodes and templates the coverage check covers, and when it last scanned |
| `axle-smoke-test/get-role-checks` | Whether pages are checked as a role, which role and pages |

All need the `axle_smoke_test_capability` capability.

## REST API and the external worker

Routes under `/wp-json/axle-smoke-test/v1`, all for the same capability, with the login cookie and a REST nonce or an application password:

| Route | Method | What |
| --- | --- | --- |
| `/runs` | GET | Runs. `verdict`, `per_page`, `page` |
| `/runs` | POST | Runs the server tier now. `urls`, `reason`, `browser` (true returns a browser token and the URLs) |
| `/runs/next` | POST | Starts the newest queued run now, or picks up the newest one waiting for a browser |
| `/runs/<id>` | GET | One run with its results and its browser URLs |
| `/runs/<id>/start` | POST | Starts a queued run now |
| `/runs/<id>/browser` | POST | A new browser token and the URLs |
| `/runs/<id>/results` | POST | One URL's result: `tier` (`browser` or `worker`), `url_key`, `data` |
| `/runs/<id>/complete` | POST | Marks a tier finished: `tier` |
| `/runs/<id>/baseline` | POST | Accepts the run, or `url_key` |
| `/runs/<id>/rollback` | POST | Rolls back `item` |
| `/runs/<id>/report` | GET | The run and its results as a JSON download |
| `/results/<id>/thumbnail` | GET | A worker's screenshot |
| `/urls` | GET | The key URLs, with their rules |
| `/urls/<key>/rules` | POST | Sets `must` and `must_not` |
| `/runs/<id>/findings` | POST | Accepts a finding: `url_key`, `sig`, `accept` (false takes it back) |
| `/suggestions` | GET, POST | Lists the suggested pages, or adds them (`keys`) |

A result's `data`: `js_errors` (each `message`, `url`, `line`, `kind`), `failed` (each `url`, `status`, `kind`), `layout` (selector => `x`, `y`, `w`, `h`, `visible`), `csp`, `load_ms`, `http_status`, `error`, and for a worker `thumbnail` (a base64 PNG under 2 MB). Lists are capped at 50 entries and texts at 500 characters.

`docs/worker/smoke-worker.js` in the repository (not in the plugin zip) is a reference worker with Playwright: it loads the run's URLs in Chromium, takes a screenshot of each, uploads the results and exits with 1 on red.

```sh
SITE=https://example.com WP_USER=admin WP_APP_PASSWORD="abcd efgh ijkl mnop qrst uvwx" node docs/worker/smoke-worker.js
```

## WP-CLI

| Command | What |
| --- | --- |
| `wp axle-smoke-test run [--urls=<keys>] [--reason=<text>] [--wait] [--timeout=<s>] [--format=<f>]` | Runs a check now (a queued run from `wp plugin update` starts now, so it can name and roll back what changed). Exits with 1 on red. `--wait` waits for the browser tier |
| `wp axle-smoke-test list [--verdict=<v>] [--limit=<n>] [--format=<f>]` | Runs |
| `wp axle-smoke-test show <id> [--format=<f>]` | One run |
| `wp axle-smoke-test urls list\|add <url> [--expect=<statuses>] [--label=<l>] [--no-browser]\|remove <key>` | Key URLs |
| `wp axle-smoke-test rules list\|set <key> [--must=<a\|b>] [--must-not=<a\|b>]\|clear <key>` | Rules of a URL, separated by a pipe |
| `wp axle-smoke-test findings accept\|restore <run-id> <url-key> <sig>` | Accepts a finding, or takes it back |
| `wp axle-smoke-test suggestions list\|add [<keys>]` | Suggested pages |
| `wp axle-smoke-test coverage [status\|rescan] [--format=<f>]` | What the coverage check covers, or a new scan |
| `wp axle-smoke-test role-checks status\|on [--role=<role>] [--pages=<a,b>]\|off` | Checks pages as a test user with a role |
| `wp axle-smoke-test baseline accept <run-id> [--url-key=<key>]` | Accepts a run as the baseline, or only the results of one URL |
| `wp axle-smoke-test culprit <run-id> [--yes]` | Finds which updated plugin broke the site. `culprit abort` stops a search and puts the new versions back |
| `wp axle-smoke-test capabilities [show\|accept <run-id>] [--format=<f>]` | The counts in the list of what the site can do, or accepts a run's loss as meant |
| `wp axle-smoke-test rollback <run-id> [--item=<plugin\|theme>] [--yes]` | Rolls back and runs again |
| `wp axle-smoke-test backups list\|purge [--all]` | Backups |
| `wp axle-smoke-test purge [--older-than=<days>]` | Deletes old runs and backups |

`baseline accept --url-key` takes a key from `urls list`. It used to be called `--url`, and that never worked: WP-CLI keeps `--url` for itself to pick the site, which matters on multisite. The command never saw the value, so it accepted every URL in the run. Keep using `--url` to pick the site, and `--url-key` to accept one URL.

A deploy pipeline:

```sh
wp plugin update --all && wp axle-smoke-test run --reason="$GIT_COMMIT" || exit 1
```

## Security

- **The wp-admin login.** For a wp-admin URL, the run creates a WordPress session for the user that expires in 60 seconds (core stores only a hash of its token) and sends its login cookies with that one loopback. The session is marked with the one path it may open. Any other path, any method but GET or HEAD, `admin-post.php`, `admin-ajax.php` and the REST API are refused, and the session is destroyed after its first request. From cron and WP-CLI this only happens when you switch on "wp-admin checks from cron".
- **The test user.** Checks as a role use one test user per chosen role, flagged with `axle_smoke_test_role_user` user meta. It has no usable password, cannot be given application passwords and is never an administrator by default. Its login is the same single-use session described above, so it cannot open another page or send a POST.
- **Run tokens.** Loopbacks carry a random token in an `X-Axle-Smoke-Test` header, stored hashed for two minutes. It only switches on the PHP error collector for that request. Browser frames carry `?axle_smoke=<token>` (hashed, one hour), which only adds the collector script and hides the toolbar. Neither ever signs anyone in.
- **Secrets.** The webhook URL and the basic-auth password are encrypted with a key derived from the site's salts, and never shown back in full.
- **Files.** Backups and thumbnails sit behind deny rules and are only served to the capability, through PHP.
- **One-time requests to itself.** The capabilities list and the shop walk are read through a request to the front page with a random token in a header, stored hashed for two minutes and used once. Without a valid token the request is untouched. The shop walk creates no order, calls no payment method and deletes its cart and session.
- **No calls out**, except to the webhook you set.

## Data

| What | Contents |
| --- | --- |
| `{prefix}axle_smoke_runs` table | One row per run: times, trigger, context (what changed, from and to versions, the URLs checked), status, verdict, tier flags, summary (counts, sources, version options changed, rollbacks) and the user who started it |
| `{prefix}axle_smoke_results` table | One row per URL and tier: status, time, size, PHP and JavaScript errors, missing files, HTML hash, text fingerprint, landmarks, layout, thumbnail file, verdict, reasons and whether it is the baseline. Never the page HTML, only an outline of it (parts, form paths, bucketed counts, title and h1) |
| `axle_smoke_test_settings` option | Settings, secrets encrypted |
| `axle_smoke_test_urls` option | Your own key URLs |
| `axle_smoke_test_rules`, `axle_smoke_test_accepted` options | Rules per URL, and the findings accepted per URL |
| `axle_smoke_test_steps_dismissed` user meta | Hides the Get started card for that user |
| `axle_smoke_test_role_user` user meta | Marks the test user made for checks as a role. The user is deleted when the feature is switched off and on uninstall |
| `axle_smoke_test_fingerprint` option | The last code fingerprint |
| `axle_smoke_test_backups` option | The backup index |
| `axle_smoke_test_alert_log`, `axle_smoke_test_notice` options | Rate limiting, and the run the notice shows |
| `axle_smoke_test_db_version` option | Table version |
| `axle_smoke_test_culprit` option | The search for the culprit: items, steps and result |
| `axle_smoke_test_capabilities`, `axle_smoke_test_capabilities_pending` options | The last accepted list of what the site can do, and the one a lossy run is waiting to have accepted |
| `uploads/axle-smoke-test-<random>/backups/` | The zips |
| `uploads/axle-smoke-test-<random>/` | Worker screenshots |
| `mu-plugins/axle-smoke-test-early.php` | The early collector, only if you install it |

Cron events: `axle_smoke_test_run` (queued runs), `axle_smoke_test_deploy_check` (every 5 minutes), `axle_smoke_test_cleanup` (daily: runs older than 30 days or beyond 200, keeping baselines; backups older than 14 days; runs that waited a day for a browser), `axle_smoke_test_daily` (the optional daily run). Deactivating stops them and removes the early collector. Uninstalling removes both tables, every option and transient, the cron events, the backups and thumbnails folders and the early collector, on every site of a network.

## Limits

- No pixel screenshots on the server. The browser tier measures the layout instead; a worker can upload real screenshots.
- The browser tier only runs while an admin has wp-admin open. Runs from cron wait for that, up to a day.
- Without the early collector, PHP warnings raised while plugins that load before this one are loading are not seen, only fatal errors. `debug.log` is only read for a request whose collector could not run, since every other request writes to it too.
- Rollback needs a backup made by this plugin, direct file access, and does not undo database changes.
- Forms and checkout are loaded, never submitted. The shop walk runs the shop's code and does not click through the pages or run its JavaScript.
- The search for the culprit assumes one culprit, and does not redo database changes.
- The structure check reads the server's HTML. Elements a script adds later are only seen by the browser tier, and only for the selectors in a page's rules.
- Loopback requests must work. If the host blocks them, runs fail and show core's loopback test result.
