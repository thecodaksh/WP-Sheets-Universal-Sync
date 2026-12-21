# Admin UI and AJAX

Classes: `WPSUS_Admin_UI` (screens) and `WPSUS_Settings` (settings, POST actions, test and sheet-tool AJAX).

## Menu pages

Top-level menu: **Sheets Sync** (dashicon `dashicons-editor-table`, position 80), capability `manage_options`.

| Page | Slug | Render method | Content |
| --- | --- | --- | --- |
| Summary | `wpsus-summary` | `render_summary_page()` | Connection status, stat cards, recent logs, quick actions, setup help. |
| Sync Rules | `wpsus-rules` | `render_rules_page()` | Rule list, add rule, templates for new rules and mapping rows. |
| Settings | `wpsus-settings` | `render_settings_page()` | Connection form, Google OAuth card, Create Spreadsheet & Sheet card, Test Connection card, Sheet Columns card, View / Clear / Download card, AI card. |
| Help | `wpsus-help` | `render_help_page()` | Setup guides, Apps Script code, test option help, field keys, logs info. |
| Sync Logs | `wpsus-logs` | `render_logs_page()` | Log list with source and status filters, search, pages of 25, signature verify, clear logs. |
| Setup Wizard (hidden) | `wpsus-setup` | `render_wizard_page()` | 6-step wizard. |
| Google OAuth callback (hidden) | `wpsus-oauth-callback` | `render_oauth_callback_page()` | Fallback page; normal flow redirects in `admin_init`. |

Every page starts with a capability check. Pages share a top bar with the relaunch-wizard button.

## Assets

Loaded only on plugin page hooks:

- `assets/css/admin.css` (version `WPSUS_VERSION`)
- `assets/js/admin.js` (version `WPSUS_VERSION`, in footer)
- `wp_localize_script` gives `window.wpsusAdmin`:
  - `ajaxUrl` = `admin_url('admin-ajax.php')`
  - `nonce` = nonce for action `wpsus_admin_nonce`
  - `i18n` = UI messages

## Admin JavaScript (`assets/js/admin.js`)

What the script does:

- **Add Rule** (`#wpsus-add-rule`): clones `#wpsus-rule-template`, replaces `__RULE__` with the next free index, appends the rule, and loads its form picker and field pickers.
- **Remove rule** (`.wpsus-remove-rule`): removes the rule block.
- **Add mapping** (`.wpsus-add-map`): clones `#wpsus-map-template`, replaces `__RULE__` and `__MAP__`, appends the row, and reloads the field pickers.
- **Remove mapping** (`.wpsus-remove-map`): removes the row.
- **Form picker** (`.wpsus-form-picker`): calls `wpsus_get_forms` for the rule's provider. Multi-select. Picking `*` clears other picks. Picked IDs are written to `.wpsus-form-id-input` as a comma list. Changing the provider reloads the picker.
- **Field picker** (`.wpsus-map-source`): calls `wpsus_get_fields` with provider and Form ID. Reloads on provider change, picker change, form ID typing (600 ms debounce), and form ID change. Rebuilds options for every mapping select in that rule. Keeps the current value; an unknown saved value gets an option marked `(Saved field)`. A rule-level `data-fields-seq` counter drops stale replies.
- **Header auto-fill:** on field change, if the `.wpsus-map-target` input is empty or equals the last auto label, it gets the option's `data-label`. The last auto label is kept in `data-auto-label`. Manual header text is not overwritten.
- **Test row** (`#wpsus-test-button`): calls `wpsus_send_test`.
- **Create spreadsheet / Add tab** (`#wpsus-create-spreadsheet-button`, `#wpsus-add-sheet-button`): calls `wpsus_create_sheet` with mode `create` or `add`.
- **Sheet columns:** load (`wpsus-columns` op `list`), add (`add`), rename (`edit`), delete (`delete`), move left/right (`move` with direction `up` / `down`). Delete asks for confirmation. Row buttons use soft (Save), ghost (move), and danger (Delete) styles.
- **Sheet data:** view (`wpsus_sheet_data` op `view`), download (`download`), clear (`clear`, asks confirmation). Download saves CSV via a Blob link.
- **Copy snippet** (`.wpsus-copy`): copies text from a target element.
- **Connection panels:** shows only the panel for the checked connection mode.
- **Confirm before clearing logs** (`#wpsus_clear_logs`).

## AJAX actions

All AJAX handlers check the nonce `wpsus_admin_nonce` (field name `nonce`) with `check_ajax_referer(..., false)` and then `current_user_can('manage_options')`. Failure returns HTTP 403 JSON.

### `wp_ajax_wpsus_get_forms` (Admin UI)

- POST: `provider`
- Returns: `{ forms: [ { id, title }, ... ] }`
- Unknown provider returns error.

### `wp_ajax_wpsus_get_fields` (Admin UI)

