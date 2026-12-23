=== WP Sheets Universal Sync – Sync WordPress Forms to Google Sheets ===
Contributors: thecodaksh
Tags: google sheets, contact form 7, elementor, wpforms, gravity forms, ninja forms, sync
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically sync form submissions to Google Sheets in real time. Core sync is free forever, with unlimited rows and unlimited rules.

== Description ==

Stop manually exporting CSV files! WP Sheets Universal Sync connects your WordPress site directly to Google Sheets so your team can view live leads and form entries in a clean spreadsheet.

Core sync is free forever with no row limit and no locked features. All five form plugins, all three connection modes (Apps Script webhook, Service Account JSON, and your own Google OAuth app), the retry queue, failure alerts, sheet tools, and unlimited sync rules work in the free plugin. A Pro add-on is planned for later. It will add power tools such as one-click Google connect, two-way sync, and an Entries list. Nothing that works today will move behind a paywall.

**Key Features:**

* Automatic Field Mapping: In Google Sheets API mode (OAuth or Service Account), the plugin adds form fields as column headers in row 1 of the sheet and puts each value under its header. Manual field mapping is also available.
* Field Mapping Picker: In Sync Rules, pick the form and then pick each form field from a dropdown. The column header fills in with the form field label.
* Create Spreadsheet & Sheet: Create a new Google Spreadsheet with its first tab, or add a new tab to an existing spreadsheet. The new spreadsheet goes to your Google Drive and needs the Google account (OAuth 2.0) connection. Adding a tab works with OAuth and Service Account. Webhook mode cannot create sheets.
* Add / Edit / Delete / Reorder Columns: A "Sheet Columns" card on the Settings page loads row 1 (the headers) of a tab and lets you add, rename, delete, or move columns left and right. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read or change columns.
* View / Clear / Download: A "View / Clear / Download Sheet" card on the Settings page shows the first 500 rows of a tab, clears the data (optionally keeps row 1 headers), and downloads the data as a CSV file. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read, clear, or download the sheet.
* Submission Date & Time: Automatically adds a column with form submission timestamps.
* Multisite Ready: Each site in a WordPress multisite network keeps its own connection, rules, and Sync Logs. Network activation sets up every existing site. New sites get the setup automatically. Uninstall removes plugin data from all sites.
* Direct Sheet Access from Dashboard: View, clear, or download your connected Google Sheets from the Settings page in the WordPress admin area, without opening Google Sheets.
* Secure Google OAuth Authentication: Connect safely with Google's official OAuth authentication.
* No-Code Setup: No APIs, scripts, or technical skills needed. Set up the integration in a few clicks.
* AI Platform Connector: Connect directly to Claude, ChatGPT, Gemini AI, and other AI platforms.

**What You Can Sync:**

* Contact Forms: Capture entries instantly from Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.
* Optional AI Summary: Add a short AI summary column to synced rows.
* Automatic Retry Queue: A failed row is saved and retried after 5 minutes, after 30 minutes, and after 2 hours. After the last retry it is marked failed.
* Failure Alerts and Resend: Optional email alert when a row fails (one per hour at most). Click Resend on a failed row in Sync Logs to try again now.
* Row Update, Delete and No Duplicates: Each rule has a lookup column (default `_wpsus_id`). The plugin writes a row key in that column, updates the same row when a resend or retry runs, and never appends the same submission twice. Gravity Forms entry edits update the row; entry deletes remove the row. OAuth and Service Account modes.
* Easy Setup: Service Account JSON is the quick start path in the Setup Wizard and needs no app verification. The plugin shows the service account email with a copy button after you save the key. A Google Cloud checklist on Settings and in the wizard links to each Google Cloud page. The OAuth redirect URI has a copy button.
* Quota and Busy Handling: Google API rate-limit (429) and server (5xx) errors show a clear message and queue the row for retry.
* Signed Sync Logs: Track errors from Google Sheets, forms, Email / SMTP, AI, security, and WordPress.

