# Testing and Release

## Automated test suite (PHPUnit)

- Location: `tests/` in the plugin folder.
  - `tests/Unit/` — 76 tests, 348 assertions: row keys, settings sanitizers, retry backoff and helpers, sync engine helpers, Google Sheets helpers, AI, provider base, licence wrapper.
  - `tests/Integration/` — 116 tests, 1,299 assertions: Google Sheets API + webhook + service account JWT, sync engine (upsert, dedupe, update/delete, lost reply), retry queue (timeline, resend, alerts, prune, rule resolution), entries data layer, provider hooks (CF7, WPForms, Ninja Forms, Elementor, Gravity Forms), signed logs + system log listeners, admin pages (rules, wizard, logs, summary, settings, help), and the A to Z full journey test.
  - `tests/Support/` — shared `TestCase` (snapshots/restores options, log rows, queue rows, entry rows, transients), `FakeGoogle` HTTP fake with failure injection, fake third-party classes.
- Command: `php -d mysqli.default_port=<mysql-port> <path-to-phpunit.phar>` from the plugin folder (PHPUnit 10.5 phar, no Composer install needed). `--testsuite Unit` or `--testsuite Integration` runs one suite.
- Result (23 December 2026): **192 tests, 1,647 assertions, OK** (Unit 76 / 348, Integration 116 / 1,299).
- The suite runs inside the real local WordPress (`wp-load.php`) and shares its database. `tests/Support/TestCase.php` restores watched options directly in the database (bypassing sanitize filters), removes new log/queue/entries rows and new `wpsus_*` transients in `tearDown()`. It never calls real Google endpoints: `FakeGoogle` intercepts `pre_http_request` and `fakeMail()` intercepts `pre_wp_mail`.
- Test-driven fixes found and fixed while writing tests:
  1. `WPSUS_Abstract_Provider::stringify_value()` did not flatten nested arrays/objects (now recursive `flatten_values()`).
  2. Webhook mode entry edits/deletes queued retry jobs that can never succeed; `WPSUS_Sync_Engine::process_change()` now skips non-API modes.
  3. Update-only sync wrote a new header row even when no sheet row matched; `sync_lookup_row()` now returns `not_found` before writing headers.
  4. `WPSUS_Retry_Queue::resolve_rule()` sent retries to the wrong spreadsheet when two rules shared provider/form/tab pattern, and logged the old spreadsheet ID after a rule fix; it now prefers the matching destination, falls back to a single matching rule, and logs the resolved spreadsheet ID.
  5. `WPSUS_Sync_Log::get_logs()` turned negative limit/offset into positive values through `absint()`; it now clamps them with `(int)`.
  6. `WPSUS_Google_Sheets::move_column()` sent the old top-level `moveDimension` fields (`dimension`, `startIndex`, `endIndex`) with no `source` range. The fake sheet moved the column on every tab, and the current Google Sheets API needs `source` (`sheetId`, `dimension`, `startIndex`, `endIndex`) plus `destinationIndex`. It now sends `source` for the selected tab's `sheetId`. `FakeGoogle::handle_batch()` checks `source` and moves the column only on that tab.
- Test harness lesson: a test that calls `WPSUS_Settings::register_settings()` adds a process-wide `sanitize_option_wpsus_settings` filter. `AdminUiIntegrationTest` removes it with `unregister_setting()` in `tearDown()`, and option restore writes raw rows so saved live settings can never be filtered or changed by a test.

## What was checked (up to 1.9.0)

### Phase 0 — licence wrapper and Entries data layer (23 December 2026)

