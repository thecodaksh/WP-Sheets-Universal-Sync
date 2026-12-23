# Data Model and Hooks

## Options

| Option | Autoload | Shape | Purpose |
| --- | --- | --- | --- |
| `wpsus_settings` | yes (default add) | `{connection_mode, webhook_url, service_account_json, oauth_client_id, oauth_client_secret, email_alerts, alert_email}` | Connection and failure alerts |
| `wpsus_rules` | no | Array of rule arrays (see below) | Sync rules |
| `wpsus_ai` | yes (default add) | `{enabled, endpoint, model, api_key}` | AI summary |
| `wpsus_wizard` | no | `{completed: 0\|1, step: 1..6}` | Wizard state |
| `wpsus_db_version` | no | `1.2.0` | Log table version |
| `wpsus_queue_db_version` | no | `1.0.0` | Retry queue table version |
| `wpsus_entries_db_version` | no | `1.0.0` | Entries table version |
| `wpsus_log_key` | no | 64 hex chars | Log signing key (skipped when `WPSUS_LOG_KEY` is set) |
| `wpsus_oauth` | no | `{access_token, expires_at, refresh_token, email, connected_at}` | Google OAuth tokens |

### Rule shape

```php
[
  'enabled'             => 1,
  'provider'            => 'cf7',              // provider slug
  'form_id'             => '320,321',           // '*' or comma list
  'spreadsheet_id'      => '1AbC...',           // 10-200 chars A-Za-z0-9_-
  'sheet_name'          => '{form_title} ({form_id})',
  'mapping'             => [ [ 'source' => 'your-name', 'target' => 'Name' ] ],
  'auto_map'            => 1,
  'lookup_column'       => '_wpsus_id',          // '' = append only (API modes)
  'auto_create_tab'     => 0,
  'include_timestamp'   => 0,
  'include_page_url'    => 0,
  'include_form_source' => 0,
  'include_ai_summary'  => 0,
]
```

### AI defaults

`enabled = 0`, `endpoint = https://api.openai.com/v1/chat/completions`, `model = gpt-4o-mini`, `api_key = ''`.
AI is ready when `enabled` is set and endpoint, model, and key are non-empty. The endpoint must pass the public `https://` check.

### Submission shape

`form_provider`, `form_id`, `form_title`, `submitted_at` (UTC ISO), `page_url`, `fields`, `field_labels`, plus `entry_id` (form plugin entry ID, may be empty) and `row_id` (the stable row key, added before the first try and kept in the retry payload).

### Row key and lookup helpers

- `WPSUS_Sync_Engine::build_row_key($submission)` — `<provider>-<form_id>-<entry_id>` or a 16-char hash without an entry ID.
- `WPSUS_Settings::rule_lookup_column($rule)` — returns the rule lookup column; `_wpsus_id` when the key is absent, empty string = off.
- `WPSUS_Sync_Engine::process_update($provider, $submission)` — update matching rows only (never append).
- `WPSUS_Sync_Engine::process_delete($provider, $submission)` — delete matching rows.

### Connection defaults

`connection_mode = webhook`, all other fields empty, `email_alerts = 0`, `alert_email = ''` (blank means site `admin_email`).
The Setup Wizard shows Service Account JSON as the quick start and preselects it on a fresh setup when no connection details are saved yet.
Connection is ready when:

- `webhook`: webhook URL is non-empty.
- `service_account`: Service Account JSON is non-empty.
- `oauth`: `WPSUS_Google_OAuth::is_connected()` (refresh token saved).

## Transients

| Prefix | Set by | TTL | Purpose |
| --- | --- | --- | --- |
| `wpsus_sa_token_` + md5(JSON) | Service Account token | expires_in - 60 (60–3500 s) | Access token cache |
| `wpsus_oauth_state_` | OAuth authorize | 10 min | CSRF state |
| `wpsus_oauth_notice_` | OAuth callback | short | One-time admin notice |
| `wpsus_log_t_` | `WPSUS_Sync_Log::add()` | 60 s | Sync log throttle |
| `wpsus_syslog_t_` | `WPSUS_System_Log::add()` | 60 s | System log throttle |
| `wpsus_login_fail_t_` | `on_login_failed()` | 60 s | Failed login throttle |
| `wpsus_wizard_err_` | Wizard handler | short | Carry wizard errors to next request |
| `wpsus_headers_` + md5(spreadsheet ID + tab) | `get_header_row()` with cache | 600 s | Row 1 header cache for sync writes |
| `wpsus_alert_t_` + md5(recipient) | `WPSUS_Retry_Queue::maybe_send_alert()` | 1 h | Failure alert throttle |
| `wpsus_resend_msg_` + user ID | Resend POST handler | 60 s | Resend result notice on Sync Logs |

## Database table

