# Sync Rules

Sync rules are saved in the option `wpsus_rules` (not autoloaded).
Each rule links one form source to one spreadsheet tab.
Rules are managed on **Sheets Sync > Sync Rules** (`admin.php?page=wpsus-rules`).

## Rule fields

| Field | Key | Notes |
| --- | --- | --- |
| Enabled | `enabled` | `0` or `1`. A disabled rule is skipped. |
| Form provider | `provider` | Provider slug. Must be a known provider. |
| Form ID | `form_id` | `*` = all forms, one ID, or a comma list like `12,15,20`. Default `*`. Allowed chars: `A-Z a-z 0-9 _ * , space -`. Max 100 chars. |
| Google Spreadsheet ID | `spreadsheet_id` | Must match `^[A-Za-z0-9_-]{10,200}$`. |
| Sheet / Tab name | `sheet_name` | Plain tab name or a pattern with `{form_title}` / `{form_id}`. Max 100 chars. |
| Auto field mapping | `auto_map` | `1` by default. In API modes: read row 1, add missing headers, align values by header. |
| Create missing tab | `auto_create_tab` | `0` by default. Uses the resolved tab name. API modes only. |
| Submitted At column | `include_timestamp` | Adds header `Submitted At` with UTC ISO time. |
| Page URL column | `include_page_url` | Adds header `Page URL`. |
| Form Source column | `include_form_source` | Adds header `Form Source` with `Form title (form_id)`. |
| AI Summary column | `include_ai_summary` | Adds header `AI Summary`. Needs AI settings ready. |
| Field mapping | `mapping` | Up to 100 rows of `source` => `target`. |

Rules that fail sanitize are dropped (bad provider, bad spreadsheet ID, empty tab name).

## Matching a submission to a rule

`WPSUS_Sync_Engine::process()` loads rules in order. A rule matches when:

1. `enabled` is set.
2. `provider` equals the submission provider.
3. `form_id` is `*`, or equals the submission form ID, or the submission form ID is in the comma list.

All matching rules run. One submission can write to more than one sheet.

## Sheet / Tab name patterns

`WPSUS_Sync_Engine::resolve_sheet_name()` builds the final tab name from `sheet_name`:

- `{form_title}` becomes the form title (case-insensitive).
- `{form_id}` becomes the form ID.
- Any other `{placeholder}` is removed.
- Characters Google does not allow in tab names (`: \ / ? * [ ]`) become `-`.
- Runs of spaces become one space. The text is trimmed.
- The result is cut to 100 characters.
- If nothing with a letter or number remains, it falls back to `Form <id>`, or `Form` when there is no ID.

Examples:

- `Sheet1` stays `Sheet1`.
- `{form_title} ({form_id})` gives `admission-form (321)`.
- `Entries - {form_title}` gives `Entries - Contact form 1`.

In a real test, CF7 forms 320 and 321 made tabs `Contact form 1 (320)` and `admission-form (321)`.

## Field mapping

Mapping rows map a **source** to a **target**.

- **Source** is picked from a dropdown. The dropdown loads the fields of the selected form. It reloads when the provider, the picked form, or the typed Form ID changes (typing waits 600 ms).
- **Target** is the column header text. When you pick a field and the target is empty, or still holds the auto-filled label, the target fills with the field label, for example `Name of Student`. If you typed your own header text, the picker does not overwrite it.
- A saved source that is not in the current field list stays in the dropdown as `saved_field (Saved field)` so old mappings are not lost.
- If at least one valid mapping row exists, **only mapped columns** are written.
- Mapping `source` also accepts these placeholders: `{timestamp}`, `{page_url}`, `{form_title}`, `{form_provider}`, `{form_id}`, `{site_url}`.
- Empty source or target rows are dropped on save.

## Automatic field mapping

When `auto_map` is on and there is **no** mapping row, the engine writes every field of the submission in form order.

Headers:

- Use the form field **label** when the provider gives one (for example `Grade applying for`).
- Use the field key when there is no label.
- If two fields have the same label, the second header gets ` (key)` added, for example `Phone (mobile)`.

Added extra columns come first, in this order: `Submitted At`, `Page URL`, `Form Source`, then form fields, then `AI Summary` if enabled.

In **API modes**, `append_aligned_row()` reads row 1 of the tab, adds missing headers at the end, and writes each value under the header with the same text (compared lower-case, trimmed). Existing columns in row 1 that the form does not fill stay empty for that row.

In **webhook mode**, only values are appended. There is no header read, no header write, and no alignment.

## Create missing tab

When `auto_create_tab` is on:

- **API modes:** the plugin lists the spreadsheet's tabs. If the resolved tab name is missing, it sends a `batchUpdate` with `addSheet`. If Google answers that the sheet already exists (a race), that counts as success. Then the normal header/append flow runs.
- **Webhook mode:** the plugin sends the row. The Apps Script in the Help page calls `insertSheet` when the tab is missing. No header row is written.

If `auto_create_tab` is off and the tab is missing, the write fails with a Google error and the rule logs a failed row.

## AI Summary column

When `include_ai_summary` is on and `WPSUS_AI::is_ready()` is true:

- The plugin sends the form field values and form title to the configured AI endpoint.
- The reply text goes in the `AI Summary` column (header `AI Summary`).
- If AI fails, the cell stays empty. The row is still written.

AI is off by default.

## Rule saving

On save, `WPSUS_Settings::sanitize_rules()` cleans each rule:

- `provider` must exist in the provider list.
- `spreadsheet_id` must pass the ID pattern.
- `sheet_name` must not be empty.
- Empty `form_id` becomes `*`.
- Mapping: max 100 rows, each source and target cut to 100 chars, empty rows dropped.
- Checkbox values become `0` or `1`.
- The nonce field is `wpsus_rules_nonce` (action `wpsus_save_rules`).