- New files: `includes/class-wpsus-license.php`, `includes/class-wpsus-entries.php`, `tests/Unit/LicenseTest.php`, `tests/Integration/EntriesIntegrationTest.php` (22 new tests, 215 assertions). Full suite: **192 tests, 1,647 assertions, OK**.
- `WPSUS_License` (10 unit tests): default state is Free (`plan = free`, `is_pro = false`, `features = []`, `source = free`); `can()` returns true for every slug that is not a Pro feature and false for Pro slugs without a licence; `wpsus_license_state` with `plan = pro` or `agency` enables Pro and all Pro features; a feature list limits `can()` to listed slugs and drops unknown/non-array values; `is_pro = false` keeps Free; unknown plan, non-array state, bad field types fall back to Free; past `expires_at` falls back to Free while a future date stays Pro; `wpsus_license_pro_features` adds slugs (duplicates and bad values dropped) and keeps the default list on bad filter output; `wpsus_license_can` can override one feature and receives clean args. No network call.
- `WPSUS_Entries` (12 integration tests): table columns and `wpsus_entries_db_version` set by `maybe_upgrade()`; `add()` stores clean row (`form_title` tags removed, field tag text cleaned, nested value as JSON, ISO date to UTC MySQL date) and `get()` decodes `fields` and `field_labels`; caps: title 255, entry ID 100, row key unsafe chars removed, 200 fields, 5,000 characters per value, bad date and bad status fall back, empty submission saves; missing IDs return `null`; `record_sync()` sets `synced`/`failed`, counts and message, caps failed at total, cuts message to 2,000; `record_retry_success()` decrements failed rules, keeps `failed` with message while rules remain, sets `synced` and clears message at zero, never goes below zero; `get_entries()`/`count_entries()` filters (provider, form ID, status, search in fields/title/message, date from/to, paging, order, bad orderby/order fallback); `count_by_status()` keys; `prune()` with `wpsus_entries_max_rows` filter keeps newest rows (run only when the shared table has no live rows); sync engine stores one entry per matched submission as `synced` with `entry_db_id` not sent to the sheet; on append failure the entry is `failed` with HTTP 500 message and the retry payload keeps `entry_db_id`, then a successful retry sets it back to `synced`; with two rules one failed rule leaves the entry `failed` and one retry recovery sets it `synced`; no matching rule stores nothing and makes no HTTP call.
- No feature is locked in the Free plugin and no admin screen changed. `uninstall.php` drops the new table and option (code checked; not run against the live database).
- One full-suite run failed `GoogleSheetsHelpersTest::test_valid_webhook_url_accepts_only_script_google_com_exec` because `wp_http_validate_url()` does a live DNS check; it passed alone and on the next full run.

### A to Z journey test (23 December 2026)

- New file `tests/Integration/EndToEndJourneyTest.php`, method `test_a_to_z_full_plugin_journey` (1 test, 294 assertions). The full suite is **170 tests, 1,432 assertions, OK**.
- One in-process trip through the plugin in user order, with one real Contact Form 7 form newly created by the test:
  - **A. Install and activation:** plugin version, DB versions, log/queue tables, cron events, default options, admin menu pages, clean log signature check.
  - **B. Setup Wizard steps 1 to 6:** every step renders; step 2 connection choices and saved Service Account email; step 4 rule form; step 6 summary.
  - **C. Service Account save:** real sanitizer validation (invalid JSON kept previous value, bad email shows error), saved email read back, key hidden in page HTML, valid key saved, token cached from a real RSA key JWT signature.
  - **D. Real CF7 form and pickers:** created a real CF7 form with fields, checked `get_form_fields`, `wpsus_get_forms` and `wpsus_get_fields` AJAX replies, and rejected a bad nonce.
  - **E. Test row and sheet tools:** send-test AJAX, create spreadsheet, add tab, list tabs/spreadsheets, list columns, add/rename/move/delete column, view sheet, CSV download (with formula escaping), clear data with keep-header option.
  - **F. Sync rule:** saved one rule through `sanitize_rules()` (`{form_title} ({form_id})`, auto-create tab, auto-map, lookup column `_wpsus_id`, timestamp/page URL/form source), and confirmed bad rules are dropped.
  - **G. Real CF7 submission:** CF7 saved and submitted the form in-process; the `wpcf7_mail_sent` hook ran the provider, sync engine, and FakeGoogle. Checked JWT token request, tab creation, exact headers, one data row, row values, hash row key, success log fields, no queue row, captured CF7 mail, and log signatures.
  - **H. Lost reply and retry:** Google wrote the row and returned HTTP 500. The plugin queued the row, logged Retry 1 of 3, sent one alert email, and a due retry updated the existing row with no duplicate and a clear success log.
  - **I. Row identity:** a new entry appends with key `cf7-form-entry`; the same entry updates in place; `process_update()` updates after an edit; `process_delete()` removes the row and keeps other rows.
  - **J. Webhook mode:** checked the POST URL and payload, formula escaping (`=SUM(1,1)` becomes `'=SUM(1,1)`), HMAC `X-WPSUS-Signature`, success log, and API-only errors for columns/create.
  - **K. Admin pages:** Summary, Sync Rules (saved rule, tab pattern, lookup input), Settings (saved email, checklists, no private key), Help (developer/support details, Mode A), Logs (all, filtered, empty, verified notice), and wizard steps 4 and 6 render with the real saved state.
  - **L. Security:** wrong AJAX nonce is blocked and logged as a security event, bad Spreadsheet ID is rejected, logged-out visitors see no admin page output, and the valid rule stays saved.
  - **M. Final state:** all log rows pass signature verification and no pending retry rows remain.
