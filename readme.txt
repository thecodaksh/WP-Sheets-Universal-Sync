=== WP Sheets Universal Sync – Sync WordPress Forms to Google Sheets ===
Contributors: thecodaksh
Tags: google sheets, contact form 7, elementor, wpforms, gravity forms, ninja forms, sync
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically sync form submissions to Google Sheets in real time — 100% free with unlimited rows.

== Description ==

Stop manually exporting CSV files! WP Sheets Universal Sync connects your WordPress site directly to Google Sheets so your team can view live leads and form entries in a clean spreadsheet.

Unlike freemium connectors that lock basic features behind expensive upgrades, WP Sheets Universal Sync gives you unlimited syncing out of the box.

**What You Can Sync:**

* Contact Forms: Capture entries instantly from Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.
* Optional AI Summary: Add a short AI summary column to synced rows with any OpenAI-compatible endpoint.
* Signed Sync Logs: Track errors from Google Sheets, forms, Email / SMTP, AI, security, and WordPress.

**Why Choose WP Sheets Universal Sync?**

* Direct Connection: Data goes straight from your WordPress server to Google's API with a Service Account key, or through your own Apps Script Web App. No third-party middleman servers.
* Custom Field Mapping: Choose exactly which fields appear and arrange column headers in any order.
* Test Row Tool: Send one test row and confirm the connection before going live.
* Developer Friendly: Clean hooks and filters to customize providers and payloads.

**Admin Pages:**

* Summary: connection status, stat cards, recent logs, and quick actions.
* Sync Rules: add and map sync rules.
* Settings: connection mode, test row panel, and optional AI settings.
* Help: setup guides, test option help, field keys, and logs info.
* Logs: signed logs with source filters and signature check.

== Installation ==

1. Upload the wp-sheets-universal-sync folder to the /wp-content/plugins/ directory, or install it directly through the WordPress plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Follow the Setup Wizard, or go to Sheets Sync in your admin menu and connect your Google credentials.
4. Add a Sync Rule with your Spreadsheet ID and tab name, then send a test row.

== Frequently Asked Questions ==

= Is there a limit on how many rows I can sync? =

No. The plugin has zero row limits and is completely free to use.

= Does my data pass through your servers? =

No. All data is sent directly from your WordPress site to Google Sheets. You can use the official Google Sheets API with a Service Account key, or your own Google Apps Script Web App.

= Which form plugins are supported? =

Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.

= Can I add the AI summary column? =

Yes. Add an OpenAI-compatible endpoint, model name, and API key in Settings > AI Summary. Then tick "Add AI Summary column" in a rule. AI is off by default.

== Changelog ==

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
