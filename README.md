# WP Sheets Universal Sync

**WP Sheets Universal Sync** is a lightweight, free, and open-source WordPress plugin that syncs your form submissions directly to Google Sheets in real time — with zero row limits and no per-row fees. The core sync is free forever. A Pro add-on for power tools (one-click Google connect, two-way sync, an Entries list) is planned for later. It supports Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.

## ✨ Key Features

- **Automatic Field Mapping**: In Google Sheets API mode (OAuth or Service Account), the plugin reads row 1 of the sheet, adds new form fields as column headers, and puts each value under the column with the same header. You can also set a manual mapping from form field key to column header.
- **Create Spreadsheet & Sheet**: Create a new Google Spreadsheet with its first tab, or add a new tab to an existing spreadsheet, from the Settings page. Creating a new spreadsheet goes to your Google Drive and needs the Google account (OAuth 2.0) connection. Adding a tab works with OAuth and Service Account. Webhook mode cannot create sheets.
- **Add / Edit / Delete / Reorder Columns**: On the Settings page, load row 1 (the headers) of a tab and add, rename, delete, or move columns left and right. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read or change columns.
- **View / Clear / Download**: On the Settings page, view the first 500 rows of a tab, clear the data (optionally keeps row 1 headers), and download the data as a CSV file. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read, clear, or download the sheet.
- **Submission Date & Time**: Automatically adds a column with form submission timestamps for better data tracking and entry management.
- **Multisite Ready**: Each site in a WordPress multisite network keeps its own connection, rules, and Sync Logs. Network activation runs the setup on every existing site. New sites get the setup automatically. Uninstall removes plugin data from all sites.
- **Direct Sheet Access from Dashboard**: View, clear, or download your connected Google Sheets right from the Settings page in the WordPress admin area. Manage data, export reports, or clear old entries without switching to Google Sheets.
- **Secure Google OAuth Authentication**: Connect safely with Google's official OAuth authentication. Your data stays protected with industry-standard security, with seamless access between Elementor Forms and Google Sheets.
- **No-Code Setup — No Technical Skills Required**: No APIs, scripts, or technical skills needed. Set up the integration in a few clicks and start syncing form submissions with Google Sheets right away.
- **AI Platform Connector**: Connect directly to Claude, ChatGPT, Gemini AI, and other AI platforms.

## 🚀 Installation

1. Download the latest release `.zip` from the Releases tab, or clone this repository into your `wp-content/plugins/wp-sheets-universal-sync/` directory.
2. Activate **WP Sheets Universal Sync** through the Plugins menu in WordPress.
3. Follow the Setup Wizard, or open **Sheets Sync > Settings** and connect your Google account with secure OAuth (or paste your Google Service Account JSON key).
4. Add a Sync Rule with your Spreadsheet ID and tab name. The plugin creates the sheet columns for your form fields automatically. Send a test row to finish.

## 🤝 Contributing

Contributions, bug reports, and feature requests are welcome! Feel free to open an issue or submit a pull request.

## 🛠 Developer and Support

- **Developer:** [The Codaksh Dev](https://codaksh.com/)
- **Support email:** [info@codaksh.com](mailto:info@codaksh.com)
- **Website:** [https://codaksh.com/](https://codaksh.com/)

The Codaksh Dev is a web and mobile app development agency in Mumbai and Thane, India. The team builds websites, WordPress plugins and themes, mobile apps, custom software, AI agents and automation, and SEO.

For plugin support, bug reports, or custom development, email [info@codaksh.com](mailto:info@codaksh.com).

## 📄 License

Licensed under the GPL-2.0-or-later (GPLv2 or later). Free for personal and commercial projects. See [LICENSE](LICENSE) for the full license text.