**Admin Pages:**

* Summary: connection status, stat cards, recent logs, and quick actions.
* Sync Rules: add and map sync rules.
* Settings: connection mode, test row panel, sheet tools (create, columns, view / clear / download), and optional AI settings.
* Help: setup guides, test option help, field keys, and logs info.
* Logs: signed logs with source and status filters, search, pages, and signature check.

== Installation ==

1. Upload the wp-sheets-universal-sync folder to the /wp-content/plugins/ directory, or install it directly through the WordPress plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Follow the Setup Wizard, or go to Sheets Sync in your admin menu and connect your Google credentials.
4. Add a Sync Rule with your Spreadsheet ID and tab name, then send a test row.

== Frequently Asked Questions ==

= Is there a limit on how many rows I can sync? =

No. The core sync has zero row limits and is free forever. There are no per-row or per-submission fees.

= Is there a Pro version? =

Not yet. The core sync stays free forever: all five form plugins, unlimited rows and rules, all three connection modes, the retry queue, failure alerts, sheet tools, and Sync Logs. A paid Pro add-on is planned for power tools such as one-click Google connect (no Google Cloud setup), two-way sync, and an Entries list in WordPress. Pro will be a separate add-on plugin, so the free plugin on WordPress.org has no locked features.

= Does my data pass through your servers? =

No. All data is sent directly from your WordPress site to Google Sheets. You can use the official Google Sheets API with a Service Account key, or your own Google Apps Script Web App.

= Which form plugins are supported? =

Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.

= What happens if Google is slow or down when a form is submitted? =

The row is saved in a retry queue. The plugin tries again after 5 minutes, after 30 minutes, and after 2 hours. Failed rows show a Resend button in Sync Logs. You can turn on failure alert emails in Settings > Failure Alerts. The form submission itself is never blocked.

= Can I add the AI summary column? =

Yes. Add an OpenAI-compatible endpoint, model name, and API key in Settings > AI Summary. Then tick "Add AI Summary column" in a rule. AI is off by default.

== Support ==

Need help or want to report a bug?

