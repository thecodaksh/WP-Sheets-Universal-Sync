# WP Sheets Universal Sync — Project Docs

Docs for the WordPress plugin **WP Sheets Universal Sync**.
Version: **1.9.0**. License: GPLv2 or later.

These docs describe what the plugin does, how it is built, and how to test and release it.
They are written in simple English.

## Read in this order

| File | What it covers |
| --- | --- |
| [01-overview.md](01-overview.md) | What the plugin is, main features, requirements, and flow. |
| [02-installation-and-setup.md](02-installation-and-setup.md) | Install, activation, Setup Wizard, and the three connection modes. |
| [03-sync-rules.md](03-sync-rules.md) | Sync rules: fields, tab names, mapping, extra columns, AI summary. |
| [04-form-providers.md](04-form-providers.md) | The five form plugins: hooks, form IDs, field keys, field labels. |
| [05-google-sheets-engine.md](05-google-sheets-engine.md) | How rows reach the sheet, header matching, sheet tools, webhook payload. |
| [06-admin-ui-and-ajax.md](06-admin-ui-and-ajax.md) | Admin pages, scripts, AJAX actions, POST actions. |
| [07-logs-and-monitoring.md](07-logs-and-monitoring.md) | Sync Logs, signatures, throttling, system error listeners. |
| [08-security.md](08-security.md) | Security checks and protections. |
| [09-data-model-and-hooks.md](09-data-model-and-hooks.md) | Options, transients, DB table, custom hooks, provider extension. |
| [10-file-map.md](10-file-map.md) | Every file and its job. |
| [11-testing-and-release.md](11-testing-and-release.md) | Checks done, release steps, known limits, changelog. |
| [12-troubleshooting.md](12-troubleshooting.md) | Common errors and fixes. |
| [13-freemium-strategy.md](13-freemium-strategy.md) | Freemium model, competitor prices (Dec 2026), Pro features, selling plan. |
| [14-competitive-rnd.md](14-competitive-rnd.md) | Deep R&D: competitor strengths, our strengths, gaps scored, priority roadmap (Dec 2026). |
| [15-license-protection-rnd.md](15-license-protection-rnd.md) | R&D: how Elementor Pro licensing works, how nulled copies beat it, and our three-layer protection plan (Dec 2026). |

## Quick facts

- Plugin folder: `wp-content/plugins/wp-sheets-universal-sync/`
- Plugin file: `wp-sheets-universal-sync.php`
- Version constant: `WPSUS_VERSION` = `1.9.0`
- Text domain: `wp-sheets-universal-sync`
- Code prefix: `wpsus_` (functions, options) and `WPSUS_` (classes, constants)
- Form plugins: Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, Ninja Forms
- Data target: Google Sheets (OAuth 2.0, Service Account JSON, or Apps Script Webhook)
- Admin capability: `manage_options`
- REST route: none. The plugin has no REST endpoint.
- Public hooks: `wpsus_register_providers`, `wpsus_log_system_error`
- Automated tests: PHPUnit 10 suite in `tests/` (192 tests). See [11-testing-and-release.md](11-testing-and-release.md).
