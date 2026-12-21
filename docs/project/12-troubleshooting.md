# Troubleshooting

Check **Sheets Sync > Sync Logs** first. Failed rows show the exact error message.

## Connection and Google

### "Google Apps Script webhook URL is not configured."

Connection mode is `webhook` and the URL field is empty. Paste the `/exec` URL, or switch to OAuth or Service Account.

### "The Apps Script URL must look like https://script.google.com/macros/s/…/exec."

The URL is not a valid Apps Script web app URL. Deploy the script as a Web app and copy the URL that ends with `/exec`.

### "Apps Script refused the request." (401 / 403)

Fix the deployment: **Execute as: Me**, **Who has access: Anyone**. Deploy again and paste the new `/exec` URL.

### "Apps Script returned a web page, not a JSON reply."

The deployment is not public. Redeploy with **Who has access: Anyone** and use the `/exec` URL.

### "Apps Script could not open the spreadsheet."

Check three things:

1. The Spreadsheet ID is correct. It is the text in the sheet URL between `/d/` and `/edit`.
2. The Google account that deployed the script can edit the sheet. Share it with **Editor** access.
3. The tab name exists in that sheet, for example `Sheet1`.

### "Google access token was rejected." (401)

The plugin retries once with a fresh token. If it still fails with OAuth, disconnect and reconnect the Google account. With Service Account, check that the JSON key is active and the clock is correct.

### "Service Account JSON is not valid..."

The JSON must be a `service_account` key with `client_email` and a readable `private_key`. Check that the whole JSON was pasted. The previous key is kept.

### "PHP OpenSSL extension is required..."

Enable the PHP `openssl` extension. Service Account mode needs it.

### Token error from Service Account

`Service Account JSON contains an unexpected token_uri.` The key has a token URI on an untrusted host. Create a new key in Google Cloud.

### OAuth button is blocked or hidden

Google OAuth needs an `https://` site (`http://localhost` is allowed). The redirect URI in Google Cloud must be exactly:

`https://YOUR-SITE/wp-admin/admin.php?page=wpsus-oauth-callback`

### Sheet works with Service Account but not OAuth (or the reverse)

- Service Account: share the spreadsheet with the service account email as **Editor**.
- OAuth: share the spreadsheet with the connected Google account as **Editor**.
- Creating a new spreadsheet needs OAuth. Service Account cannot create one.

## Sync rules

### Row does not appear in the sheet

Check:

1. The rule is **Enabled**.
2. The **provider** matches the form plugin that sent the form.
3. The **Form ID** is `*`, the exact ID, or in the comma list. Elementor Pro uses the widget custom ID when set, otherwise the page ID.
4. The **Spreadsheet ID** is the 44-character ID, not the full URL.
5. The **tab name** exists. In webhook mode the tab is created if missing. In API modes, turn on **Create a new tab for each form when the tab is missing** or create the tab by hand.
6. The connection is ready (test row works).
7. Sync Logs shows no failed row. If there is no log row at all, the form hook did not fire (check that the form plugin is active and the form actually submitted).

### New columns appear in the wrong place

Auto-map always adds new headers at the **end** of row 1. Clear old headers in row 1 or use a fresh tab if you want the new headers at column A.

### Headers show field keys instead of labels

Only Elementor Pro, WPForms, Gravity Forms, and Ninja Forms give field labels. Contact Form 7 has no label field, so it uses tag names like `your-name`.
For a custom header, add a mapping row and edit the target text.

### Mapping dropdown is empty

- Pick a form plugin first.
- Pick a form, or type a Form ID. `*` merges fields from up to 50 forms.
- If the form has no fields or the plugin is not supported, the dropdown shows "No fields found for this form."

### Saved mapping shows "(Saved field)"

That source key is not in the current form's field list (for example, the field was renamed). It is kept so the mapping is not lost. Pick the new field if needed.

### A subtab was not created

Check the option **Create a new tab for each form when the tab is missing**. It is off by default.
In webhook mode, the Apps Script creates the tab when it receives a row, but writes no header row.

### Headers contain `-` where there were `: \ / ? * [ ]`

Google does not allow those characters in tab names. The plugin replaces them with `-`.

### "Two tabs got the same name" or tab name is cut

Tab names are limited to 100 characters. Shorten the pattern or use `{form_id}` in the name.

## AI summary

### AI Summary column is empty

Check that AI is enabled, the endpoint, model, and API key are filled, and the rule has **Add AI Summary column** ticked. If the AI request fails, the cell stays empty and the row is still written. See the `AI` log source.

### "AI endpoint must be a valid public https:// URL."

The endpoint must be `https://` and resolve to a public IP. Local, private, and link-local addresses are blocked on purpose.

## Sheet tools

### "Webhook mode cannot..." errors on sheet tools

Create spreadsheets, add tabs, columns, view, clear, and download need the Google Sheets API. Switch to OAuth or Service Account.

### Clear sheet removed my headers

**Clear** keeps row 1 only when **Keep the header row** is ticked. Untick it to clear the whole tab. This cannot be undone.

### Downloaded CSV shows an apostrophe before some cells

Cells that start with `=`, `+`, `-`, `@`, tab, or carriage return get a leading apostrophe on purpose, so spreadsheet apps do not run them as formulas.

## Logs

### "Security check failed. Reload the page and try again."

The nonce expired or the request had no valid nonce. Reload the admin page and try again. Check the `Security` log source if this happens often.

### Repeated errors fill the log

System errors are limited to one row per minute per IP, source, and provider. Failed logins are limited to one row per minute per IP. Sync log rows have their own short throttle.

### "Verify logs" reports invalid rows

Rows changed after they were written, or the signing key changed. If `WPSUS_LOG_KEY` was added or changed in `wp-config.php`, old rows will not verify. Clear old rows if needed.

### Clearing logs asks for confirmation and also removes signatures

Clearing logs deletes the rows. Signatures are part of the rows and cannot be restored.

## Multisite

- Each site has its own connection, rules, logs, and key.
- A network-activated plugin sets up each existing site and each new site.
- If a site has no log table, deactivate and reactivate the plugin on that site, or network deactivate and reactivate.

## Composer / plugin conflicts

- The plugin does not use Composer packages at run time.
- It has no REST routes and no cron jobs.
- If another plugin also syncs forms to Sheets, disable one of them to avoid duplicate rows.

## Before you ask for help

Collect:

1. Plugin version (Plugins page).
2. Connection mode and whether the test row works.
3. Provider, Form ID, Spreadsheet ID, and tab name of the rule.
4. The latest failed row from Sync Logs (source, provider, message).
5. Whether the form plugin is active and the form submits normally without this plugin.
