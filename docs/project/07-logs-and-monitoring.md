# Logs and Monitoring

Classes: `WPSUS_Sync_Log` (storage, signatures, queries) and `WPSUS_System_Log` (site error listeners).

## Log table

Table: `{prefix}wpsus_logs`, created by `WPSUS_Sync_Log::create_table()` with `dbDelta()`.
DB version option: `wpsus_db_version` = `1.2.0`.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | bigint unsigned, auto increment | Primary key |
| `source` | varchar(20) | Default `sheets` |
| `form_provider` | varchar(50) | e.g. `cf7`, `test`, `google_sheets`, `security` |
| `form_id` | varchar(100) | Form ID or short key |
| `form_title` | varchar(255) | Form title or event title |
| `spreadsheet_id` | varchar(255) | Target spreadsheet |
| `sheet_name` | varchar(255) | Target tab |
| `status` | varchar(20) | `success` or `failed` |
| `message` | text | Readable message |
| `queue_id` | bigint unsigned | 0, or the retry queue row ID for failed sheet rows |
| `hash` | varchar(64) | HMAC-SHA256 signature |
| `created_at` | datetime | UTC |

Indexes: `status`, `source`, `created_at`.

## Sources

| Slug | Admin label | Written by |
| --- | --- | --- |
| `sheets` | Google Sheets | Rule sync success and failure |
| `forms` | Forms | Form validation failures, CF7 mail failure |
| `smtp` | Email / SMTP | `wp_mail_failed` |
| `plugin` | Plugin | Fatal PHP errors in this plugin, external helper |
| `ai` | AI | AI request failures |
| `google` | Google OAuth | OAuth events, create sheet, add tab, clear sheet |
| `security` | Security | Blocked AJAX requests, failed logins |
| `wordpress` | WordPress | WordPress-level events |
| `test` | Test | Test row results |

## Signatures

- Each row is signed with HMAC-SHA256 (`hash_hmac`) over its key fields.
- The key is 64 hex characters (32 random bytes) made with `random_bytes()`, stored in the non-autoloaded option `wpsus_log_key`.
- If `WPSUS_LOG_KEY` is defined in `wp-config.php`, that value is used instead and no key is stored in the database.
- The key is never printed in admin screens or logs.
- **Verify logs** on the Logs page recomputes hashes and reports total, valid, and invalid rows.
- Rows from before version 1.1.0 get hashes backfilled on upgrade (`maybe_upgrade()`).
- Old test rows (`form_provider = test`, `source = sheets`) are moved to source `test` on upgrade.
- Clearing logs deletes the rows.

## Retention

`WPSUS_Sync_Log::add()` keeps at most `MAX_ROWS = 2000` rows and prunes the oldest rows after insert.

## Throttling

Throttle values are short-lived transients (60 seconds):

| Event | Transient prefix | Key | Limit |
| --- | --- | --- | --- |
| System log entry | `wpsus_syslog_t_` | md5(source + provider + IP) | 1 row per minute per IP, source, and provider |
| Failed login | `wpsus_login_fail_t_` | md5(IP) | 1 row per minute per IP |
| Form/sync log rows | `wpsus_log_t_` | md5 of row identity | Repeated identical events are limited (see `WPSUS_Sync_Log::add()`) |

## System log listeners (`WPSUS_System_Log`)

`WPSUS_Plugin::maybe_upgrade()` calls `WPSUS_System_Log::init()` on each request. Listeners are read-only: they never change form behavior.

| Hook | Handler | Source / provider | Logged when |
| --- | --- | --- | --- |
| `wp_mail_failed` | `on_mail_failed` | `smtp` / `smtp` | Any `wp_mail()` failure from any plugin |
| `wp_login_failed` | `on_login_failed` | `security` / `wordpress` | Failed WordPress login |
| `wpcf7_submit` | `on_cf7_submit` | `forms` / `cf7` | CF7 result status is not `mail_sent`; includes up to 10 invalid field reasons |
| `wpcf7_mail_failed` | `on_cf7_mail_failed` | `forms` / `cf7` | CF7 could not send its email |
| `elementor_pro/forms/validation` | `on_elementor_validation` | `forms` / `elementor` | Validation errors exist |
| `wpforms_process_errors` | `on_wpforms_errors` | `forms` / `wpforms` | Field error messages exist |
| `gform_validation` (filter) | `on_gform_validation` | `forms` / `gravityforms` | `is_valid` is false; always returns the result unchanged |
| `shutdown` | `on_shutdown` | `plugin` / `plugin` | Last PHP error is fatal and mentions this plugin |

Messages are cleaned with `wp_strip_all_tags` and cut to 1900 characters. Empty messages become `Unknown error.`

### Custom error logging

Any code can write a system error row:

```php
do_action( 'wpsus_log_system_error', $message, $source, $provider, $title );
```

