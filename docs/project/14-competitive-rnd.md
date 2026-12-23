# Deep R&D: Competitors, Our Strengths, and Where to Work (December 2026)

Research date: 21 December 2026.
This report looks at the WordPress form-to-Google-Sheets market, hosted apps, and our plugin **WP Sheets Universal Sync 1.6.2**.
Prices and install counts change often. Check vendor pages before you decide anything.

This doc answers four questions:

1. What are the similar plugins and apps best at?
2. Where is our plugin best?
3. Where do we need to work?
4. What should we build next, in what order?

---

## 1. The market map

There are four kinds of competitors.

| Group | Examples | What they sell | Typical price |
| --- | --- | --- | --- |
| Single-builder connectors | GSheetConnector (CF7, WPForms, GF, Ninja, Fluent versions), CRM Perks, WPSyncSheets, Sheet Monkey CF7 | One form builder to Google Sheets | Free plugin + Pro $39–$249/yr; lifetime $99–$499 |
| Multi-builder form connectors | SheetLink Forms, Advanced Form Integration (AFI), Bit Integrations (Sheets is one action) | Many form builders to Sheets and other tools | $39–$199/yr; lifetime $119–$499 |
| Automation engines | Uncanny Automator, FlowMattic, WP Webhooks | Many triggers and many actions | $149–$599/yr |
| Form builders + hosted tools | WPForms Pro, Gravity Forms + Gravity Connect, Fluent Forms Pro, Jotform, Fillout, Tally, Zapier, Make, n8n, AppSheet | Sheets as one feature of a bigger product | $79–$399/yr; or per task / per submission |

**Main takeaway:** the market is crowded at the low end ($39–$99/yr) and in automation engines (20k–40k installs).
No single competitor is strong in every area. Most are weak on **silent failures, setup pain, and data fidelity**.

---

## 2. What the main competitors are best at

### GSheetConnector (CF7 Google Sheets Connector, 40,000+ installs, 4.4★, 129 reviews)
- Best at: **brand and trust on WordPress.org**. In the market since 2016. Separate free plugin for each form builder (CF7, WPForms, Gravity Forms, Ninja Forms, Fluent Forms, Elementor, WooCommerce, Forminator).
- Free: real-time sync, field-name header matching, local entry save.
- Pro ($39.50–$249.50/yr, lifetime $139.50 for 1 site): sheet picker and create sheet, rename/disable headers, attachment links, multiple feeds, auto row expansion, rate-limit handling.
- Weak spots from reviews: **silent disconnects and missed rows**, rate-limit and row-limit fixes are paywalled, free version uses a **developer-shared API key** (shared quota), OAuth proxy (`oauth.gsheetconnector.com`) timed out after an update. Support gets strong praise.

### SheetLink Forms (200+ installs, 5.0★ from 1 review; first published March 2026)
- Best at: **generous free plan and reliability features**. Free core with **12 form builders**, unlimited rules and rows, retry queue (5 min / 30 min / 2 h backoff), delivery logs with manual re-send, conditional routing (8 operators), UTM/click-ID capture, mirrors to Excel / Airtable / Notion.
- Connection: one-click OAuth through **SheetLink's own broker** (scope `drive.file`), or own Apps Script webhook.
- Pro $79/yr (3 sites) or $199 lifetime; Agency $199/yr (25 sites) or $499 lifetime; optional Plus add-on $29/mo (AI lead scoring).
- Weak spot: **new product, almost no install base or review history**. OAuth depends on a vendor server.

### Advanced Form Integration (AFI) (9,000+ installs, 4.8★, ~91 reviews)
- Best at: **most complete mapping and operations for the price**. Free: unlimited integrations, conditional logic, activity log with resend. Pro ($39.99–$323.99/yr, lifetime $119.99–$979.99): **update row, upsert, delete row**, all form fields, inbound webhooks, WooCommerce line-item rows.
- Has an optional job queue (Action Scheduler) with pending/failed counters, API call logs with payload and resend, multisite-safe.
- Weak spots: free only maps name/email-type fields; **you must build your own Google Cloud OAuth app**; vendor admits Google Sheets is its **most support-ticket-heavy receiver**.

