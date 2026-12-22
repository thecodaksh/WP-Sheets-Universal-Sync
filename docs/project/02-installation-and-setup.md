# Installation and Setup

## Install

Use one of these ways:

1. **ZIP upload:** In WordPress admin, go to **Plugins > Add New > Upload Plugin**. Choose `wp-sheets-universal-sync-1.5.1.zip`. Click **Install Now**. If an older version is active, click **Replace current with uploaded**.
2. **Folder copy:** Copy the plugin folder to `wp-content/plugins/wp-sheets-universal-sync/`.
3. **Git clone:** Clone the repository into `wp-content/plugins/wp-sheets-universal-sync/`.

Then activate **WP Sheets Universal Sync** on the Plugins page.

The activation hook runs `WPSUS_Plugin::activate_site()` for the current site (or every site on network activation):

- Creates the log table `{prefix}wpsus_logs` if needed.
- Creates the log signing key `wpsus_log_key` if `WPSUS_LOG_KEY` is not defined.
- Sets default options `wpsus_settings`, `wpsus_rules`, `wpsus_wizard`.
- Resets the wizard state to step 1, not completed.

Deactivation removes nothing. Data is removed only on uninstall (delete the plugin).

## After activation

On first setup, the plugin sends you to **Sheets Sync > Setup Wizard** (`admin.php?page=wpsus-setup`).

The wizard has 6 steps:

1. **Welcome** — short intro.
2. **Connection** — pick one connection mode and enter its details. Service Account JSON is the quick start (no app verification) and is preselected on a fresh setup. Each mode panel has an open Google Cloud checklist with direct links, a Copy URI button for OAuth, and a Copy email button for the saved service account.
3. **Test** — send one test row to check the connection.
4. **First rule** — create the first sync rule (form plugin, form ID, Spreadsheet ID, tab name, auto-map and extra columns on by default).
5. **AI** — optional AI summary settings.
6. **Finish** — summary and links.

You can skip steps. You can relaunch the wizard from any plugin page.

## Connection modes

The plugin uses **one** mode at a time: `wpsus_settings[connection_mode]`.

| Mode | Value | What it needs | Can read/write sheet? | Can create tab? | Can create spreadsheet? |
| --- | --- | --- | --- | --- | --- |
| Google account (OAuth 2.0) | `oauth` | OAuth Client ID + Secret, connected account | Yes | Yes | Yes |
| Service Account JSON | `service_account` | Service Account JSON key with `client_email` and `private_key` | Yes | Yes | No |
| Apps Script Webhook | `webhook` (default) | Apps Script web app `/exec` URL | No (append only) | Apps Script adds it on write; no header row | No |

### Mode 1: Google account (OAuth 2.0)

1. In Google Cloud Console, create an OAuth client of type **Web application**.
2. Add this exact redirect URI:
   `https://YOUR-SITE/wp-admin/admin.php?page=wpsus-oauth-callback`
3. Paste the **Client ID** and **Client Secret** in **Sheets Sync > Settings** or wizard step 2.
4. Click **Connect with Google**. Sign in and allow access.
5. The plugin saves tokens in the option `wpsus_oauth` (not autoloaded).

Details:

- Scopes: `https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/drive.metadata.readonly openid email`
- The Drive scope is read-only file details. The rule page uses it to list spreadsheets in the account. Google Drive API must be enabled in the same Google Cloud project.
- Auth URL: `https://accounts.google.com/o/oauth2/v2/auth`
- Token URL: `https://oauth2.googleapis.com/token`
- Revoke URL: `https://oauth2.googleapis.com/revoke`
- A random state value is stored in a transient for 10 minutes to block CSRF.
- The connected email comes from Google's userinfo endpoint with the new access token.
- The access token is cached and refreshed with the saved refresh token.
- OAuth is blocked on plain `http://` sites with a warning, because Google accepts only `https://` redirect URLs (`http://localhost` is also allowed).
- **Disconnect** revokes the token and deletes the saved tokens.

