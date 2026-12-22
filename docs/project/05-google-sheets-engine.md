# Google Sheets Engine

Class: `WPSUS_Google_Sheets` in `includes/class-wpsus-google-sheets.php`.

It sends rows to Google in one of three modes and runs the sheet tools on the Settings page.

## Constants

| Constant | Value |
| --- | --- |
| `SHEETS_SCOPE` | `https://www.googleapis.com/auth/spreadsheets` |
| `DEFAULT_TOKEN_URI` | `https://oauth2.googleapis.com/token` |
| `DRIVE_SCOPE` | `https://www.googleapis.com/auth/drive.metadata.readonly` |
| `TOKEN_TRANSIENT` | prefix for cached Service Account tokens (`wpsus_sa_token_` + md5 of JSON + scopes) |
| `HEADER_TRANSIENT` | prefix for cached row 1 headers (`wpsus_headers_` + md5 of spreadsheet ID + tab) |
| `HEADER_TTL` | `600` seconds (10 minutes) |
| `PREVIEW_ROWS` | `500` rows for view/download |

## Append entry points

| Method | Use |
| --- | --- |
| `append_row($spreadsheet_id, $sheet_name, $values, $extra = [], $create_missing = false)` | No auto-map. API mode sends values as-is. Webhook sends values. |
| `append_aligned_row($spreadsheet_id, $sheet_name, $headers, $values, $extra = [], $create_missing = false)` | Auto-map. API mode aligns by row 1 headers. Webhook falls back to `append_row_webhook()`. |
| `upsert_aligned_row($spreadsheet_id, $sheet_name, $headers, $values, $row_key, $lookup_column, $create_missing = false)` | API modes. Update the row with this lookup key, or append when missing. Returns `{action: 'appended'|'updated', row?}`. |
| `update_row_by_key($spreadsheet_id, $sheet_name, $lookup_column, $row_key, $headers, $values)` | API modes. Update an existing row only. Returns `{action: 'updated'|'not_found', row?}`. Never appends. |
| `delete_row_by_key($spreadsheet_id, $sheet_name, $lookup_column, $row_key)` | API modes. Delete the matching row. Returns `{action: 'deleted'|'not_found', row?}`. |

In API modes, both methods:

1. Validate the spreadsheet ID against `^[A-Za-z0-9_-]{10,200}$`.
2. If `$create_missing` is true, call `ensure_sheet()` first.
3. Get an access token.
4. Run the request.
5. If the result is `wpsus_api_unauthorized` (HTTP 401), force a token refresh and retry once.

## Aligned append flow (API modes)

`aligned_append_step($token, $spreadsheet_id, $sheet_name, $headers, $values)`:

1. Build a map of `normalized header => value`. Normalized means `strtolower(trim($header))`. If a header appears twice, the first value wins; empty keys are skipped.
2. **Read row 1** with `GET https://sheets.googleapis.com/v4/spreadsheets/{id}/values/{range}`.
   - Range is `'Tab name'!A1:ZZ1`, with single quotes in the tab name doubled.
   - Trailing empty cells are removed from the read row.
   - Sync writes read row 1 through a 10-minute cache (`get_header_row(..., true)`). A changed header row updates the cache. `forget_header_cache()` clears it, and the column tools and `clear_sheet()` call it after they change row 1.
3. Append any header from the new row that is not in row 1 (case-insensitive) to the end. Mark that the header changed.
4. **Write row 1** if it changed:
   `PUT .../values/{range}?valueInputOption=RAW` with `values: [headers]`.
5. Build the output row: for each header in the final row 1, put the matching mapped value or an empty string.
6. **Append** the row:
   `POST .../values/{range}:append?valueInputOption=RAW&insertDataOption=INSERT_ROWS`
   with `{ "values": [ row ] }`.

Timeouts: 25 seconds. `sslverify` is true.

Notes:

- New columns are always added at the **end** of row 1.
- Existing data rows are not changed.
- If an existing tab already has old headers in other columns, new headers go after them. Example from a real test: an old row 1 in Sheet1 pushed the new headers to column E.
- Google Sheets formulas are not evaluated because `valueInputOption=RAW`.

## Lookup column flow (API modes)

`upsert_aligned_row()` and `update_row_by_key()` share `sync_lookup_row()`:

1. Validate the Spreadsheet ID, lookup column and row key.
2. Upsert only: if `$create_missing` is true, call `ensure_sheet()`.
3. Read the tab with `fetch_tab_values()`: `GET .../values/'Tab'!A1:ZZ`. Row 1 is the header row; data rows start at index 1.
4. Merge headers: keep existing row 1, add missing incoming headers at the end, add the lookup column header at the end when it is missing. Write row 1 only when it changed (same `PUT` as aligned append).
5. Build the row values by normalized header. The lookup column value is always the row key.
6. `locate_lookup_row()` finds the header column (case-insensitive) and the first data row whose lookup cell equals the key. The sheet row number is index + 1.
7. Found: replace the whole row with `PUT .../values/'Tab'!A<row>?valueInputOption=RAW`. Return `updated`.
8. Not found: update-only returns `not_found`. Upsert calls `send_append_request()` and returns `appended`.

`delete_row_by_key()`:

1. Validate the target, lookup column and key, then read the tab and find the row.
2. Missing header or key: return `not_found` without calling Google again.
3. Get the numeric tab ID with `get_sheet_id()`.
4. `POST .../spreadsheets/{id}:batchUpdate` with `deleteDimension` for `ROWS` from `startIndex = row - 1` to `endIndex = row`.
5. Return `{action: 'deleted', row}`.

All lookup methods retry once after a 401 token refresh through `run_with_token()`, and keep the 25-second timeout and `sslverify` rules of the other API calls. Errors from `sheets_api_error()` keep the `wpsus_api_busy` code for 429/5xx so the retry queue handles them.

