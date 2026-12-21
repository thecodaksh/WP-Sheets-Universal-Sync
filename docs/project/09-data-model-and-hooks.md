# Data Model and Hooks

## Options

| Option | Autoload | Shape | Purpose |
| --- | --- | --- | --- |
| `wpsus_settings` | yes (default add) | `{connection_mode, webhook_url, service_account_json, oauth_client_id, oauth_client_secret}` | Connection |
| `wpsus_rules` | no | Array of rule arrays (see below) | Sync rules |
| `wpsus_ai` | yes (default add) | `{enabled, endpoint, model, api_key}` | AI summary |
| `wpsus_wizard` | no | `{completed: 0\|1, step: 1..6}` | Wizard state |
| `wpsus_db_version` | no | `1.1.0` | Log table version |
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

### Connection defaults

`connection_mode = webhook`, all other fields empty.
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

## Database table

`{prefix}wpsus_logs` — see [07-logs-and-monitoring.md](07-logs-and-monitoring.md) for columns and indexes.
Created on activation and checked on version change (`WPSUS_Sync_Log::maybe_upgrade()`).

## Constants

| Constant | Set where | Value |
| --- | --- | --- |
| `WPSUS_VERSION` | plugin main file | `1.5.1` |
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

Form provider hooks and system log hooks are listed in [04-form-providers.md](04-form-providers.md) and [07-logs-and-monitoring.md](07-logs-and-monitoring.md).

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