### Mode 2: Service Account JSON (quick start)

1. Enable the **Google Sheets API** for the project. Optional: enable the **Google Drive API** so the spreadsheet picker can list files (https://console.cloud.google.com/apis/library/sheets.googleapis.com and https://console.cloud.google.com/apis/library/drive.googleapis.com).
2. Create a Service Account and a JSON key (https://console.cloud.google.com/iam-admin/serviceaccounts).
3. Paste the whole JSON key into the Service Account JSON field. Save.
4. The plugin reads `client_email` from the saved JSON and shows the service account email with a **Copy email** button (Settings checklist and wizard step 2).
5. Share each target spreadsheet with that email as **Editor**.

The plugin shows the same checklist on Settings > Google Cloud Setup Checklist.

Details:

- The saved JSON is never printed back into the form. A blank field keeps the saved key. A checkbox removes it.
- The key must have `client_email` (a valid email) and a readable `private_key`.
- The plugin signs an RS256 JWT and asks Google for an access token.
- The `token_uri` in the JSON must be `https://` and on `oauth2.googleapis.com`, `www.googleapis.com`, or `accounts.google.com`.
- Access tokens are cached in a transient named `wpsus_sa_token_` + md5 of the JSON.
- PHP OpenSSL is required.

### Mode 3: Apps Script Webhook (manual)

1. Open `script.google.com` and create a new project.
2. Paste this code:

```javascript
function doPost(e) {
  try {
    var data = JSON.parse(e.postData.contents);
    var ss = SpreadsheetApp.openById(data.spreadsheet_id);
    var sheet = ss.getSheetByName(data.sheet_name);
    if (!sheet) { sheet = ss.insertSheet(data.sheet_name); }
    var row = sheet.getLastRow() + 1;
    var width = Math.max(1, data.values.length);
    var range = sheet.getRange(row, 1, 1, width);
    range.setNumberFormat('@');
    range.setValues([data.values]);
    return ContentService.createTextOutput(JSON.stringify({ success: true }))
      .setMimeType(ContentService.MimeType.JSON);
  } catch (err) {
    return ContentService.createTextOutput(JSON.stringify({ success: false, message: err.message }))
      .setMimeType(ContentService.MimeType.JSON);
  }
}
```

3. Deploy as **Web app**. Set **Execute as: Me** and **Who has access: Anyone**.
4. Copy the URL that ends with `/exec` and paste it in the Webhook URL field.

Details:

- Only URLs that match `https://script.google.com/macros/s/<deployment>/exec` are accepted.
- The web app creates a missing tab, but it writes **no header row**.
- Webhook mode cannot read the sheet, so auto-map, new-tab check, columns, view, clear, download, and create-sheet tools do not work in this mode.

## Test the connection

On **Settings**, the **Test Connection** card sends one test row with the saved connection:

`WPSUS Test Row`, current UTC time, `Connection OK`, site URL.

The tab must already exist in webhook mode. API modes do not create a tab here unless the rule asks for it.
The test writes one row to the sheet and one log row under source **Test**.

## Settings fields (connection)

Option key: `wpsus_settings`

| Field | Default | Notes |
| --- | --- | --- |
| `connection_mode` | `webhook` (wizard preselects `service_account` on a fresh setup) | One of `webhook`, `service_account`, `oauth` |
| `webhook_url` | empty | Must be a valid Apps Script `/exec` URL |
| `service_account_json` | empty | Stored as text; never shown again |
| `oauth_client_id` | empty | 8–250 chars, `A-Za-z0-9._-` |
| `oauth_client_secret` | empty | Up to 250 chars, no spaces; blank keeps saved value |
| `clear_service_account_json` | checkbox | Removes the saved JSON |

Invalid new values never replace a valid saved value. The plugin shows a settings error and keeps the old value.
