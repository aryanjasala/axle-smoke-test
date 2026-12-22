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
| `manual`, `cli`, `rest`, `schedule`, `rollback` | Run now, `wp axle-smoke-test run`, the REST API or an ability, the optional daily run, and the run after a rollback |

With `DISABLE_WP_CRON`, a queued run starts at the end of the request that caused it, after the response was sent (`fastcgi_finish_request` where PHP-FPM has it). While core's `.maintenance` file exists, a queued run waits.

### Key URLs

Picked from the site (each type can be switched off): the home page, the latest post, the latest page that is not the front page, the busiest category, a search, a page that does not exist (expects 404), the feed, the REST API index, the login page, the dashboard and the Plugins screen. With WooCommerce also the shop, a product that is in stock, the cart, checkout (expects 200 or 302 with an empty cart) and my account, each with rules for what it must render (the product an Add to cart control, the cart and checkout their block or shortcode output, not raw shortcode text). You add your own with expected statuses, up to 25 URLs in total.

wp-admin URLs open as a signed-in user: the admin who pressed Run now, or for cron and WP-CLI runs the cron user from the settings, when "wp-admin checks from cron" is on (off by default). Without a user they are checked as "sends a signed-out visitor to the login page".

### Structure and rules

At baseline each HTML page gets a fingerprint, read with PHP's DOMDocument (no extra dependency; without the dom extension the older tag counts are used): which of header, nav, main and footer it has, its title and h1, the forms and where each posts (search and login forms are told apart), Add to cart controls, the number of links in the menu, and bucketed counts of links, images and buttons and of the text size. Buckets keep small content changes from flapping the verdict.

Each run compares with the baseline. A landmark, a form, an Add to cart control or the menu that disappeared is **red**, in words: "The page no longer has a form. It had 1." A count or the text that fell by more than half is **amber**. Each finding has a signature and can be accepted on its own (button, WP-CLI or ability): later runs stop reporting it for that URL until the URL gets a new baseline. Accepting the last open finding makes the page the new baseline, and Undo puts the old one back.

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

Before each plugin or theme update (`upgrader_pre_install`), the current folder is zipped into `wp-content/axle-smoke-test-<random>/backups/`. The folder name has 32 random characters, kept in the `axle_smoke_test_store_key` option, so a server that ignores `.htaccess` does not serve a guessable URL. Backups made by older versions are still found in `wp-content/axle-smoke-test/`. Folders over 100 MB or 5000 files are skipped, and so is a backup that takes over 20 seconds to zip (the update goes ahead, and the run says that no backup was made and why), as is any zip when the disk has less than twice its size plus 50 MB free, the last 2 backups per item are kept, for 14 days, and all backups together stay under 500 MB (the oldest go first). Site Health checks that the newest zip cannot be downloaded from the web. The folder gets an `index.php`, an `.htaccess` deny rule and a `web.config`. On nginx, add:

```nginx
location ~* ^/wp-content/axle-smoke-test(-[A-Za-z0-9]+)?/ { deny all; }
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

## Hooks

### Filters

| Filter | Arguments | Default |
| --- | --- | --- |
| `axle_smoke_test_capability` | `$capability` | `update_plugins`. Needed for the screen, the REST API, the abilities and the panel. A rollback also needs `update_plugins` for a plugin or `update_themes` for a theme |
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

| Ability | Annotations | What it does |
| --- | --- | --- |
| `axle-smoke-test/run-smoke-test` | write | Runs the server tier now and returns the run. Says in `note` that the browser tier is not part of it |
| `axle-smoke-test/list-runs` | readonly | Runs, newest first. Input: `verdict`, `limit` |
| `axle-smoke-test/get-run` | readonly | One run with every result and reason |
| `axle-smoke-test/list-urls` | readonly | The key URLs |
| `axle-smoke-test/accept-baseline` | idempotent | A run, or one URL of it, becomes the baseline |
| `axle-smoke-test/set-url-rules` | idempotent | Replaces the must and must_not rules of a URL |
| `axle-smoke-test/accept-finding` | idempotent | Accepts one finding of a URL (or takes it back with `accept: false`) |
| `axle-smoke-test/list-suggestions` | readonly | Shop and language pages not on the list yet |
| `axle-smoke-test/add-suggestions` | write | Adds suggested pages with their rules |
| `axle-smoke-test/get-coverage` | readonly | Pages, block types, shortcodes and templates the coverage check covers, and when it last scanned |
| `axle-smoke-test/rescan-coverage` | idempotent | Starts a background scan of the content. Changes nothing on the site |
| `axle-smoke-test/get-role-checks` | readonly | Whether pages are checked as a role, which role and pages |
| `axle-smoke-test/set-role-checks` | idempotent | Switches checks as a role on or off. Also needs the permission to create users and to give the role |
| `axle-smoke-test/rollback-update` | destructive | Rolls back an item of a run. Refused without a backup, for core, and during a Read-Only Mode freeze |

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
| `wp-content/axle-smoke-test/backups/` | The zips |
| `uploads/axle-smoke-test/` | Worker screenshots |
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