`{prefix}wpsus_logs` — see [07-logs-and-monitoring.md](07-logs-and-monitoring.md) for columns and indexes.
Created on activation and checked on version change (`WPSUS_Sync_Log::maybe_upgrade()`).

`{prefix}wpsus_queue` — retry queue. Columns: `id`, `provider`, `form_id`, `form_title`, `spreadsheet_id`, `sheet_name`, `payload` (JSON of `{rule, submission, op}` where `op` is `sync`, `update` or `delete`; old rows without `op` run as `sync`), `status` (`pending` / `done` / `failed`), `attempts`, `max_attempts`, `next_attempt_at` (UTC), `last_error`, `created_at`, `updated_at` (UTC).
Created by `WPSUS_Retry_Queue::create_table()` on activation and on version change (`maybe_upgrade()`). See [07-logs-and-monitoring.md](07-logs-and-monitoring.md).

`{prefix}wpsus_entries` — entries data layer (Phase 0). Columns: `id`, `provider`, `form_id`, `form_title`, `entry_id`, `row_key` (stable row key), `page_url`, `fields` (JSON of field values), `field_labels` (JSON of field labels), `submitted_at` (UTC), `status` (`pending` / `synced` / `failed`), `message` (first sync error, empty when synced), `rules_total`, `rules_failed`, `created_at`, `updated_at` (UTC).
Read helpers used by the Pro add-on Entries page: `get_entries()`, `count_entries()`, `get_forms()` (distinct provider + form with entry count, newest activity first), `count_by_status()`.
Created by `WPSUS_Entries::create_table()` on activation and on version change (`maybe_upgrade()`). The sync engine saves one row for every submission that matches at least one enabled rule (`WPSUS_Entries::add()`), before the first send. `record_sync()` sets the status after the first try. A successful retry or Resend calls `record_retry_success()`; the entry becomes `synced` when no failed rules remain. Field values are cleaned, each value is capped at 5000 characters, and at most 200 fields are kept per entry. Rows stay on the site, are capped at the newest 5000 rows (filter `wpsus_entries_max_rows`), and are removed on uninstall. Free plugin: storage and reads only, no lock.

## Constants

| Constant | Set where | Value |
| --- | --- | --- |
| `WPSUS_VERSION` | plugin main file | `1.9.0` |
| `WPSUS_PLUGIN_FILE` | plugin main file | plugin main file path |
| `WPSUS_PLUGIN_DIR` | plugin main file | plugin folder path with trailing slash |
| `WPSUS_PLUGIN_URL` | plugin main file | plugin folder URL with trailing slash |
| `WPSUS_LOG_KEY` | user in `wp-config.php` (optional) | log signing key |

## Public hooks

### `wpsus_register_providers` (action)

Fires in `WPSUS_Form_Manager::register_default_providers()` after the five built-in providers are added.
Receives the manager. Add-ons can register more providers:

```php
add_action( 'wpsus_register_providers', function ( $manager ) {
    $manager->add_provider( new My_Custom_Provider() );
} );
```

`add_provider()` requires an object that implements `WPSUS_Form_Provider_Interface` (`get_slug`, `get_label`, `is_available`, `register_hooks`, `get_forms`).

Optional method for the field picker: `get_form_fields( $form_id )` returning `[ [ 'key' => ..., 'label' => ... ], ... ]`. If the method is missing, the field picker shows no fields for that provider.

To send rows with labels, extend `WPSUS_Abstract_Provider` and call:

```php
$this->normalize( $form_id, $form_title, $fields, $page_url = '', $labels = array() )
```

### `wpsus_log_system_error` (action)

```php
do_action( 'wpsus_log_system_error', $message, $source = 'plugin', $provider = '', $title = '' );
```

Writes one failed row to Sync Logs through `WPSUS_System_Log::log_external()`. Throttled.

### Licence filters (Phase 0, no network calls)

`WPSUS_License` is Free by default. It makes no network calls, caches nothing, and nothing in the Free plugin uses `can()` to hide a screen.

- `wpsus_license_state` (filter) — receives `{plan, features, expires_at, source}` and returns the same keys, plus an optional `is_pro` override. Default: `plan = free`, `features = []`, `expires_at = 0`, `source = free`. `is_pro` is derived from the plan (a paid plan is Pro) unless the returned array sets `is_pro` itself. Plans: `free`, `pro`, `agency`; other values become `free`. An `expires_at` in the past turns the site back to `free`. `features` lists single Pro feature slugs and is dropped when the plan is not active. Empty `features` with a paid plan means all Pro features. A Freemius build can hook here later.
- `wpsus_license_pro_features` (filter) — Pro feature slugs. Defaults: `oauth_one_click`, `two_way_sync`, `entries_page`, `conditional_logic`, `woocommerce_sync`, `extra_providers`, `log_export`, `priority_support`. A Pro add-on can add its own. Retry queue, failure alerts, own-app OAuth, and sheet tools are free and have no Pro slug.
- `wpsus_license_can` (filter) — `(bool $allowed, string $feature, array $state)`. `WPSUS_License::can( $feature )` returns true for every slug that is not a Pro feature. A Pro feature needs an active paid plan and, when the plan lists single features, its place in that list.
- `wpsus_entries_max_rows` (filter) — Entries row cap for pruning. Default `5000`.