### Bit Integrations (20,000+ installs, 4.9★, 160 reviews)
- Best at: **price and breadth**. Free: 8 trigger plugins (CF7, WPForms, Elementor Forms, WooCommerce, Bit Form, Bit Social, Bit Assist, Bit CRM), 160+ actions including Google Sheets, unlimited workflows, conditional logic. Starter $39/yr, lifetime ~$132 (1 site).
- Weak spots: **you supply your own Google Cloud OAuth client**; Sheets is **append-only**; Gravity Forms, Fluent Forms and some Sheets actions are Pro.

### Uncanny Automator (40,000+ installs, 4.9★, 157 reviews)
- Best at: **recipes across 138+ plugins and apps**. One-click "Sign in with Google" OAuth, Google file picker, **Create a row / Update a row** actions.
- Weak spots: free plan gives only **250 one-time actions in external apps** (Google Sheets counts as external); Pro is **$199–$599/yr**; no retry queue or header tools; expensive if you only need form → Sheets.

### FlowMattic (paid only, 13,000+ sites claimed)
- Best at: **deep Google Sheets actions** (6 triggers, 19 actions: add, update, delete, clear, lookup row, get/update cell). $149/yr, lifetime $399.
- Weak spots: **no free version**; most expensive entry point; overkill for form → Sheets.

### Gravity Connect for Google Sheets (Gravity Wiz; $59–$349/yr on top of Gravity Forms $59+)
- Best at: **two-way-grade row control**. **Update & Delete Rows** finds rows by a **Lookup Column** (or developer metadata in old versions); renaming or reordering columns does not break mapping; runs **asynchronously via Action Scheduler**; logs errors as **entry notes**; hourly admin alert email; conditional logic per feed; hooks for developers.
- Weak spots: needs two licences (**$118/yr minimum**); OAuth through Gravity Wiz relay; requires a header in every mapped column; attachments need a separate Gravity Connect Drive product.

### WPForms Google Sheets add-on (needs WPForms Pro, $399/yr renewal)
- Best at: **ease for WPForms users**. "Continue with Google" with WPForms' own app (or own Google Cloud app in Advanced Mode), Smart Tags, formulas, conditional logic, create the spreadsheet from WPForms.
- Weak spots: **append-only, no row updates**, only columns that **already exist** in the sheet can be mapped, one Google account at a time, most expensive route into a sheet.

### Fluent Forms Pro ($79/yr for 1 site)
- Best at: **built-in integration for a full form builder**. One-click OAuth, "Map all form fields", conditional logic, strong per-entry API logs and site-wide API logs.
- Weak spots: append-only, runs queued via WP-Cron (if cron is off, rows never land), **editing form labels clears mappings**, adding or freezing columns can break sync, Drive upload is a separate module.

### Hosted apps (Zapier, Make, n8n, Jotform, Fillout, Tally, AppSheet)
- **Zapier**: easiest no-code path, but **1 task per row**; free 100 tasks, then from $19.99/mo for 750 tasks. Column sorting or moving breaks the Sheets link.
- **Make**: cheap entry (10,000 credits ~$12/mo), but polling triggers spend credits even with no data.
- **n8n**: self-hosted free with no per-step fee; the only mainstream tool with a clean **Append or Update (upsert)** row action and duplicate removal.
- **AppSheet** ($5/user/mo): **true two-way** sync — the sheet is the database. Glide Classic (Maker ~$60/mo) also syncs both ways.
- **Hosted form builders** (Jotform, Fillout, Tally, Typeform): zero setup and free Sheets on some plans, but **per-submission caps** (100 to 10,000 per month) and your data leaves your site.
- **Honest split:** hosted tools win on zero setup, payment forms, and true two-way editing. WordPress plugins win on **no per-row fees, flat annual price, data staying on your site and your Google account**.

---

## 3. What users complain about most (the real buying criteria)

From WordPress.org reviews, support threads, Reddit and community forums. These are ranked by how much damage they cause.