- The test drives AJAX handlers in-process. It defines `DOING_AJAX` and replaces all `wp_die_*` handlers with one that throws, so `wp_send_json()` cannot kill PHPUnit. It sets `$_POST`/`$_REQUEST` for nonce checks, creates and submits a real CF7 form with `_wpcf7*` keys, a REST nonce, and a real-length User-Agent (CF7 marks a short agent as spam), and resets `WPCF7_Submission::$instance` before each submit.
- The test does not call real Google endpoints or send real mail (`FakeGoogle`, `pre_http_request`, and `pre_wp_mail` capture all calls).
- Found while writing the test: the `move_column()` bug listed above. Fixed in `includes/class-wpsus-google-sheets.php`, `tests/Support/FakeGoogle.php`, and `tests/Integration/GoogleSheetsIntegrationTest.php`.

### 1.9.0 — row lookup column, update/delete, dedupe on retry

- `php -l` passed on all changed PHP files. `node --check` passed on `assets/js/admin.js`.
- CLI checks with a fake Google Sheets backend (122/122 passed):
  - Version `1.9.0` in the plugin constant, readme stable tag, readme changelog (1.8.0 kept), CSS header.
  - `rule_lookup_column()`: `_wpsus_id` when the key is absent, empty string stays empty, custom name trimmed. `sanitize_rules()`: absent field gets `_wpsus_id`, posted blank stays blank, long name cut to 100 chars.
  - `build_row_key()`: uses entry ID (`wpforms-42-101`), stable for the same entry, hash fallback without entry ID, differs for other field values, keeps a saved `row_id`, removes unsafe chars. `normalize()` stores `entry_id`.
  - First sync adds the lookup header once, appends the row with the key in the lookup column. Same entry again updates that row (no new row, no header rewrite, no second append). New entry appends. Existing lookup header is not rewritten. Custom lookup column works. A mapped lookup header gets the key, not the field value.
  - Update-only: updates an existing row, returns `not_found` and never appends when the key is missing, errors without a lookup column. Blank lookup keeps append-only with no key column.
  - Delete: removes the matching row with `deleteDimension` (`sheetId`, `startIndex = row - 1`, `endIndex = row`), keeps header and other rows; missing row returns `not_found` with no extra API call; missing lookup header returns `not_found`; blank lookup errors.
  - Webhook mode with a lookup column still appends plain values (no key, no Sheets API calls); update-only and delete return clear errors.
  - Lost reply: first try appends the row but Google returns HTTP 500. `process()` queues the row (`op = sync`, `row_id` saved) and logs the retry time. After the due time, `process_due()` finds the row by key and updates it. Still one data row, no second append, success log says the row was updated instead of appending a duplicate.
  - Entry change flow: `process_update` updates the row and logs the edit message; missing row logs the info message with no append. `process_delete` deletes the row and logs the delete message; missing row logs the info message. Blank lookup skips both actions with no HTTP calls or logs.
  - Delete failure queues `op = delete`; retry deletes the row once and logs `Row deleted from the sheet (retry 1 of 3).`. Update failure queues `op = update`; retry updates the row and logs `Row updated in the sheet (retry 1 of 3).`.
  - Old queue payload without `op` runs as a sync job and appends. Unknown `op` is stored as `sync`.
  - Gravity Forms adapter with a fake `GFAPI`: submit hook appends with key `gravityforms-7-55`; both edit hooks in one request make one row update and no append; admin edit updates the row; edit of an entry without a row logs the info message and does not append; delete hook removes the row; delete of a missing row logs the info message; blank lookup makes no HTTP calls.
  - Rules page and wizard step 4 render the lookup field (existing rules show `_wpsus_id`, saved blank stays blank, template and wizard prefilled `_wpsus_id`).