## Creating a missing tab (API modes)

`ensure_sheet($spreadsheet_id, $sheet_name)` → `ensure_sheet_step()`:

1. `GET https://sheets.googleapis.com/v4/spreadsheets/{id}?fields=sheets.properties.title`
2. If the tab name is already in the list, return true.
3. `POST https://sheets.googleapis.com/v4/spreadsheets/{id}:batchUpdate` with:
   `{ "requests": [ { "addSheet": { "properties": { "title": "<tab>" } } } ] }`
4. If Google replies with an "already exists" error, treat it as success (another request created it at the same moment).
5. Retry once on 401 after a token refresh.

This is called only when the rule option `auto_create_tab` is on. It is private; rules reach it through the `$create_missing` argument.

## Webhook append

`append_row_webhook($spreadsheet_id, $sheet_name, $values, $extra)`:

1. Check the saved webhook URL exists and matches `https://script.google.com/macros/s/<deployment>/exec`.
2. Escape every value with `escape_formula_value()`: a value that starts with `=`, `+`, `-`, `@`, tab, or carriage return gets a leading apostrophe `'`.
3. POST JSON with `wp_remote_post`, timeout 20, up to 3 redirects:

```json
{
  "spreadsheet_id": "1AbC...",
  "sheet_name": "Entries",
  "values": ["..."],
  "submitted_at": "2026-12-19T09:00:00+00:00",
  "source": "Admission Form"
}
```

4. Error handling:
   - Non-2xx with `unable to open the file`, `DriveSorry`, or `Page not found` → error `wpsus_webhook_open` with the three checks (ID, sharing, tab name).
   - 401/403 → `wpsus_webhook_access` (check Execute as / Who has access).
   - HTML page instead of JSON → `wpsus_webhook_html` (deployment is not public).
   - JSON with `success: false` → `wpsus_webhook_failed` with the message.
   - Other non-2xx → `wpsus_webhook_status` with code and a 300-char snippet.

The Apps Script writes values as plain text (`setNumberFormat('@')`) and inserts the tab when missing. It writes no header row.

## Service Account token

`get_access_token($force_refresh = false)` in Service Account mode:

1. Read and decode `service_account_json`. Needs `client_email` and `private_key`.
2. Require `openssl_sign`.
3. Return cached token from transient unless `$force_refresh`.
4. Sign an RS256 JWT: `iss` = client_email, `scope` = Sheets scope + `drive.metadata.readonly` scope, `aud` = `token_uri`, `iat` = now - 30, `exp` = now + 3600.
5. POST to `token_uri` with `grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer` and the JWT.
6. Cache the access token for `expires_in - 60`, between 60 and 3500 seconds.

Errors: `wpsus_no_credentials`, `wpsus_bad_credentials`, `wpsus_no_openssl`, `wpsus_bad_token_uri`, `wpsus_token_http`, `wpsus_token_failed`.

In OAuth mode it calls `WPSUS_Google_OAuth::get_access_token($force_refresh)`.

## Sheet tools

| Method | Mode support | What it does |
| --- | --- | --- |
| `create_spreadsheet($title, $sheet_name)` | OAuth only | Creates a spreadsheet in the connected account's Drive with one tab. Returns ID and URL. |
| `add_sheet($spreadsheet_id, $sheet_name)` | OAuth, Service Account | Adds a tab. Reports `already_exists` when the tab is present. |
| `ensure_sheet()` | OAuth, Service Account | Private: creates a tab only when missing (used by rules). |
| `get_columns($spreadsheet_id, $sheet_name)` | API modes | Reads row 1 headers. |
| `add_column($spreadsheet_id, $sheet_name, $header)` | API modes | Adds a header column. |
| `rename_column($spreadsheet_id, $sheet_name, $index, $header)` | API modes | Renames a column at 0-based index. |
| `delete_column($spreadsheet_id, $sheet_name, $index)` | API modes | Deletes a column at 0-based index. |
| `move_column($spreadsheet_id, $sheet_name, $index, $direction)` | API modes | Moves a column left (`up`) or right (`down`). |
| `get_values($spreadsheet_id, $sheet_name)` | API modes | Returns `{rows, truncated}` for the first `PREVIEW_ROWS` (500) rows. Data is not truncated by the method. |
| `clear_sheet($spreadsheet_id, $sheet_name, $keep_header)` | API modes | Clears the tab. When `$keep_header` is true, row 1 stays. |

Webhook mode returns an error for these tools.

## Download CSV

The plugin builds CSV from the loaded rows:

- Short rows are padded to the widest row.
- A cell that starts with `=`, `+`, `-`, `@`, tab, or carriage return gets a leading apostrophe so spreadsheet apps do not run it as a formula.
- File name is `sanitize_file_name($sheet_name . '.csv')`, else `sheet.csv`.

## Error codes

Common `WP_Error` codes: `wpsus_missing_target`, `wpsus_bad_spreadsheet_id`, `wpsus_sheets_http`, `wpsus_api_unauthorized`, `wpsus_api_busy` (HTTP 429, 5xx, or 403 with `rateLimitExceeded` / `userRateLimitExceeded` / `quotaExceeded`), `wpsus_sheets_api` (other Google HTTP errors), `wpsus_no_webhook`, `wpsus_bad_webhook`, `wpsus_webhook_open`, `wpsus_webhook_access`, `wpsus_webhook_status`, `wpsus_webhook_html`, `wpsus_webhook_failed`, token error codes above.

Sync engine codes: `wpsus_rule_incomplete` (missing Spreadsheet ID or tab name), `wpsus_sync_error` (unexpected error inside `apply_rule()`).

`sheets_api_error($code, $body)` turns Google error JSON into a readable message.