| # | Pain point | What users say | Who solves it today |
| --- | --- | --- | --- |
| 1 | **Silent failures: rows missing, no warning, no retry, no log** | "You'll usually be missing ~5% of submissions… Zero warnings." | SheetLink (retry queue), Gravity Connect (async + notes + alert), AFI Pro (queue + resend) |
| 2 | **OAuth breaks after updates, no reconnect button** | "Token may be expired… no button to reconnect." | Shared apps break on vendor side; own Cloud app avoids it |
| 3 | **Google Cloud / Service Account setup is too hard** | "Harder than I expected… not great at navigating the cloud console." | Shared OAuth apps (WPForms, Fluent, SheetLink broker, Gravity Wiz) |
| 4 | **"Google hasn't verified this app" blocks personal Gmail** | Vendor admits it; solved with service accounts | Service Account mode, own verified app |
| 5 | **Vendor OAuth proxy is a single point of failure** | `ERR_CONNECTION_TIMED_OUT` on the vendor OAuth domain | Any plugin that does not depend on a broker |
| 6 | **Duplicate rows** | Stripe + Gravity Forms "dual entry every time"; retried appends duplicate | Gravity Connect lookup column, AFI Pro upsert, n8n upsert |
| 7 | **One-way only: cannot edit or update a sheet row** | "We don't have the ability to update individual rows." | Gravity Connect, AFI Pro, SheetLink Plus, WPForms no, Fluent no |
| 8 | **Mapping fragility: columns must pre-exist, labels vs values flip** | "Only columns that already exist… can be mapped"; label edits wipe mappings | Our auto-map grows headers; Gravity Connect is rename-safe; most others are fragile |
| 9 | **Conditional routing and multiple sheets are gated or missing** | "No way to send one form's data to multiple sheets." | WPForms, Fluent, Quill, Bit, AFI, SheetLink (all paid or limited) |
| 10 | **File uploads land as a URL or break other tools** | Links point at the WP site; upload fires before the file is ready | CRM Perks Pro, Sheet Monkey, Fluent Cloud Storage, GC Drive |
| 11 | **Numbers lose leading zeros and precision** | 17-digit ID becomes `12329082498234100`; ZIP codes lose `0` | Competitors advertise "force text"; Gravity Wiz paid snippet |
| 12 | **Dates and timezone drift** | Dates arrive as `45474.64` or unparseable strings | Few solve it; this is an open gap in the market |
| 13 | **Google API quotas (60 writes/min per user)** | "Some entries are missing" answer: quota | Batched/queued writes; most plugins ignore it |
| 14 | **WooCommerce fidelity** | Status tabs not moving, refunds duplicate rows, HPOS late | GSheetConnector WooCommerce Pro (still has bugs) |
| 15 | **Privacy and update regressions** | Which data is stored? Bad release broke wp-admin login | Few publish a privacy checklist |

**Key insight:** users do not leave bad reviews because of missing features. They leave because **a row did not arrive and nobody told them**.
Reliability is the top product gap in the whole category.

---

## 4. Where our plugin is best (as of 1.6.2)

| Area | Our plugin | Why it matters | Best competitor comparison |
| --- | --- | --- | --- |
| **Free core** | All 5 providers, unlimited rules, unlimited rows, no trialware, no per-row fees, no vendor data server | Trust and value | GSheetConnector is per-builder and paywalls reliability; WPForms needs $399 Pro |
| **Auto field mapping** | Reads row 1, **adds missing headers at the end**, aligns by header, uses field labels when available | Handles form changes without manual column work | WPForms, Fluent and Bit need columns to exist first; Fluent clears mappings on label edits. Only Gravity Connect is also rename-safe |
| **Connection choice** | OAuth (own Google Cloud app), **Service Account JSON**, Apps Script Webhook | Users pick control vs simplicity; no vendor in the data path | Almost nobody documents service accounts; most push a shared vendor OAuth broker |
| **Setup in one plugin** | Field picker, form picker, spreadsheet picker (1.6.2), tab picker with manual fallback, 6-step wizard | Fewer errors for non-technical users | WPForms and Fluent are smooth, but only inside their own builder |
| **Sheet tools** | Create spreadsheet, add tab, **column editor** (add/rename/delete/move), view first 500 rows, clear keeping row 1, CSV download | Users manage the sheet without leaving WordPress | Most put these in Pro or do not have them |
| **Tab per form** | `{form_title}` / `{form_id}` placeholders + auto-create missing tab | One rule covers all forms, clean tab per form | Rare; AFI and SheetLink have partial versions |
| **Security and audit** | HMAC-signed logs, log signature check, formula-injection guards on webhook / CSV / API, RAW writes, secret masking, OAuth state check, SSRF-safe AI endpoint, log throttling | Strong for a free plugin; few competitors mention any of this | Reviews show security holes elsewhere (shared keys, no re-auth) |
| **Logs** | 9 source filters, status filter, search, numbered pages, provider names, short sheet IDs, full message view | Debugging without server access | CRM Perks and Fluent log well; GSheetConnector free logs little |
| **System error logging** | Catches mail, form validation, CF7 mail, plugin fatals, failed logins | One place to see site problems that affect leads | No competitor in this niche does this |
| **AI summary** | Optional per-rule AI column with any OpenAI-compatible endpoint and **user's own key** | Useful, private, no markup | SheetLink Plus charges $29/mo for hosted AI |
| **Multisite** | Per-site data, network activation setup, full uninstall cleanup, new sites auto-setup | Agencies and colleges | Rare; AFI documents multisite, most do not |
| **Extensibility** | GPL, provider filter, public error logging hook | Agencies can add form builders | Some have hooks (Gravity Connect), most are closed |
| **Data ownership** | Data goes from the site direct to Google; no vendor server; optional self-hosted Apps Script | Privacy and GDPR story | SheetLink, Gravity Connect, WPForms, Fluent all route OAuth through a vendor server |

