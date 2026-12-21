# Overview

## What the plugin does

**WP Sheets Universal Sync** sends each new form submission to Google Sheets.
It works with Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, and Ninja Forms.
It writes one row per submission.
It does not change the form or stop the visitor.

The plugin has no row limit, no paywall, and no third-party data server.
The site sends data directly to Google.

## Requirements

| Item | Value |
| --- | --- |
| WordPress | 6.0 or newer |
| PHP | 7.4 or newer |
| PHP OpenSSL | Needed for Service Account JWT signing |
| PHP ZipArchive | Not needed at run time |
| WordPress cap | `manage_options` for all admin pages and AJAX |
| HTTPS | Needed for Google OAuth (except localhost) |

## Main features

1. **Sync rules** — one rule links a form (or all forms of one plugin) to a spreadsheet tab.
2. **Three connection modes** — Google account (OAuth 2.0), Service Account JSON, or Apps Script Webhook.
3. **Auto field mapping** — in API modes, the plugin reads row 1, adds new headers at the end, and puts each value under its matching header.
4. **Field mapping picker** — each mapping row has a dropdown that loads the selected form's fields. The column header fills with the field label.
5. **Tab per form** — the tab name can use `{form_title}` and `{form_id}`. A rule option creates the missing tab.
6. **Extra columns** — optional `Submitted At`, `Page URL`, `Form Source`, and `AI Summary` columns.
7. **Sheet tools** — create a spreadsheet or tab, manage columns, view, clear, and download tab data as CSV.
8. **Signed Sync Logs** — HMAC-signed log rows with source filters and signature check.
9. **System error logging** — captures mail errors, form validation errors, plugin fatal errors, and failed logins.
10. **Setup Wizard** — 6 steps for first setup.
11. **Multisite support** — per-site data, network activation setup, and full uninstall cleanup.
12. **AI summary (optional)** — any OpenAI-compatible chat completions endpoint.

## High-level flow

```
Visitor submits a form
        |
        v
Form plugin hook (CF7 / Elementor / WPForms / Gravity / Ninja)
        |
        v
Provider adapter  ->  normalize()  ->  submission array
        |               (fields, field_labels, form title/id, page URL, time)
        v
WPSUS_Form_Manager::handle_submission()
        |
        v
WPSUS_Sync_Engine::process()
  - load rules, check enabled + provider + form_id match
  - for each rule: sync_to_rule()
        |
        v
WPSUS_Sync_Engine::build_columns()
  - auto columns, mapping, or all fields with labels
        |
        v
WPSUS_Google_Sheets
  - API mode: ensure tab (optional), read row 1, write missing headers, append aligned row
  - Webhook mode: POST JSON to Apps Script (values only)
        |
        v
WPSUS_Sync_Log::add()   (success or failed row with HMAC signature)
```

## Folder layout

```
wp-sheets-universal-sync/
├── wp-sheets-universal-sync.php   Main file: constants, requires, hooks
├── uninstall.php                  Uninstall cleanup
├── readme.txt                     WordPress.org readme and changelog
├── README.md                      Short GitHub readme
├── index.php                      Silence is golden
├── assets/
│   ├── css/admin.css              Admin styles
│   └── js/admin.js                Admin behavior
├── includes/
│   ├── interface-wpsus-form-provider.php
│   ├── abstract-wpsus-provider.php
│   ├── class-wpsus-plugin.php
│   ├── class-wpsus-form-manager.php
│   ├── class-wpsus-sync-engine.php
│   ├── class-wpsus-google-sheets.php
│   ├── class-wpsus-google-oauth.php
│   ├── class-wpsus-settings.php
│   ├── class-wpsus-admin-ui.php
│   ├── class-wpsus-sync-log.php
│   ├── class-wpsus-system-log.php
│   ├── class-wpsus-ai.php
│   └── providers/
│       ├── class-wpsus-provider-cf7.php
│       ├── class-wpsus-provider-elementor.php
│       ├── class-wpsus-provider-wpforms.php
│       ├── class-wpsus-provider-gravityforms.php
│       └── class-wpsus-provider-ninjaforms.php
└── docs/project/                  These docs
```

## Load order

`wp-sheets-universal-sync.php` does this, in order:

1. Defines `WPSUS_VERSION`, `WPSUS_PLUGIN_FILE`, `WPSUS_PLUGIN_DIR`, `WPSUS_PLUGIN_URL`.
2. Requires the interface and abstract provider first.
3. Requires all classes, then the five provider classes.
4. Registers activation and deactivation hooks.
5. On `plugins_loaded` priority 5: `WPSUS_Plugin::maybe_upgrade()` (table check + system log listeners).
6. On `plugins_loaded`: `WPSUS_Plugin::instance()` (build classes, register providers, hook active providers).
7. On `wp_initialize_site` priority 20: `WPSUS_Plugin::activate_new_site()` for multisite.
