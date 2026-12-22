# Security

This file lists the protections in the plugin and where they live.

## Access control

- Every admin page checks `current_user_can('manage_options')`.
- Every AJAX handler checks the nonce `wpsus_admin_nonce` with `check_ajax_referer(..., false)`, then `manage_options`. Failures return HTTP 403 JSON.
- Every POST action checks a nonce (rules, clear logs, verify logs, OAuth connect/disconnect, wizard steps) and `manage_options`.
- OAuth callback checks a random `state` value stored in a 10-minute transient before exchanging the code.
- Blocked requests to sheet-tool AJAX handlers write a `security` log row. Logged-out test-row requests do not write log rows, so anyone can not flood the log.
- No public REST routes. Only `wp_ajax_` hooks exist; they require a logged-in user with the capability.

## Input cleaning and output escaping

- Rules are cleaned in `WPSUS_Settings::sanitize_rules()`:
  - Provider must be a known slug.
  - Spreadsheet ID must match `^[A-Za-z0-9_-]{10,200}$`.
  - Form ID allows only `A-Za-z0-9_*, space -`, max 100 chars.
  - Tab name max 100 chars; mapping source and target max 100 chars each; max 100 mapping rows.
- Connection settings are cleaned in `sanitize_settings()`. Invalid new values never replace a valid saved value.
- Admin output uses `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`.
- Admin JS builds options and table cells with DOM text (`new Option`, `textContent`), not HTML strings from server data.
- Log messages are cleaned with `wp_strip_all_tags` and cut to 1900 chars.
- Form values are cleaned in the provider `normalize()` with `wp_strip_all_tags`, `esc_url_raw` for URLs, and `trim`.

## Formula injection protection

- **Webhook mode:** `escape_formula_value()` adds a leading apostrophe to values that start with `=`, `+`, `-`, `@`, tab, or carriage return.
- **Apps Script (Help page):** new rows are written with `setNumberFormat('@')` and `setValues()`, so text stays text.
- **CSV download:** `escape_csv_cell()` adds a leading apostrophe to cells that start with `=`, `+`, `-`, `@`, tab, or carriage return.
- **Google Sheets API:** rows use `valueInputOption=RAW`, so Google does not evaluate values as formulas.

## Server-side request protection

- **Webhook URL:** must match `https://script.google.com/macros/s/<deployment>/exec`. No other host or scheme is accepted.
- **Service Account token URI:** must be `https://` and on `oauth2.googleapis.com`, `www.googleapis.com`, or `accounts.google.com`.
- **AI endpoint:** must be `https://`, pass `wp_http_validate_url()`, resolve to a public IP, and not be loopback, private, link-local (`169.254.x.x`, cloud metadata), or reserved.
- **AI request:** uses the WordPress safe HTTP API and does not follow redirects.
- All Google requests use `sslverify => true`.
- OAuth is blocked on plain `http://` sites (a warning is shown), because Google requires `https://` redirect URLs (`http://localhost` is allowed).

## Secret handling

| Secret | Storage | Shown in admin? |
| --- | --- | --- |
| OAuth Client Secret | `wpsus_settings` | No. Blank field keeps the saved value. |
| OAuth access and refresh tokens | `wpsus_oauth` (not autoloaded) | No |
| Service Account JSON | `wpsus_settings` | No. Blank field keeps the saved key. Checkbox removes it. |
| AI API key | `wpsus_ai` | No. Blank field keeps the saved key. Checkbox removes it. |
| Log signing key | `wpsus_log_key` or `WPSUS_LOG_KEY` | No |

The Service Account JSON is not printed back into Settings or wizard HTML.
The connected Google account email comes from Google's userinfo endpoint with the new access token, not from an unverified token claim.
Elementor form data is decoded with `json_decode` only. The plugin does not unserialize PHP objects from post meta.

## Log integrity

- Each log row has an HMAC-SHA256 signature. Changes to rows are detected by **Verify logs**.
- `WPSUS_LOG_KEY` in `wp-config.php` keeps the key outside the database.
- Log rows are throttled per IP, source, and provider to stop log flooding.
- System log listeners catch errors and never throw or change form behavior.

## Failure safety

- Every form provider hook is wrapped in `try/catch (Throwable)`. A sync error never breaks the form submission for the visitor.
- Every admin JS request handles network errors and shows a message.
- Disabled or invalid rules are skipped, not executed.
- The AI summary is optional. If it fails, the cell stays empty and the row is still written.

## Uninstall

`uninstall.php` runs only when the plugin is deleted from the Plugins page:

- Deletes options: `wpsus_settings`, `wpsus_rules`, `wpsus_ai`, `wpsus_wizard`, `wpsus_db_version`, `wpsus_log_key`, `wpsus_oauth`.
- Deletes transients with prefixes: `wpsus_sa_token_`, `wpsus_oauth_state_`, `wpsus_oauth_notice_`, `wpsus_log_t_`, `wpsus_syslog_t_`, `wpsus_login_fail_t_`, `wpsus_wizard_err_`, `wpsus_headers_`, `wpsus_alert_t_`, `wpsus_resend_msg_`.
- Clears the `wpsus_retry_event` cron event.
- Drops the `{prefix}wpsus_logs` and `{prefix}wpsus_queue` tables.
- On multisite, runs for every site.

## Known limits

- Secrets in `wp_options` are stored as plain text in the database, like most WordPress plugins. Protect the database and restrict `manage_options`.
- The log signing key protects against undetected edits, not against someone who can read the database and the key.
- Rate limiting uses transients. Sites with no object cache rely on the database.