* Developer: [The Codaksh Dev](https://codaksh.com/)
* Support email: [info@codaksh.com](mailto:info@codaksh.com)
* Website: https://codaksh.com/

The Codaksh Dev is a web and mobile app development agency in Mumbai and Thane, India. The team builds websites, WordPress plugins, mobile apps, custom software, AI agents and automation, and SEO.

== External services ==

This plugin connects to outside services only to send form data to the destination you choose. It does not send your data to the plugin developer.

**Google Sheets API**
* Used in Google account (OAuth 2.0) and Service Account JSON modes to read sheet headers, write rows, update rows, delete rows, and manage tabs and columns.
* Data sent: spreadsheet ID, tab name, column headers, form field names, form field values, submission time, page URL, form title and ID, and the row key.
* [Google APIs Terms of Service](https://developers.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)
* [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy)

**Google Drive API**
* Used with read-only file metadata access to list your spreadsheets in the spreadsheet picker.
* Data sent: the access token for your connected Google account. No file content is sent.
* [Google APIs Terms of Service](https://developers.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)

**Google OAuth 2.0**
* Used when you click Connect with Google. The plugin sends your OAuth client ID and secret to Google, and stores the access token and refresh token in your WordPress database.
* [Google APIs Terms of Service](https://developers.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)

**Google Apps Script Web App (webhook mode)**
* Used when you choose the Apps Script Webhook URL connection mode. The plugin sends each row as JSON to the Web App URL that you enter.
* Data sent: spreadsheet ID, tab name, row values, and an HMAC signature header.
* [Google APIs Terms of Service](https://developers.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)

**AI summary endpoint (optional, off by default)**
* Used only when you turn on AI Summary and add your own OpenAI-compatible endpoint, model, and API key.
* Data sent: the form field values of the row that needs a summary.
* The endpoint and its terms are chosen by you. Check the privacy policy and terms of your AI provider.

== Changelog ==

= 1.9.0 =
* Description and FAQ now state the free forever core promise and the planned Pro add-on clearly. No feature that works today is locked or moved to Pro.
* Row identity: each submission gets a stable row key. The key uses the form entry ID when the provider gives one (WPForms, Gravity Forms, Ninja Forms), or a short hash of the submit time and field values.
* New rule option "Lookup column" (default `_wpsus_id`). In OAuth and Service Account modes, the plugin writes the row key in that column, adds the column header to row 1 when missing, and puts the key in the row.
* Update instead of append: when a row with the same key is already in the lookup column, the plugin updates that row. A retry or Resend after a timeout never appends the same submission twice.
* Gravity Forms: editing an entry updates its sheet row (through `gform_post_update_entry` and `gform_after_update_entry`), and deleting an entry deletes its row (`gform_delete_entry`). Entry edits never append a new row.
* Delete and update failures go to the retry queue with their own job type, so the 5-minute, 30-minute and 2-hour retries also finish a failed row delete or edit.
* Sync Logs show clear messages for appended, updated, deleted and not-found rows. Rules with an empty lookup column keep the old append-only behaviour. Webhook mode cannot update or delete rows.
* Sheet Columns: moving a column now targets only the selected tab and uses the current Google Sheets API request format (`moveDimension.source`).
* Rules saved before 1.9.0 get the default `_wpsus_id` lookup column. Clear the field to turn it off.

= 1.8.0 =
* Setup ease: Service Account JSON is now the quick start path. On a fresh setup, wizard step 2 preselects Service Account JSON with a "Quick start" badge and an open Google Cloud checklist.
* Settings and wizard: after you save a Service Account JSON key, the plugin reads its client_email and shows the service account email with a Copy email button. Share each sheet with that email as Editor.
* New "Google Cloud Setup Checklist" card on Settings with step-by-step checklists for all three connection modes. Each step links to the exact Google Cloud page (Sheets API, Drive API, Service Accounts, OAuth consent screen, Credentials, Apps Script).
* OAuth checklist now has a Copy URI button for the authorized redirect URI in the wizard, Settings and Help. Help page Mode B and Mode C guides also link to the Google Cloud pages.

= 1.7.0 =
* Sync reliability: a failed row is now saved in a retry queue and tried again after 5 minutes, after 30 minutes, and after 2 hours (3 retries). The form submission is never blocked.
* Sync Logs: failed rows that are in the queue show a Resend button to try again at once. Resend uses the current rule settings, so you can fix the Spreadsheet ID, tab name, or mapping first.
* Settings: new Failure Alerts section. Turn on an alert email for failed rows and choose the address (blank uses the site admin email). At most one alert email is sent per hour per site.
* Google API rate-limit (429) and server (5xx) errors now show a clear "busy or quota" message and queue the row for retry.
* Faster writes: row 1 headers are cached for 10 minutes per tab, so automatic field mapping needs fewer Google API calls. Header changes refresh the cache.
* Sync Logs: each failed sheet row now stores a link to its retry entry. Retry attempts are logged with the attempt number and the next retry time.
* New DB tables and columns are added on update. Uninstall removes the queue table and new transients.

= 1.6.2 =
* Sync Rules: new Spreadsheet picker. It lists the spreadsheets in your Google account (Google Drive API). Pick one and the Spreadsheet ID box fills in. The box stays editable for manual input.
* Sync Rules: new tab picker. It lists the tabs of the selected spreadsheet and fills the Sheet / Tab name box. Tab name patterns with {form_title} and {form_id} still work when typed by hand.
* Google account (OAuth 2.0) and Service Account connections now also ask for read-only Drive file details, so the plugin can list your spreadsheets. Reconnect the Google account once after the update. In Google Cloud, enable the Google Drive API for the project.
* Webhook mode cannot list sheets or tabs. The pickers show a hint and both text boxes still work.

= 1.6.1 =
* Sync Rules: each rule card shows its number (Rule 1, Rule 2, ...) and a short summary of the provider, forms, and tab. The summary updates as you change the fields.

= 1.6.0 =
* Sync Logs: new status filter (All statuses / Success / Failed), search box, and numbered pages with 25 entries per page. Filters and search stay when you change page.
* Sync Logs: the Sheet column now shows the tab name and a short Spreadsheet ID. Hover the ID to see the full value. Provider names are readable (for example Contact Form 7 instead of cf7).
* Sync Logs: long messages show a short preview. Click the preview to see the full text. The table header stays visible while you scroll. "Verify signatures" and "Clear Logs" moved to the top of the list card.
* Sync Logs: the empty list shows a clear message and a "Reset filters" button when filters hide all rows.
* Tables: row hover, smoother scroll bars, and sticky headers in scrollable tables.
* Sync Rules: option checkboxes are now cards in a grid, mapping rows align in columns, and the form picker has a taller, cleaner list.
* Settings: Sheet Columns rows are numbered cards with clear Save, move, and Delete button styles. The Sheet data table has row hover and zebra rows.

= 1.5.1 =
* Sync Rules: the Field Mapping rows now use a field dropdown. It loads the fields of the selected form (provider and Form ID) for Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.
* Sync Rules: picking a field fills the column header with the form field label (for example "Name of Student"). You can still edit the header text.
* Automatic field mapping now writes the form field labels as sheet headers in row 1 when the form plugin gives labels. Forms without labels keep the field key.
* Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms submissions now carry their field labels for these headers.

= 1.5.0 =
* Sync Rules: the Sheet / Tab name now supports {form_title} and {form_id} placeholders. For example, {form_title} ({form_id}) makes a tab named admission-form (2faaceed) for each form.
* Sync Rules: new "Create a new tab for each form when the tab is missing" checkbox. In OAuth and Service Account modes, the plugin creates the missing tab before it writes the header row and the form row. Characters that Google does not allow in tab names (: \ / ? * [ ]) become a hyphen. The tab name is limited to 100 characters.
* Webhook mode: the Apps Script already creates a missing tab. It still writes no header row in webhook mode.

= 1.4.9 =
* Security: system log rows (form errors, mail errors, plugin errors) are throttled to one row per IP, source, and provider per minute. Visitors cannot flood the log.
* Security: webhook mode adds a leading apostrophe to form values that start with =, +, -, @, tab, or carriage return. The Help page Apps Script now writes new rows as plain text, so form values cannot run as formulas in the sheet.
* Security: the AI endpoint must be a public https:// URL. Loopback, private, link-local (cloud metadata), and reserved addresses are blocked. AI requests now use the WordPress safe HTTP helper and do not follow redirects.
* Security: the saved Service Account JSON key is no longer printed in the Settings or wizard HTML. Leave the field blank to keep it. Use the new checkbox to remove it.
* Security: the Elementor form picker reads JSON only and no longer unserializes PHP objects from post meta.
* Security: the Google account email now comes from Google's userinfo endpoint with the new access token, not from an unverified token claim.
* Log signing key can be set in wp-config.php with WPSUS_LOG_KEY, so the key stays outside the database.
* Uninstall now also removes the new throttle transients.

= 1.4.8 =
* Security: logged-out test-row requests no longer run the test-row handler and no longer write security log rows.
* Security: repeated security log events and failed-login log rows are throttled. Each event writes at most one row per minute, so bots cannot flood the log.
* Security: downloaded CSV files now add a leading apostrophe to cells that start with =, +, -, @, tab, or carriage return. Spreadsheet apps will not run these cells as formulas.

= 1.4.7 =
* New "View / Clear / Download Sheet" card on the Settings page. View the first 500 rows of a tab, clear the data, and download it as a CSV file.
* Clear keeps the header row (row 1) by default. Untick the option to clear the whole tab.
* Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read, clear, or download the sheet.
* Clear actions go to Sync Logs under "Google".

= 1.4.6 =
* Multisite support. Network activation now runs the setup (log table, signing key, default options) on every existing site.
* A new site in the network gets the same setup when it is created.
* Uninstall now removes plugin data from all sites in a multisite network.
* Settings page shows a Multisite note: each site has its own connection, rules, and logs.

= 1.4.5 =
* New "Sheet Columns" card on the Settings page. Load row 1 of a tab, then add, rename, delete, or move columns left and right.
* Column tools use the Google Sheets API connection (OAuth or Service Account). Webhook mode cannot read or change columns.

= 1.4.4 =
* New "Create Spreadsheet & Sheet" card on the Settings page. Create a new Google Spreadsheet with its first tab, or add a new tab to an existing spreadsheet.
* Creating a new spreadsheet needs the Google account (OAuth 2.0) connection and saves the file in your Google Drive.
* Adding a tab works with OAuth and Service Account when the account can edit the sheet.
* Success and failure entries go to Sync Logs under "Google".
* Webhook mode cannot create sheets.

= 1.4.3 =
* Automatic field mapping: the plugin now reads row 1 of the sheet, adds new form fields and mapped column headers, and puts each value under the column with the same header. This works with the Google Sheets API connection (OAuth or Service Account).
* Rules have a new "Automatic field mapping" checkbox. It is on by default.
* Webhook mode still appends values only. Apps Script cannot read row 1.
* README and readme.txt now describe the real mapping features.

= 1.4.2 =
* Form picker now lets you pick more than one form. The picked IDs are saved as a comma-separated list.

= 1.4.1 =
* Form ID now has a picker that lists the forms of the selected form plugin.
* The picker loads again when the form provider changes.

= 1.4.0 =
* Auto-detect the active form plugin and preselect it in new sync rules and in wizard step 4.
* Rule form lists active plugins first and marks them "(active)".
* Sync Rules page shows which form plugin was detected when no rules exist yet.

= 1.3.3 =
* Clearer Apps Script errors. A "could not open the spreadsheet" error now gives the three checks: Spreadsheet ID, sheet sharing, and tab name.
* Help page Mode A now explains sheet access and where to find the Spreadsheet ID.

= 1.3.2 =
* Block Google OAuth on http:// sites with a clear warning. Google accepts only https:// redirect URLs (http://localhost is also allowed).

= 1.3.1 =
* Cleaner wizard connection step: three method cards (Google account, Apps Script, Service Account) and only the fields for the chosen method.
* One primary action: Connect with Google when OAuth is not connected; Save & Continue for manual modes.

= 1.3.0 =
* Added direct connect with Google (OAuth 2.0) in the Setup Wizard and Settings. Use your own Google Cloud OAuth client (Client ID + Client Secret).
* New connection mode "Google account (OAuth 2.0)" uses the Google Sheets API with a saved refresh token.
* Connect, disconnect, token refresh, and clear errors for cancelled sign-in, wrong redirect URI, and expired tokens.
* Added "Google OAuth" source to Sync Logs.

= 1.2.0 =
* Added a first-time Setup Wizard with 6 steps: Welcome, Connection, Test, First rule, AI, Finish.
* Split the admin into Summary, Sync Rules, Settings, Help, and Logs pages with a top navigation bar.
* New UI design: color palette, fonts, cards, stat tiles, tables, and buttons.
* Mobile responsive layout for all pages and the wizard.
* Added "Relaunch the wizard" button on every plugin page.

= 1.1.0 =
* Added Setup Help card, status overview, and prefilled test panel.
* Added signed logs (SHA-256 HMAC) with source filters and signature verification.
* Added error logging for SMTP/mail, forms, plugin fatal errors, AI, and security events.
* Added optional AI summary column for synced rows.
* Hardened webhook URL and Service Account JSON validation; stricter rule sanitizing.

= 1.0.0 =
* First release.