- POST: `provider`, `form_id` (optional; `*` or empty = all forms)
- Returns: `{ fields: [ { key, label }, ... ] }`
- Max 50 forms per request. Duplicate keys are skipped.

### `wp_ajax_wpsus_send_test` (Settings)

- POST: `spreadsheet_id`, `sheet_name`
- Writes test row: `WPSUS Test Row`, UTC MySQL time, `Connection OK`, site URL.
- Logs to source `test`. Returns success message or error text.

### `wp_ajax_wpsus_create_sheet` (Settings)

- POST: `mode` (`create` or `add`), `title` (create), `sheet_name`, `spreadsheet_id` (add)
- Uses `create_spreadsheet()` or `add_sheet()`.
- Logs to source `google`. Returns `{ message, spreadsheet_id, spreadsheet_url, sheet_name, already_exists }`.

### `wp_ajax_wpsus_columns` (Settings)

- POST: `op` (`list`, `add`, `edit`, `delete`, `move`), `spreadsheet_id`, `sheet_name`, `index` (0-based), `header`, `direction` (`up` = left, `down` = right)
- Returns `{ message, headers: [...] }` (headers are the row 1 list after the action).

### `wp_ajax_wpsus_sheet_data` (Settings)

- POST: `op` (`view`, `download`, `clear`), `spreadsheet_id`, `sheet_name`, `keep_header` (`1` or `0`)
- `view`: returns `{ message, rows, truncated }` (max 500 rows).
- `download`: returns `{ message, filename, csv }`.
- `clear`: clears the tab and logs to source `google`. Returns `{ message }`.

## POST actions (`WPSUS_Settings::handle_post_actions` on `admin_init`)

All require `manage_options` and a nonce.

| Action | Trigger | Nonce action / field | Result |
| --- | --- | --- | --- |
| Save rules | `wpsus_save_rules` | `wpsus_save_rules` / `wpsus_rules_nonce` | Sanitizes and saves `wpsus_rules`, redirects with `wpsus_notice=rules_saved`. |
| Clear logs | `wpsus_clear_logs` | `wpsus_clear_logs` / `wpsus_clear_logs_nonce` | Deletes all log rows, redirects with `wpsus_notice=logs_cleared`. |
| Verify logs | `wpsus_verify_logs` | `wpsus_verify_logs` / `wpsus_verify_logs_nonce` | Checks signatures, redirects with counts. |

## Logs page list controls (`render_logs_page()`)

Server-rendered GET list. No JavaScript is needed.

| Query arg | Values | Default | Notes |
| --- | --- | --- | --- |
| `page` | `wpsus-logs` | – | Page slug. |
| `source` | a source slug from `WPSUS_Sync_Log::get_source_labels()` | all | Unknown values fall back to all. |
| `status` | `success`, `failed` | all | Any other value falls back to all. |
| `s` | text, max 100 chars | empty | Matches form title, form ID, provider, sheet name, spreadsheet ID, and message. |
| `paged` | number | 1 | Clamped to the page count. 25 rows per page. |

- Source and status filter links keep the other filters and drop `paged`.
- The search form sends `page`, hidden `source` and `status`, and `s`.
- The list card head has **Verify signatures** and **Clear Logs** (same POST actions and nonces as before).
- The Sheet column shows the tab name and a short Spreadsheet ID (first 6 + last 4 chars, full ID in the `title`).
- Provider slugs map to readable labels with `provider_label()` (for example `cf7` becomes Contact Form 7).
- Messages longer than 160 chars render as a `<details>` block: short preview, click for full text.
- The table sits in `.wpsus-table-scroll` (max height 70vh, sticky header).
- The footer shows "Showing A–B of N entries" and numbered pagination (`render_pagination()`).
- The Provider and Signature columns hide below 900px width.
- When no row matches, an empty state shows a **Reset filters** button if any filter is active.

## OAuth actions (`WPSUS_Admin_UI::handle_oauth_actions`)

- **Connect with Google** POST: creates state, redirects to Google consent URL. Allowed only when client ID and secret are saved and the site URL is secure.
- **Disconnect** POST: nonce `wpsus_oauth_disconnect` / `wpsus_oauth_disconnect_nonce`, calls `WPSUS_Google_OAuth::disconnect()`, redirects back to Settings or wizard step 2.
- **Wizard relaunch:** POST with `wpsus_relaunch` restarts the wizard at step 1.

## Wizard handling (`handle_wizard_post`)

- Steps: 1 Welcome, 2 Connection, 3 Test, 4 First rule, 5 AI, 6 Finish.
- Each step has a nonce. The wizard stores errors in a short-lived transient (`wpsus_wizard_err_`) for the next request.
- Step 2 saves connection settings and starts OAuth when chosen.
- Step 4 saves one rule through `sanitize_rules()`.
- Step 5 saves AI settings through `WPSUS_AI::sanitize_settings()`.
- The wizard state is the option `wpsus_wizard` = `{ completed: 0|1, step: 1..6 }`.
- Installations that already have rules count as complete.