**One-line position:** *The free, private, security-minded connector that grows your columns for you and never charges per row.*
That position is real and defensible against every competitor above.

---

## 5. Where we need to work (scored)

Ratings are 1 (weak) to 5 (strong), from the research above and our 1.6.2 code. Estimates, not lab tests.

| Dimension | Us | Best in class | Gap |
| --- | --- | --- | --- |
| Free value and pricing | 5 | SheetLink, Bit Integrations | None today; will drop once Pro launches unless free core stays strong |
| Auto field mapping | 5 | Gravity Connect 5 | None; protect it |
| Security and audit | 5 | (nobody close) | None; keep as marketing story |
| Sheet tools in admin | 5 | (nobody close) | None |
| Connection options | 4 | Fluent/WPForms for ease; us for control | Setup ease gap (see below) |
| Logs | 4 | SheetLink, AFI, Fluent | No log export, 2,000-row cap, no value payload |
| Provider coverage | 3 | SheetLink 12 builders, GSheetConnector 10+ | Missing Fluent Forms, Formidable, Forminator, JetFormBuilder, Bricks, WS Form, WooCommerce |
| Reliability (queue, retry, alerts) | 1 | SheetLink, Gravity Connect, AFI Pro | **Biggest gap.** Sync is inline; failure = one log row only |
| Dedupe, update, delete rows | 1 | Gravity Connect, AFI Pro, n8n | No row identity, no upsert, append only |
| Conditional logic / routing | 2 | WPForms, Fluent, Bit, AFI, SheetLink | We match only provider + form ID; several matching rules give multi-destination, but no field conditions |
| Data type fidelity (dates, text, formats) | 2 | AFI (cell formats), Gravity Wiz (force text) | Submitted At is UTC ISO only; no timezone/format option; no force-text switch; no UTM/IP capture |
| Attachments to Drive | 1 | CRM Perks Pro, Sheet Monkey, Fluent | Only URL strings; multiple files flattened with `, ` |
| Entries view in WordPress | 1 | Fluent, CRM Perks, WPForms | Logs store no form values; no resend from log; no entries table |
| Setup ease (OAuth) | 2 | WPForms, Fluent, SheetLink | User must build a Google Cloud project (OAuth/Service Account) or deploy Apps Script |
| Quota handling and performance | 2 | AFI (queue), SheetLink (batching) | 2–3 API calls per row inline, no header cache, no 429 backoff, no batching |
| Spreadsheet picker | 3 | WPForms picker, Gravity Connect | Needs Drive API enabled and reconnect; lists 50 newest; no search; long error text cut in select |
| Distribution and social proof | 1 | GSheetConnector 40k, Automator 40k, Bit 20k | Not on WordPress.org yet; no reviews, no install base |
| Pro/business layer | 1 | All | No Pro yet; free-forever readme copy and licence wrapper ready (Dec 23), no update server |