## WordPress hooks used by the plugin

| Hook | Callback | Where |
| --- | --- | --- |
| `plugins_loaded` (5) | `WPSUS_Plugin::maybe_upgrade` | main file |
| `plugins_loaded` | `WPSUS_Plugin::instance` | main file |
| `activate_WPSUS_PLUGIN_FILE` | `WPSUS_Plugin::activate` | main file |
| `deactivate_WPSUS_PLUGIN_FILE` | `WPSUS_Plugin::deactivate` | main file |
| `wp_initialize_site` (20) | `WPSUS_Plugin::activate_new_site` | main file |
| `admin_menu` | `WPSUS_Admin_UI::add_menu_pages` | Admin UI |
| `admin_enqueue_scripts` | `WPSUS_Admin_UI::enqueue_assets` | Admin UI |
| `admin_init` | `handle_wizard_post`, `handle_oauth_actions`, `handle_relaunch`, `maybe_redirect_to_wizard` (30) | Admin UI |
| `admin_init` | `register_settings`, `handle_post_actions` | Settings |
| `admin_init` | `WPSUS_Google_OAuth::handle_callback` | OAuth |
| `wp_ajax_wpsus_get_forms` | `ajax_get_forms` | Admin UI |
| `wp_ajax_wpsus_get_fields` | `ajax_get_fields` | Admin UI |
| `wp_ajax_wpsus_send_test` | `ajax_send_test` | Settings |
| `wp_ajax_wpsus_create_sheet` | `ajax_create_sheet` | Settings |
| `wp_ajax_wpsus_columns` | `ajax_columns` | Settings |
| `wp_ajax_wpsus_sheet_data` | `ajax_sheet_data` | Settings |
| `wpsus_retry_event` (cron, every 5 min) | `WPSUS_Retry_Queue::process_due` | Retry queue |
| `cron_schedules` (filter) | `WPSUS_Retry_Queue::add_schedule` | Retry queue |

Form provider hooks and system log hooks are listed in [04-form-providers.md](04-form-providers.md) and [07-logs-and-monitoring.md](07-logs-and-monitoring.md).

### Extension actions

- `wpsus_logs_page_actions` (action) — fires in the Sync Logs page action row, after the Verify signatures and Clear Logs buttons. Use it to add extra buttons (for example, the Pro add-on's Log CSV export). The hook gets no arguments; read the current page filters from `$_GET` (`source`, `status`, `s`).

## Multisite behavior

- Each site has its own options, log table, and wizard state.
- Network activation loops over every existing site and runs the activation setup.
- A new site created after network activation gets the setup on `wp_initialize_site`.
- Uninstall loops over every site and removes data.

## Class reference

| Class | File | Responsibility |
| --- | --- | --- |
| `WPSUS_Plugin` | `class-wpsus-plugin.php` | Bootstrap, activation, upgrade, deactivation |
| `WPSUS_Form_Manager` | `class-wpsus-form-manager.php` | Holds providers, detects active plugin, routes submissions |
| `WPSUS_Sync_Engine` | `class-wpsus-sync-engine.php` | Matches rules, builds columns, resolves tab names, calls Sheets, logs |
| `WPSUS_Google_Sheets` | `class-wpsus-google-sheets.php` | Append, ensure tab, sheet tools, tokens |
| `WPSUS_Google_OAuth` | `class-wpsus-google-oauth.php` | OAuth connect, callback, token refresh, disconnect |
| `WPSUS_Settings` | `class-wpsus-settings.php` | Settings API, rule sanitize, POST actions, tool AJAX |
| `WPSUS_Admin_UI` | `class-wpsus-admin-ui.php` | Pages, wizard, OAuth UI, form/field pickers |
| `WPSUS_Sync_Log` | `class-wpsus-sync-log.php` | Log table, signatures, queries, pruning |
| `WPSUS_System_Log` | `class-wpsus-system-log.php` | Error listeners and throttling |
| `WPSUS_AI` | `class-wpsus-ai.php` | AI settings, endpoint check, summary request |
| `WPSUS_Retry_Queue` | `class-wpsus-retry-queue.php` | Failed-row queue, retries, Resend, failure alert emails |
| `WPSUS_License` | `class-wpsus-license.php` | Licence state wrapper: Free by default, `can()`, filter hooks for Freemius later |
| `WPSUS_Entries` | `class-wpsus-entries.php` | Entries table: add, get, sync status updates, filtered list, counts, pruning |
