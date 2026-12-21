# Testing and Release

## What was checked (up to 1.6.0)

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
- Real test on a local WordPress site (Service Account mode, real spreadsheet):
  - Rule: provider `cf7`, form IDs `320,321`, tab name `{form_title} ({form_id})`, `auto_create_tab` on, `auto_map` on, timestamp/page URL/form source on.
  - Submitted CF7 form 320 via its REST feedback route. Result: `mail_sent`. Tab `Contact form 1 (320)` was created with headers `Submitted At`, `Page URL`, `Form Source`, `your-name`, `your-email`, `your-subject`, `your-message` and one data row. Log row success.
  - Submitted CF7 form 321 the same way. Result: `mail_sent`. Tab `admission-form (321)` was created with 26 headers (3 extra + 23 form fields) and one data row. Log row success.
  - Earlier failed attempts (wrong spreadsheet ID typed in the test script, missing required CF7 fields) left failed log rows and were not deleted.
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

- Site URL: `http://aishabai-college-of-education.local`
- Mode: `service_account`
- Service account: `fgc-app@sopariwala-vms.iam.gserviceaccount.com`, project `sopariwala-vms`
- Test spreadsheet ID: `1rZ-1r49VyDc8hxYgdMAm3G2vucJ-Xp5cny-zjuct9P0` (44 characters, note `Xp5`)
- Rules after tests: 3 rules, all to `Sheet1` (cf7 `*`; elementor `*`; elementor `300,319`)
- CF7 forms: 320 "Contact form 1" (page `/contact-us/`, ID 93); 321 "admission-form" (page ID 295)
- The real sheet still has test tabs `Contact form 1 (320)` and `admission-form (321)` and old `Sheet1` rows. Delete them if not needed.
- Active plugins on test site: all-in-one-wp-migration-unlimited-main, contact-form-7, elementor, my-advanced-formkit, popup-builder, post-smtp, wp-sheets-universal-sync. Elementor Pro is not active.

## How to run local checks

1. Syntax check all PHP files:

```bash
cd wp-content/plugins/wp-sheets-universal-sync
for f in $(find . -name '*.php' -not -path './.git/*'); do php -l "$f" || exit 1; done
node --check assets/js/admin.js
```

2. Load the admin Rules page through WordPress to catch PHP errors:

```php
$_SERVER['HTTP_HOST'] = 'aishabai-college-of-education.local';
require 'C:/Users/web/Local Sites/aishabai-college-of-education/app/public/wp-load.php';
wp_set_current_user( 1 );
$plugin = WPSUS_Plugin::instance();
$ref = new ReflectionProperty( 'WPSUS_Plugin', 'admin_ui' );
$ref->setAccessible( true );
$ui = $ref->getValue( $plugin );
$ui->render_rules_page();
```

Set the MySQL port for the Local site with `php -d mysqli.default_port=10011`.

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

Full changelog is in `readme.txt`.