**Do not weaken:** auto mapping, security, sheet tools, no-per-row-fee promise, and privacy (no vendor server in the data path).

---

## 6. Priority roadmap

Ordered by **impact on the top user pain points** and **fit with our strengths**. The first three close the biggest real gaps.

### P0 — Trust and reach (next 2–3 weeks)

1. **Ship to WordPress.org.** Nothing else multiplies until users can find and install it. Add screenshots, banner, FAQ, and the comparison copy from `13-freemium-strategy.md`. Keep the listing clean of locked features (guideline 5).
2. **Fix the "% of rows missing" story before it becomes our story.**
   - Add **automatic retry with backoff** for failed rows: store the failed payload, retry at 5 min / 30 min / 2 h via WP-Cron or Action Scheduler, then mark failed.
   - Add a **"Resend" button** on failed log rows and a **failed-sync email alert** (once per hour per site, opt-in).
   - Add **429 / quota handling**: retry with backoff on HTTP 429/5xx, and cache the row 1 header per tab for a few minutes to cut reads by half.
   - This is the #1 complaint about the market leader. Doing it in the free core or a low-cost Pro makes us the safe choice.
3. **Update `readme.txt` copy** before any Pro launch: remove "100% free / everything free" promises from the FAQ and description, replace with "core sync free forever, no per-row fees". Mention this in the 1.6.x or 1.7.0 changelog when it happens.
4. **Make OAuth setup easier without a vendor data server.**
   - Add a **step-by-step Google Cloud checklist with screenshots** inside the plugin (already partly there) and a "copy redirect URI" button.
   - Offer **Service Account as the default quick path** for the common "one sheet, one site" case (it skips app verification and the "Google hasn't verified this app" screen). We are one of the few plugins that has it.
   - Later, if users ask, add an optional shared OAuth broker like SheetLink/Gravity Connect, but only as an opt-in that still writes rows site → Google.

### P1 — Close the feature gaps users pay for (4–8 weeks)

5. **Row identity and updates (two-way-ready):**
   - Add a hidden `_wpsus_id` lookup column option (or use the form entry ID) and an **update mode**: when a form entry is edited/trashed, update/delete the matching sheet row.
   - Add **dedupe on retry**: never append the same submission twice.
   - This is Gravity Connect's and AFI Pro's strongest paid feature, and the market's clear direction ("two-way sync is becoming the premium tier").
6. **Conditional logic per rule:** simple field/operator/value conditions (equals, not equals, contains, is empty, numeric comparisons) plus an OR group. Rules already allow multiple matches; conditions make routing real and replace "one rule per form ID" hacks.
7. **More form builders:** Fluent Forms first (cheapest, most requested, $79 Pro with Sheets built in but weak), then Formidable Forms, Forminator (free built-in Sheets today is its only free rival), JetFormBuilder, Bricks, WS Form. Provider filter already exists; each is one adapter file.
8. **Data fidelity controls:**
   - Submitted At format choice (ISO, site timezone, custom format) and a timezone selector.
   - Per-column "send as plain text" switch for phone, ZIP, ID, IP fields.
   - Optional UTM / gclid / page URL capture (SheetLink and CRM Perks Pro sell this).
9. **Attachments:** add files to a Drive folder and write the link (OAuth scope `drive.file` is the smallest fit), not just a URL. Multiple files: one link per line or comma-separated, configurable.
10. **Entries and log export:** log the row payload (with a privacy switch), add "Resend to sheet" from the failed row, export logs to CSV, keep logs longer than 2,000 rows (Pro).

### P2 — Differentiation and business (after P1)

11. **Pro launch** with the freemium split in `13-freemium-strategy.md`: OAuth one-click (own app or broker), retry + alerts (if not free), two-way sync, Entries page, conditional routing, WooCommerce, extra providers, Drive attachments, agency plan.
    - Put upgrade hints only on plugin screens; never block a form submission.