Defaults: `source = plugin`, `provider = ''`, `title = External error`.

## Viewing logs

**Sheets Sync > Sync Logs** (`admin.php?page=wpsus-logs`):

- Shows rows newest first, 25 per page, with numbered pages and Prev / Next links.
- Source filter pills with per-source counts, status tabs (All statuses / Success / Failed), and a search box. Search matches form title, form ID, provider, sheet name, spreadsheet ID, and message.
- Filters and search stay in the URL (`source`, `status`, `s`, `paged`) and stay when you change page.
- Buttons: **Verify signatures** and **Clear Logs** (with confirmation), at the top of the list card.
- Table header stays visible while the list scrolls. Provider slugs show as readable names. The Sheet column shows the tab name and a short Spreadsheet ID; hover shows the full ID.
- Long messages show a short preview; click to open the full text.
- When no row matches, an empty state appears with a Reset filters link.

Data helpers in `WPSUS_Sync_Log`:

- `get_logs($limit = 200, $source = '', $status = '', $search = '', $offset = 0)` returns rows newest first. `$status` accepts `success` or `failed`. Unknown sources or statuses are ignored.
- `count_logs($source = '', $status = '', $search = '')` returns the number of rows for the same filters. Used for totals, page count, and status tab counts.
- `get_summary_counts()` and `count_by_source()` feed the Summary page cards and the source pills.
- Search uses `$wpdb->esc_like()` and prepared statements, so `%` and quotes are literal text. Search text is cut to 100 characters.

## Retry queue and failure alerts

Class: `WPSUS_Retry_Queue` (`includes/class-wpsus-retry-queue.php`). Table: `{prefix}wpsus_queue`. DB option: `wpsus_queue_db_version` = `1.0.0`.

When a rule sync fails in `WPSUS_Sync_Engine::sync_to_rule()`:

1. `WPSUS_Retry_Queue::enqueue()` saves the rule snapshot and the full normalized submission as JSON (`payload`), with `status = pending`, `attempts = 1`, `max_attempts = 4`.
2. A failed log row is written with `queue_id` set, and the message gets "Retry 1 of 3 is scheduled at <site time>."
3. An alert email is sent when `email_alerts` is on (see below).

Cron: the hook `wpsus_retry_event` runs every 5 minutes (`wpsus_five_minutes` schedule, added by the plugin). `process_due()` tries up to 20 pending rows whose `next_attempt_at` is now or in the past.

Retry timeline (`backoff()`):

| Attempt | When | Result |
| --- | --- | --- |
| First try | on form submit | inline; on failure the row is queued |
| Retry 1 | 5 minutes later | `attempts = 2`; failure waits 30 minutes |
| Retry 2 | 30 minutes after retry 1 | `attempts = 3`; failure waits 2 hours |
| Retry 3 | 2 hours after retry 2 | `attempts = 4`; failure is final: `status = failed`, alert email, Resend offered |

Each retry calls `WPSUS_Sync_Engine::apply_rule()` (no logging inside) and writes a log row with the same `queue_id`. Success marks the queue row `done`. Before each retry, `resolve_rule()` uses the current matching rule (same provider, raw tab pattern, and form match) when it still exists, so fixing a Spreadsheet ID, tab pattern, or mapping in the rule is used on the next try. If no current rule matches, the saved rule snapshot is used.

Resend (Sync Logs): POST `wpsus_resend_row` + `wpsus_resend_row_nonce`. `WPSUS_Retry_Queue::resend()` resets `attempts` to 0 and tries now. If it fails, the row is back to `pending` with a 5-minute wait and a fresh set of 3 retries. Resend on a `done` row returns `wpsus_queue_done`; a missing row returns `wpsus_queue_missing`; a failed try returns `wpsus_retry_pending` or `wpsus_retry_failed`.

Alert email (`maybe_send_alert()`): sent when `email_alerts` is on. Recipient = `alert_email` or the site `admin_email` when blank. Sent on first failure and on final failure (not on intermediate retries). Throttled by the `wpsus_alert_t_` + md5(recipient) transient for 1 hour. The email has the site, form, tab, Spreadsheet ID, error, retry status, time, and a link to `page=wpsus-logs&status=failed`. Sending uses `wp_mail()`; a mail failure is logged by the existing `wp_mail_failed` listener.

Pruning: `prune()` runs about once in 50 enqueues. It deletes finished rows older than 7 days, and keeps the table under `MAX_ROWS = 2000` by deleting the oldest finished rows. Pending rows are never deleted by pruning.

## What is not logged

- Successful email sends, successful logins, and normal form submissions without sync rows.
- Form values are not written to logs. Logs contain status, IDs, headers, and error text only.
- The AI API key, Service Account JSON, OAuth tokens, and log signing key are never logged or shown.