- HTTP checks on the local site with admin cookies: Sync Rules and Wizard step 4 returned HTTP 200, showed the lookup column inputs (existing rules, template, wizard), and had no PHP errors.
- Cleanup check: test log rows and queue rows were removed. Logs stayed at max ID 110 (13 rows), queue rows 0, rules 2, mode `service_account`, no leftover test transients.
- Not tested live: a real Google Sheet row update/delete (fake HTTP was used), Gravity Forms edit/delete hooks in a real Gravity Forms install (fake `GFAPI` and `do_action` were used), and WPForms/Ninja entry IDs from real submissions.

### 1.8.0 — setup ease: Service Account quick start, Google Cloud checklists, copy buttons

- `php -l` passed on all changed PHP files. `node --check` passed on `assets/js/admin.js`.
- CLI checks on the local site with rendered admin HTML (86/86 passed):
  - Version `1.8.0` in the plugin constant, readme stable tag, readme 1.8.0 changelog block, and CSS header; 1.7.0 changelog block kept.
  - `WPSUS_Settings::get_service_account_email()`: returns the saved JSON `client_email`, returns empty for empty JSON, bad JSON, and invalid email, and reads a custom valid email.
  - Settings page: Google Cloud Setup Checklist card exists with all three checklists; all six Google Cloud links present; Service Account radio is first and checked; quick start label shown; service account email shown in a code block; email copy block with `wpsus-sa-email`; Service Account checklist open in Service Account mode and OAuth checklist closed; OAuth copy block uses `wpsus-cloud-oauth-uri` and the OAuth card keeps `wpsus-oauth-redirect`; private key text never printed.
  - Wizard step 2 (saved Service Account mode): Service Account radio checked with Quick start badge; Service Account panel visible and the other two panels hidden; checklist open with Sheets, Drive, and Service Accounts links; email is the saved email in a copy block; OAuth panel has consent, credentials links and the `wpsus-wiz-oauth-redirect` copy block.
  - Wizard step 2, fresh setup (defaults filter): Service Account preselected, Service Account panel visible, OAuth panel hidden, no email block, checklist open with links.
  - Wizard step 2, saved webhook ready: webhook checked and open, Service Account panel hidden, no email block. Saved OAuth client without a connection: OAuth stays checked and the Continue button stays hidden.
  - Settings page with defaults: webhook checked, webhook checklist open, no email block.
  - Help page: Mode B and Mode C link to the five Google Cloud pages, Mode B title says quick start, copy email text present, redirect URI and script copy blocks present.
  - Every `data-target` copy button on Settings, Wizard and Help has a matching element ID; plugin IDs (`wpsus-*`) have no duplicates (WordPress core repeats `_wpnonce` and `submit` on its own).