12. **WooCommerce sync:** orders → Sheets with row updates on status change, HPOS declared, refunds/variations handled. Competitors' WooCommerce connectors still have visible bug history; reliability is the way in.
13. **One-click sheet setup:** improve the picker: search box, show more than 50, handle missing Drive API with a direct link to enable it, and show the full error as a line under the select (not only in `title`).
14. **WP-CLI and config export/import:** export rules/settings JSON, import on another site, bulk backfill from stored entries. Agencies want this; almost no competitor has WP-CLI.
15. **Network dashboard for multisite:** status per site, rules overview, one place to connect.
16. **Docs and local language:** keep the simple English docs; add Hindi/Marathi guides and INR pricing if selling in India (college admissions season January–March).

### P3 — Watch list (do only if the market moves)

- **AI mapping suggestions** ("this field looks like Email → column Email"): competitors are starting it; our AI summary column already gives us the plumbing.
- **Notion / Airtable destinations**: SheetLink mirrors to them; it is a new product, not an upgrade.
- **Google Sheets formulas/edit-row confirmation flows**: wait for user demand.
- **AppSheet-style true two-way editing**: too big for now; row update/delete is the 80% version.

---

## 7. Quick comparison table

| Feature | Us (1.6.2) | GSheetConnector | SheetLink Forms | AFI | Bit Integrations | Gravity Connect | WPForms add-on | Fluent Forms |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Free multi-builder plugin | Yes (5) | No (per builder) | Yes (12) | Yes (limited fields) | Yes (8 triggers) | No | No | No |
| Service Account auth | Yes | Yes (paid tier) | No | No | No | No | No | No |
| Self-hosted webhook (no vendor server) | Yes | No | Yes (classic) | No | No | No | No | No |
| Auto-add missing headers | Yes | Partial | Partial | Yes | Yes | Yes | No | No |
| Tab picker | Yes (1.6.2) | Pro | Yes | Yes | Yes | Yes | Yes | Yes |
| Spreadsheet picker | Yes (needs Drive API) | Pro | Yes | Yes | Yes | Yes | Yes | Yes |
| Auto-create tab | Yes | Pro | Yes | Yes | Partial | Yes | Yes | No |
| Column editor in WP | Yes | Pro (header tools) | No | No | No | No | No | No |
| View / clear / CSV download | Yes | No | No | No | No | No | No | No |
| Signed logs + signature check | Yes | No | Logs (no signing) | Logs | Timeline | Entry notes | No | API logs |
| Retry queue | **No** | Pro (partial) | Yes | Pro (queue) | No | Yes (async) | No | No (cron queue) |
| Email alert on failure | **No** | No | Yes (after 3 fails) | Hooks | Pro | Yes (hourly) | No | No |
| Update / delete sheet rows | **No** | No | Plus | Pro | No | Yes | No | No |
| Conditional logic | **No** | Pro | Yes | Yes | Yes | Yes | Yes | Yes |
| Multiple sheets per form | Yes (multiple rules, no conditions) | Pro | Yes | Yes | Yes | Yes | Partial | Yes |
| Two-way sheet → WP | **No** | No | Plus | No | No | Partial | No | No |
| WooCommerce | **No** | Separate Pro | Pro | Pro | Pro action | No | No | No |
| AI column/summary | Yes (own key) | No | Plus ($29/mo) | No | No | No | No | No |
| Multisite | Yes | Unknown | Overview (Pro) | Yes | Unknown | Unknown | Unknown | Unknown |
| Formula-injection protection | Yes (all paths) | Unknown | Yes (webhook) | Unknown | Unknown | Unknown | Unknown | Unknown |
| Price | Free now | $39.50–$249.50/yr | $79–$199/yr | $39.99–$323.99/yr | $39/yr | $59–$349/yr + GF | $399/yr (Pro) | $79/yr |

Cells marked "Unknown" are not documented in the sources checked. "Partial" means limited or only one direction/mode.

---

## 8. Decision summary

