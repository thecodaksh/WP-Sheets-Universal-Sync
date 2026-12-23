# File Map

Every file in `wp-content/plugins/wp-sheets-universal-sync/`.

## Root

| File | Role |
| --- | --- |
| `wp-sheets-universal-sync.php` | Plugin header, constants, requires, activation/deactivation hooks, bootstrap hooks. |
| `uninstall.php` | Removes options, transients, and the log table on delete. Runs for every site on multisite. |
| `readme.txt` | WordPress.org readme, FAQ, and full changelog. |
| `README.md` | Short GitHub readme. |
| `index.php` | Empty guard file ("Silence is golden"). |
| `docs/project/` | These project docs. |
| `phpunit.xml.dist` | PHPUnit 10 config: Unit and Integration test suites, bootstrap `tests/bootstrap.php`. |
| `composer.json` | Dev dependency `phpunit/phpunit ^10.5` and `test`, `test:unit`, `test:integration` scripts. |
| `.gitignore` | Ignores `/vendor/`, `.phpunit.result.cache`, `.phpunit.cache/`. |

## Tests

| File | Role |
| --- | --- |
| `tests/bootstrap.php` | Loads the local WordPress (`wp-load.php`), autoloads `WPSUS\Tests\*`, loads fake third-party classes, installs `FakeGoogle`. |
| `tests/Support/FakeGoogle.php` | In-memory fake for Google Sheets, Drive list, and OAuth token HTTP endpoints with failure injection and request log. |
| `tests/Support/TestCase.php` | Base class: safe option/log/queue/transient snapshots, fixtures, HTTP and mail interception, settings-error helpers. |
| `tests/Support/globals.php` | Fake `GFAPI`, `WPCF7_Submission`, `WPCF7_ContactForm`, `GFForms` guarded by `class_exists()`. |
| `tests/Unit/*.php` | Unit tests: row key, settings sanitizers, retry queue helpers, sync engine helpers, Google Sheets helpers, AI, provider base, licence wrapper. |
| `tests/Integration/*.php` | Integration tests: Google Sheets, sync engine, retry queue, entries data layer, provider hooks, logs + system log, admin UI, A to Z journey. |

## Assets

| File | Role |
| --- | --- |
| `assets/css/admin.css` | Styles for all admin pages and the wizard. Includes mapping row select/input sizing and the form picker. |
| `assets/js/admin.js` | Rule and mapping rows, form picker, field picker, header auto-fill, test row, create sheet, columns, sheet data, copy, connection panels. |
| `assets/index.php` | Empty guard. |
| `assets/css/index.php` | Empty guard. |
| `assets/js/index.php` | Empty guard. |

## Includes

| File | Role |
| --- | --- |
| `includes/interface-wpsus-form-provider.php` | Provider contract: `get_slug`, `get_label`, `is_available`, `register_hooks`, `get_forms`. |
| `includes/abstract-wpsus-provider.php` | Base class: `get_form_fields` default, `clean_field_list`, `normalize`, `stringify_value`, `current_page_url`. |
| `includes/class-wpsus-plugin.php` | Singleton bootstrap, activation, new-site setup, `maybe_upgrade`, deactivation. |
| `includes/class-wpsus-form-manager.php` | Registers providers, lists choices, detects active provider, `handle_submission`. |
| `includes/class-wpsus-sync-engine.php` | `process`, `process_update`, `process_delete`, `apply_rule`, `apply_delete`, `sync_to_rule`, `resolve_sheet_name`, `build_columns`, `resolve_value`. |
| `includes/class-wpsus-google-sheets.php` | Append row, aligned append, ensure sheet, create spreadsheet, add sheet, columns, sheet data, tokens, webhook, CSV helpers. |
| `includes/class-wpsus-google-oauth.php` | OAuth connect URL, callback, code exchange, token refresh, userinfo email, disconnect/revoke. |
| `includes/class-wpsus-settings.php` | Settings registration and sanitize, rule sanitize, POST actions (save rules, clear/verify logs), AJAX for test/create/columns/sheet data. |
| `includes/class-wpsus-admin-ui.php` | Menu pages, summaries, rules UI, settings cards, OAuth card, wizard, Help page, logs page, form/field AJAX. |
| `includes/class-wpsus-license.php` | Licence wrapper: default Free state, `plan()`, `is_pro()`, `features()`, `can()`, filter hooks for a licence provider later. |
| `includes/class-wpsus-entries.php` | Entries data layer: table, add, get, sync result updates, filtered list, counts, pruning. |
| `includes/class-wpsus-sync-log.php` | Log table, key, signing, add/prune, verify, queries, counts. |
| `includes/class-wpsus-system-log.php` | Mail, form, login, fatal error listeners; throttle; `wpsus_log_system_error`. |
| `includes/class-wpsus-ai.php` | AI settings, endpoint validation, summary request. |
| `includes/index.php` | Empty guard. |

## Providers

| File | Slug | Hook |
| --- | --- | --- |
| `includes/providers/class-wpsus-provider-cf7.php` | `cf7` | `wpcf7_mail_sent` |
| `includes/providers/class-wpsus-provider-elementor.php` | `elementor` | `elementor_pro/forms/new_record` |
| `includes/providers/class-wpsus-provider-wpforms.php` | `wpforms` | `wpforms_process_complete` |
| `includes/providers/class-wpsus-provider-gravityforms.php` | `gravityforms` | `gform_after_submission` |
| `includes/providers/class-wpsus-provider-ninjaforms.php` | `ninjaforms` | `ninja_forms_after_submission` |
| `includes/providers/index.php` | — | Empty guard. |

## Where to change common things

| Task | File |
| --- | --- |
| Add a new form plugin | New provider in `includes/providers/` + require in main file + add class name in `WPSUS_Form_Manager::register_default_providers()`. |
| Change rule fields or limits | `WPSUS_Settings::sanitize_rules()`. |
| Change header order or extra columns | `WPSUS_Sync_Engine::build_columns()`. |
| Change tab name rules | `WPSUS_Sync_Engine::resolve_sheet_name()`. |
| Change header matching / append | `WPSUS_Google_Sheets::aligned_append_step()`. |
| Change API error text | `WPSUS_Google_Sheets::sheets_api_error()` and the append methods. |
| Change webhook payload | `WPSUS_Google_Sheets::append_row_webhook()`. |
| Change admin rule form HTML | `WPSUS_Admin_UI::render_rule()` and `render_map_row()`. |
| Change field picker behavior | `assets/js/admin.js` `fillFieldSelects()` and `ajax_get_fields()` in Admin UI. |
| Change log fields or signing | `WPSUS_Sync_Log`. |
| Change error listeners | `WPSUS_System_Log::init()`. |
| Change AI prompt or limits | `WPSUS_AI::summarize()`. |
