# WP Sheets Universal Sync

**WP Sheets Universal Sync** is a lightweight, free, and open-source WordPress plugin that syncs your form submissions directly to Google Sheets in real time — with zero row limits or paywalls.

## ✨ Key Features

- **Real-Time Auto Sync**: Appends a row in Google Sheets the moment a form is submitted.
- **Completely Free & Unlimited**: No hidden fees, row caps, or "Pro" locks for essential syncing features.
- **Custom Column Mapping**: Map any form field key directly to a specific spreadsheet column.
- **Multi-Plugin Compatibility**: Works with Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.
- **Two Connection Modes**: Use an Apps Script Webhook URL or connect directly with a Google Service Account JSON key.
- **Test Row Tool**: Send a test row to check the connection before you collect live submissions.
- **Signed Sync Logs**: Errors from Google Sheets, forms, Email / SMTP, AI, security, and WordPress go to Sync Logs. Every log row has a SHA-256 signature (HMAC) to detect changes.
- **Optional AI Summary**: Add a short AI summary column to synced rows with any OpenAI-compatible endpoint.
- **Setup Wizard**: A 6-step wizard helps you connect Google Sheets, test the connection, and add your first sync rule.

## 🚀 Installation

1. Download the latest release `.zip` from the Releases tab, or clone this repository into your `wp-content/plugins/wp-sheets-universal-sync/` directory.
2. Activate **WP Sheets Universal Sync** through the Plugins menu in WordPress.
3. Follow the Setup Wizard, or open **Sheets Sync > Settings** and paste your Apps Script Web App URL or your Google Service Account JSON key.
4. Add a Sync Rule (form provider, Spreadsheet ID, tab name) and send a test row.

## 🤝 Contributing

Contributions, bug reports, and feature requests are welcome! Feel free to open an issue or submit a pull request.

## 📄 License

Licensed under the GPLv2 or later. Free for personal and commercial projects.