- **Market gap:** the market leader has 40k installs, 4.4★, and a public reputation for silent misses and paywalled reliability. The rest are either new (SheetLink, 200 installs), expensive (Automator $199, FlowMattic $149), or require a lot of Google Cloud work (AFI, Bit).
- **Our best ground:** free multi-builder core + automatic header-growing mapping + three connection modes including Service Account + private direct-to-Google data path + security and audit features nobody else has + built-in sheet tools. Keep all of it free or clearly explained.
- **Our biggest weak spot:** **reliability**. Sync runs inline on form submit. A failed row is only a log entry: no retry, no alert, no resend, no dedupe. Fix this before selling anything, because one bad review about missing leads erases the trust advantage.
- **Second weak spot:** **row updates / conditional logic / data-type controls**. These are the features competitors charge for and users ask for.
- **Third weak spot:** **distribution**. No install base yet. WordPress.org launch is the cheapest growth lever.
- **Do next:** (1) WordPress.org listing and copy fix; (2) retry queue + resend + failure alert + 429 backoff; (3) easier setup path (Service Account quick start + Cloud checklist); (4) row update/delete with lookup column; (5) conditional logic; (6) Fluent Forms and 2–3 more providers; (7) Pro launch and wooCommerce. See `13-freemium-strategy.md` for pricing and Freemius setup.

**Phase status (22 December 2026):** Phase 1 reliability work is built and tested in **1.7.0**: retry queue with 5 min / 30 min / 2 h backoff, Resend button on failed log rows, optional failure alert email, clear 429/5xx busy errors, and a 10-minute row 1 header cache. Phase 2 setup ease is built and tested in **1.8.0**: Service Account JSON is the wizard quick start and preselected on a fresh setup, the plugin shows the saved service account email with a Copy email button, Settings has a Google Cloud Setup Checklist card with direct links for all three modes, and the OAuth checklist has a Copy URI button. Phase 3 row identity is built and tested in **1.9.0**: each submission has a stable row key, each rule has a lookup column (default `_wpsus_id`), a sync updates the matching row instead of appending a duplicate on retry or resend, Gravity Forms entry edits update the row and entry deletes remove it, and delete/update failures use the retry queue. Phase 0 preparation is built and tested on 23 December 2026: `WPSUS_License` wrapper (Free by default, filters ready for Freemius, no feature locked), the Entries data layer (`wpsus_entries` table filled by the sync engine, retry success updates the entry), and the readme/README copy update to the free-forever core promise with the free/Pro split written in `13-freemium-strategy.md`. Next phases: conditional logic per rule, more form providers (Fluent Forms first), data fidelity controls, WordPress.org launch.

---

## Sources (checked December 2026)

- WordPress.org plugin pages and reviews: `sheetlink-forms`, `cf7-google-sheets-connector`, `integration-for-contact-form-7-and-google-sheets`, `advanced-form-integration`, `bit-integrations`, `uncanny-automator`, `wp-webhooks`, `contactsheets-lite`, `cf7-to-google-sheets`, `gsheetconnector-wpforms`, `wp-gravity-forms-spreadsheets`.
- Vendor pages: sheetlinkwp.com (pricing, features, docs, GDPR guide), gsheetconnector.com (Pro, service accounts, changelogs), advancedformintegration.com (pricing, Google Sheets docs, troubleshooting, conditional logic), bit-integrations.com (pricing, guides), automatorplugin.com (pricing, Sheets KB), flowmattic.com (pricing, Sheets integration), wpforms.com (pricing, Google Sheets add-on docs, permissions), gravitywiz.com (Gravity Connect pricing and docs), fluentforms.com (pricing, Google Sheets docs, troubleshooting, cloud storage), ninjaforms.com, formidableforms.com, quillforms.com, jotform.com, fillout.com, tally.so, typeform.com.
- Automation and price trackers: zapier.com (plans, rates, Sheets help), make.com, n8n.io (pricing, Sheets node docs), airtable.com, glideapps.com, appsheet.com, notion.com; mealley.com, gtmfolio.com, saascritique.com, appterly.com, formlova.com, taptester.com, quillforms best-Google-Sheets-form-builders (Dec 2026).
- Technical references: developers.google.com (Sheets API limits), gravitywiz.com documentation (lookup column, Action Scheduler, entry notes), afi docs (multisite, job queue), developer.wordpress.org detailed plugin guidelines (trialware), make.wordpress.org plugin review checklist.
- Community and reviews: WordPress.org support threads (missing entries, OAuth timeout, duplicate entries, date formats, force text, file-attachment links, multi-sheet requests), community.gravityforms.com threads, Reddit r/Wordpress threads.
- Our own docs: `01` (overview), `03` (sync rules), `04` (form providers), `05` (sheets engine), `07` (logs), `08` (security), `09` (data model), `13` (freemium strategy).