- HTTP checks on the local site with admin cookies: Settings, Wizard step 2, and Help returned HTTP 200, showed the expected checklist and copy blocks, and had no PHP errors (only another plugin's JS text matched the warning grep).
- Not viewed in a real browser: clicking Copy email / Copy URI (the clipboard handler is unchanged and was checked by code) and the new checklist links in Google Cloud.

### 1.7.0 — reliability: retry queue, alert email, Resend, header cache, busy errors

- `php -l` passed on all changed PHP files. `node --check` passed on `assets/js/admin.js`.
- PHP checks with fake Google responses (77/77 passed): migration (queue table, `queue_id` column, DB versions, 5-minute cron schedule); first failure queues the row, sets a 5-minute next attempt, writes a linked failed log row, and sends one alert email to the alert address with retry status and logs link; alert throttle inside one hour; HTTP 500 and 429 messages; `process_due()` early/late runs; retry success (row done, aligned values appended, success log with retry number); retry exhaustion with waits of 5 min, 30 min, 2 h, no intermediate alerts, final failure alert; Resend success, done-row, missing-row, and failed-resend paths; failed resend schedules 5-minute retry; fixed rule used on retry; webhook-mode queue and retry; two matching rules handled independently; header cache read/write/clear and reload; `wpsus_api_busy` for 429 and 403 rate limit, normal 403 unchanged; alerts off, blank alert email fallback to admin email, settings sanitize.
- HTTP checks on the local site (16/16 passed): Logs page shows the Resend button and retry text; resend POST without nonce returns 403; resend POST with nonce redirects back with a result notice; Settings page shows the Failure Alerts fields and texts.
- Cleanup check: test log rows, queue rows, and transients were removed. Rules (2) and connection mode unchanged.
- Not tested live: a real Google Sheet failure and retry (fake HTTP was used), a real alert email delivery (`wp_mail` was captured), and WP-Cron running a real 5-minute event (event and schedule were checked).

### 1.6.0 — logs list tools and table polish

### 1.6.0 — logs list tools and table polish

- `php -l` passed on all changed PHP files. `node --check` passed on `assets/js/admin.js`.
- PHP checks on the local site with real log rows: 26/26 passed. Covered:
  - `count_logs()` totals, source filter, status filter, combined source + status filter, search hit, search miss, quote injection text (0 rows), `%` treated as literal text
  - `get_logs()` default call, newest first, offset paging, unknown source ignored, status filter returns only failed rows
  - Logs page render with `status=failed&s=Contact`: status tabs, search form, active Failed tab, showing text, short Spreadsheet ID code (full ID not printed in the table cell), readable provider label, Clear Logs button id, no PHP error text
  - Empty search result: "No log entries found." and "Reset filters" shown
  - `get_summary_counts()` still matches success + failed counts
- Viewed in the local browser (1440px and 820px wide):
  - Logs page with new card head, filter chips, status tabs, search box, short sheet IDs, readable providers, row hover, scrollable table, and "Showing 1–11 of 11 entries" footer.
  - Filtered view `status=failed&s=Contact`: 2 of 2 entries shown, Failed tab active in red, Reset button visible.
  - 820px wide: no page-level horizontal overflow; Provider and Signature columns hidden; table fits.
  - Sync Rules page: option checkboxes show as cards in a grid; mapping row aligns in a grid (select, arrow, header input, remove).
  - Settings page: Sheet Columns loaded 11 real headers and rendered numbered cards with soft Save, ghost move, and danger Delete buttons. View Sheet loaded 4 rows (3 body rows, 11 header cells) with zebra rows.
- Not tested live: clicking "Search" or a filter in the browser (URLs were tested directly), very long log lists over 25 rows with real pagination links (offset queries were tested in PHP).

## What was checked (up to 1.5.1)

### 1.5.0 — tab placeholders and auto-create tab

- `php -l` passed on all changed PHP files.
- Stubbed test passed for:
  - `{form_title}` and `{form_id}` replacement (case-insensitive)
  - unknown placeholders removed
  - invalid tab characters become `-`
  - 100-character limit
  - fallback to `Form <id>` or `Form`
  - order: list tabs, `addSheet`, read row 1, write header, append row
  - existing tab: no create call
  - missing tab with option off: 400 error
  - "already exists" race error treated as success
  - raw append with create option
  - option off: no sheet list call
- Real test on a local WordPress site (Service Account mode, test spreadsheet):
  - Rule: provider `cf7`, form IDs `<form-id-1>,<form-id-2>`, tab name `{form_title} ({form_id})`, `auto_create_tab` on, `auto_map` on, timestamp/page URL/form source on.
  - Submitted a CF7 form via its REST feedback route. Result: `mail_sent`. A tab named from the form title and ID was created with the expected headers (`Submitted At`, `Page URL`, `Form Source`, and the form field labels) and one data row. Log row success.
  - Submitted a second CF7 form the same way. Result: `mail_sent`. A second tab was created with the expected headers and one data row. Log row success.
  - Earlier failed attempts (wrong spreadsheet ID, missing required CF7 fields) left failed log rows and were not deleted.
  - Original rules were restored after the test.
- Not viewed: the new checkbox was not checked in a real browser.

### 1.5.1 — field picker and field labels

- `php -l` passed on all changed PHP files. `node --check` passed on `assets/js/admin.js`.
- Stubbed PHP test passed:
  - field list cleaning: strip tags, trim, drop empty keys, drop duplicates, keep order, fall back to key when label is empty
  - `normalize()` keeps labels and drops empty labels
  - auto-map headers use labels and fall back to keys
  - duplicate labels get `(key)` added
  - no labels: old behavior (field keys)
  - manual mapping source resolves to the value under the target header
- Local site with real CF7 data:
  - `get_form_fields('320')` returned 4 fields (`your-name`, `your-email`, `your-subject`, `your-message`).
  - `get_form_fields('321')` returned 23 fields.
  - `get_form_fields('999999')` returned none.
  - `wpsus_get_fields` AJAX with forms `320,321` returned 27 unique fields.
  - AJAX with a bad nonce returned `Security check failed...`.
  - Sync Rules page rendered with the new mapping dropdowns and no PHP error.
- Not viewed: the dropdown behavior in a browser (options loading, header auto-fill) was not seen live.
- Not tested live: Elementor Pro, WPForms, Gravity Forms, and Ninja Forms field lists, because those forms were not available on the test site.

### Earlier checks

- 1.4.9: logging throttle, formula escaping, AI endpoint checks, Service Account JSON hiding/keep/clear, OAuth email via userinfo, `WPSUS_LOG_KEY`, uninstall cleanup.
- Mapping/sheet behavior tested against a fake Sheets API: 17/17 passed.
- Real CF7 test earlier: form 320 via REST on `/contact-us/`; log row success. The sheet showed old data in row 1, so auto-map added new headers from column E onward.

## Known limits and untested items

| Item | Status |
| --- | --- |
| Real Google OAuth connect flow | Not tested. Test site used `http://`, and OAuth needs `https://` (or localhost). |
| Real browser form submission | Not tested. Forms were submitted through REST/scripts. |
| Live Apps Script behavior | Not tested with a real deployment. |
| Elementor, WPForms, Gravity Forms, Ninja Forms forms | Only code paths and stubs. No real submissions on the test site. |
| Admin UI in a browser | Not viewed for 1.5.0 and 1.5.1 changes. |
| Git push | Failed with HTTP 403: `Permission to thecodaksh/WP-Sheets-Universal-Sync.git denied to ShreeWebDev`. Needs collaborator access or the owner account. |

## Test site facts (local)

Do not store real credentials, real spreadsheet IDs, service account emails, Google Cloud project IDs, or personal form entries in these docs. Use placeholders such as `<service-account-email>`, `<google-cloud-project-id>`, and `<test-spreadsheet-id>`. Keep local site URLs and test data in your local environment only.

## How to run local checks

1. Syntax check all PHP files:

```bash
cd wp-content/plugins/wp-sheets-universal-sync
for f in $(find . -name '*.php' -not -path './.git/*'); do php -l "$f" || exit 1; done
node --check assets/js/admin.js
```

2. Load the admin Rules page through WordPress to catch PHP errors:

```php
$_SERVER['HTTP_HOST'] = 'your-local-site.test';
require '<wordpress-root>/wp-load.php';
wp_set_current_user( 1 );
$plugin = WPSUS_Plugin::instance();
$ref = new ReflectionProperty( 'WPSUS_Plugin', 'admin_ui' );
$ref->setAccessible( true );
$ui = $ref->getValue( $plugin );
$ui->render_rules_page();
```

Set the MySQL port for the Local site with `php -d mysqli.default_port=<mysql-port>`.

3. Test a real CF7 form through REST:

```
POST /wp-json/contact-form-7/v1/contact-forms/{id}/feedback
```

Form 321 needs required fields `course` and `mode` filled.

## Release steps

1. Bump the version in three places:
   - `wp-sheets-universal-sync.php` header `Version:` and `WPSUS_VERSION`
   - `readme.txt` `Stable tag:`
   - `readme.txt` new changelog block at the top of `== Changelog ==`
2. Update these docs if behavior changed.
3. Run the syntax checks.
4. Commit the changes.
5. Push to GitHub (blocked until access is fixed).
6. Build the release ZIP with the plugin folder at the top and no `.git`:

```php
$src  = 'C:/.../wp-content/plugins/wp-sheets-universal-sync';
$zipP = 'C:/.../wp-content/plugins/wp-sheets-universal-sync-1.6.0.zip';
$zip = new ZipArchive();
$zip->open( $zipP, ZipArchive::CREATE | ZipArchive::OVERWRITE );
// add files as wp-sheets-universal-sync/<relative path>, skip .git/.gitignore/.gitattributes
$zip->close();
```

Check: ZIP opens, top folder is `wp-sheets-universal-sync/`, header version matches, no `.git`, `assets/js/admin.js` and all providers are inside.

7. Install the ZIP on the live site through **Plugins > Add New > Upload Plugin**.
8. After install: check the plugin version, open Sync Rules, confirm old rules are there, and send one test row.
9. If using the tab feature, check a rule with `{form_title} ({form_id})` and the create-tab option on a copy of the sheet first.

## Version history (short)

| Version | Main changes |
| --- | --- |
| 1.0.0 | First release. |
| 1.1.0 | Help card, signed logs, system error logging, AI summary, stricter validation. |
| 1.2.0 | Setup Wizard (6 steps), split admin pages, new UI, mobile layout, relaunch button. |
| 1.3.0 | Google OAuth 2.0 connect, tokens, disconnect, OAuth log source. |
| 1.3.1 | Cleaner wizard connection step with method cards. |
| 1.3.2 | Block OAuth on `http://` sites with warning. |
| 1.3.3 | Clearer Apps Script open-spreadsheet errors and Help text. |
| 1.4.0 | Auto-detect active form plugin; active providers listed first. |
| 1.4.1 | Form ID picker from selected plugin. |
| 1.4.2 | Multi-select form picker (comma list). |
| 1.4.3 | Automatic field mapping (aligned rows), new checkbox. |
| 1.4.4 | Create Spreadsheet & Sheet card. |
| 1.4.5 | Sheet Columns card. |
| 1.4.6 | Multisite support and uninstall cleanup for all sites. |
| 1.4.7 | View / Clear / Download Sheet card. |
| 1.4.8 | Security: logged-out test-row block, log throttling, CSV formula escaping. |
| 1.4.9 | Security: system log throttling, webhook formula escaping, AI endpoint check, SA JSON hide, OAuth email via userinfo, `WPSUS_LOG_KEY`, uninstall cleanup. |
| 1.5.0 | Tab name placeholders `{form_title}` / `{form_id}`; create missing tab option; tab name cleaning. |
| 1.5.1 | Mapping field dropdown per form; header auto-fill with field label; auto-map uses field labels; providers send labels. |
| 1.6.0 | Logs list: status filter, search, paging (25/page), short sheet IDs, readable providers, expandable messages, sticky header, footer count. Table hover and polish. Rule option cards, mapping grid, numbered column cards, zebra sheet data table. |
| 1.6.1 | Rule cards: unique number badge (Rule 1, Rule 2, ...) and live summary (provider · forms · tab). |
| 1.6.2 | Sync Rules: Google spreadsheet picker and tab picker with manual fallback; Drive read-only scope added for OAuth and Service Account tokens. |
| 1.7.0 | Reliability: retry queue (5 min / 30 min / 2 h), Resend button on failed log rows, failure alert email setting, 429/5xx busy errors, 10-minute row 1 header cache, `queue_id` log column. |
| 1.8.0 | Setup ease: Service Account JSON quick start (wizard preselect), saved service account email with Copy email button, Google Cloud Setup Checklist card with direct links for all modes, Copy URI in OAuth checklists, Help mode links. |
| 1.9.0 | Row identity: stable row key per submission; rule lookup column (default `_wpsus_id`); upsert instead of duplicate append on retry/resend; update row on entry edit and delete row on entry delete (Gravity Forms hooks); retry queue job types sync/update/delete; clear log messages; column move fix. Automated PHPUnit suite added (170 tests, including the A to Z journey test). |

Full changelog is in `readme.txt`.
