# Freemium Strategy and Market Research (December 2026)

Research date: 21 December 2026. Prices and fees change often. Check each vendor page again before you set prices.

This doc covers:

1. What competitors sell and at what price.
2. How the WordPress plugin market works in 2026–2027.
3. The recommended freemium model for WP Sheets Universal Sync.
4. What buyers pay for and what makes them upgrade.
5. How to build the Pro version and licence system.
6. Launch plan, pricing tests, and numbers to watch.

---

## 1. Competitor snapshot

### Direct competitors: form submissions to Google Sheets

| Product | Free plan | Cheapest paid plan | What Pro adds | Notes |
| --- | --- | --- | --- | --- |
| **SheetLink Forms** | Core plugin free on unlimited sites: 12 form builders, unlimited rules, unlimited submissions, field mapping, retry queue, delivery logs, conditional routing, UTM capture, mirrors to Excel / Airtable / Notion | **$79/yr** (3 sites) or **$199 lifetime**. Agency **$199/yr** or **$499 lifetime** (25 sites). Optional "Plus" add-on **$29/mo** or $290/yr | Two-way sync (sheet edits back to WordPress), WooCommerce sync, 5 extra form builders, multi-destination routing, multi-CRM routing, import past entries | Free tier is very strong. Pro sells outcomes, not limits. Hosted AI lead scoring is a separate subscription. |
| **Bit Integrations** | 8 trigger plugins (Contact Form 7, WPForms, WooCommerce, Elementor forms…), 160+ actions, unlimited integrations, Google Sheets action free | **$39/yr** (1 site, regular) or **$132 lifetime**. Agency **$132/yr** (unlimited sites) | Remaining trigger plugins (Gravity Forms and others), extra actions, custom triggers, incoming webhooks | Low price, wide free tier. Wins by being the "all connectors" tool. |
| **Advanced Form Integration** | Free plugin covers many form-to-Sheets pairs | **$39.99/yr** | Pro features, more integrations | Price anchor at the low end. |
| **FlowMattic** | – | **$149/yr** | Workflow automation | Automation tool, not a form connector first. |
| **Uncanny Automator** | Free plugin with limited triggers and actions | **$199/yr** | Pro triggers and actions | Automation platform. |
| **Fluent Forms Pro** (form builder) | Form builder free, Google Sheets **not** included | **$79/yr** (1 site), $159/yr (5 sites), $299/yr unlimited | Google Sheets integration only in Pro | The integration is a reason to buy the whole form builder. |
| **Gravity Forms + Gravity Connect (Google Sheets)** | – | **$59 + $59 = $118/yr** | Two plugins needed | Gravity Wiz sells the Sheets connector as a separate add-on. |
| **WPForms Pro** | WPForms Lite has 5M+ installs | **$399/yr** at renewal (first year often ~$159 for 5 sites) | Google Sheets add-on needs Pro or higher | The most expensive route. Users look for a cheaper connector. |
| **Ninja Forms Pro** | Basic form builder free | ~**$199/yr** regular | Add-ons | Same pattern. |
| **Quill Forms** | – | **$99/yr** plugin, or $9/mo hosted | Built-in Sheets | Hosted form builder with Sheets built in. |
| **Sheet Monkey / Jotform / Fillout** (hosted) | Free, **100 submissions per month** (Jotform, Sheet Monkey) or **1,000 per month** (Fillout) | Monthly plans | More submissions | Hosted tools meter submissions. WordPress plugins compete by *not* metering. |

### Price anchors from the wider market

- A 2026 study of 162 WordPress plugins: the **median cheapest yearly plan is $59**. 43% are under $50, 39% are $50–$99. Only about 18% offer a lifetime plan.
- Roughly 60% state a refund window; most often **14 days**.
- WordPress buyers who replied to 2026 pricing threads said the comfort band for a **single-site annual licence is about $79–$100 per year**. Many said they prefer annual invoices over monthly and buy at different times of the year.
- Typical free-to-paid conversion is **0.5%–2%** of free users. Treat any higher number as an assumption until your own data exists.
- Lifetime pricing rule: **3× to 4× the yearly price**. At a 50% renewal rate only about 6 of 100 buyers renew four years in a row, so a cheap lifetime deal loses money.

### Selling platforms and fees (2026)

| Platform | Fee | Good for | Caution |
| --- | --- | --- | --- |
| **Freemius** | **3.8% + $0.50** per sale, **+2.3% for WordPress products** = about 6.1% + $0.50, plus payment gateway fees | Free plugin on WordPress.org that needs checkout, licensing, tax (merchant of record), automatic updates, and subscription recovery | Total cost is higher than the 3.8% headline. Progressive: rate drops as revenue grows (to 0.5% above $100k/month). |
| **Paddle** | 5% + $0.50 | Merchant of record, billing | Licensing and update server are not included; you build or rent them. |
| **Stripe Managed Payments** | 3.5% + processing fees (eligible sellers) | Merchant of record for Stripe sellers | Not available in every country. You still need a licence and update layer. |
| **Easy Digital Downloads + Software Licensing** | $299.50 intro / $599 regular per year (Professional pass) | Full control, own store | You handle VAT/sales tax and updates yourself. |
| **WooCommerce + API Manager** | Core free + $199/yr extension | You already run WooCommerce | Same tax and update work. |
| **Lemon Squeezy** | **Do not use** | – | New sign-ups closed on 16 November 2026; payments stop on 31 March 2027. |

**Pick for 2027: Freemius.** The main reason is not the checkout. It handles EU VAT and US sales tax as merchant of record, ties a licence key to the site, delivers updates, and runs renewals and failed-payment recovery. For a one-person team the ~6% fee is cheaper than the hours spent on tax, licences, and an update server. Move to Paddle + own updater only if you need to cut fees at high volume and can carry the tax work.

---

## 2. What the 2026–2027 buyer expects

1. **Free must be actually useful.** Competitors give away unlimited rules, unlimited rows, and core sync. A crippled free tier gets bad reviews on WordPress.org and low installs.
2. **No per-row or per-submission fees.** Hosted tools charge per submission; WordPress plugin users pick self-hosted tools to avoid this. Keep "unlimited rows" as a promise.
3. **Privacy and data ownership.** The data goes from the user's own site to their own Google account, not through your server. State this on the listing and pricing page.
4. **One-click connect.** OAuth setup is the biggest setup hurdle. Many users will pay to skip Google Cloud console steps if the connection is still their own account.
5. **Annual, not monthly.** WordPress buyers prefer one yearly invoice. Offer annual first; monthly only as a secondary option for agencies.
6. **Renewals should be honest.** Show the renewal price on the pricing page. Send reminders at 30, 7, and 1 day before.
7. **Lifetime only as a premium option.** Price it at 3×–4× annual. Do not use it as the main plan.
8. **14-day money-back guarantee.** Most competitors state one. It removes risk on a $79 decision.
9. **Support and updates are part of the product.** "Works with WordPress 7.x, PHP 8.3, CF7 6.x" statements matter.
10. **AI is an add-on, not a price bump on everyone.** Some users want AI summaries, some do not. Sell AI as an optional Pro feature or a separate low-cost hosted add-on.
11. **WordPress.org is the main discovery channel.** Plugins rank for searches like "contact form 7 to google sheets". The free listing is the top of the funnel.

---

## 3. Recommended model: open-core freemium

The plugin used to say "100% free with unlimited rows". That was a good trust message, but it left no paid product. The promise is now **"the core sync is free forever; pay for power tools"**, the same model SheetLink uses.

### Free (plugin on WordPress.org, GPL, unlimited sites) — shipped in 1.9.0

Everything already in the free plugin stays free. Do not take any of it back.

- All 5 form providers: Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, Ninja Forms.
- Unlimited sync rules, unlimited forms, unlimited rows. No per-row or per-submission fees.
- Field mapping picker, automatic header mapping with field labels, `{form_title}` / `{form_id}` tab names, auto-create missing tab.
- Row identity: lookup column (default `_wpsus_id`), update instead of duplicate append, Gravity Forms entry edit/delete sync.
- All 3 connection modes: Apps Script Webhook, Service Account JSON, and Google account (OAuth 2.0) with the user's own Google Cloud app.
- Reliability: retry queue (5 min / 30 min / 2 h), Resend button on failed log rows, optional failure alert email (at most one per hour).
- Sheet tools: create spreadsheet, add tab, column editor, view / clear / CSV download, spreadsheet and tab pickers.
- Sync Logs: last 2,000 rows, source and status filters, search, signature check, signature verify. Plus System error logging.
- Send test row.
- Optional AI summary with the user's own AI API key.
- Multisite support.
- Basic support through the WordPress.org forum.

### Pro (planned, separate add-on: Sheets Sync Pro)

Sell new jobs, not removed limits. Every Pro item must be something the free plugin does not do today.

| Feature | Why it sells |
| --- | --- |
| **Google account one-click connect with our shared Google app** | Removes the hardest setup step: no Google Cloud project. It needs our auth server, so the Google client secret never ships in the plugin (see `15-license-protection-rnd.md`). The user's own-app OAuth stays free as a fallback. |
| **Entries page in WordPress** | List, search, filter (form, provider, date range, status), column picker, sorting, row detail, CSV export, and resend. The data layer ships in Free (Phase 0); the page is Pro only. |
| **Two-way sync** | Edit or add a row in the sheet and update the WordPress entry (for example mark a lead as contacted). |
| **Conditional logic per rule** | Only send rows that match field rules (equals, contains, is empty, number compare) and pick the destination per condition. |
| **WooCommerce sync** | Orders and customers to Sheets. |
| **More form builders** | Fluent Forms, Formidable Forms, JetFormBuilder, Bricks, MetForm, HappyForms. |
| **Log export and longer retention** | CSV export of Sync Logs and keep more than the free 2,000 rows. |
| **Priority support** | 1–2 business days. |

Notes on the split:

- Free already covers "multi-destination" through several rules on one form. Pro sells conditional routing, not a limit on rules.
- Free already has the retry queue, failure alerts, own-app OAuth, and all sheet tools. Those are trust builders, not paywall items. Do not move them behind Pro.
- The Pro add-on is a separate plugin that needs the Free plugin. The Free ZIP on WordPress.org has no Pro code and no locked screens (guideline 5).
- `WPSUS_License` Pro feature slugs: `oauth_one_click`, `two_way_sync`, `entries_page`, `conditional_logic`, `woocommerce_sync`, `extra_providers`, `log_export`, `priority_support`. A Pro add-on can add its own with the `wpsus_license_pro_features` filter.

### Agency / Unlimited (later, after first sales)

- 25 sites, white-label option, network dashboard, priority support.
- Sell only when customers ask for multi-site licences.

### Pricing

| Plan | Launch price (first 6 months) | Regular price |
| --- | --- | --- |
| Free | $0 | $0 |
| Pro, 1 site | **$49/yr** | **$79/yr** |
| Pro, 5 sites | **$99/yr** | **$149/yr** |
| Agency, 25 sites | **$149/yr** | **$199/yr** |
| Lifetime (optional, 3 sites) | – | **$249** one time (about 3× the yearly) |

Notes:

- $79/yr stays inside the $79–$100 comfort band and undercuts WPForms Pro ($399) and Gravity Forms + Connect ($118) as a bundle. It matches Fluent Forms Pro and SheetLink Pro.
- A launch price of $49/yr (or a 40% first-year coupon) makes early reviews and case studies easier. Clearly mark that renewal is $79/yr.
- Add a **14-day money-back guarantee**.
- Add **monthly billing only later** ($9/mo) if agencies ask for it.
- Do not charge per row or per submission. Keep "no per-row fees" as the core message.

### Optional hosted add-on (phase 4)

- **AI Lead Scoring / AI Summary Pack**: $19–$29/mo. You pay the AI provider and manage usage. Keep the bring-your-own-key option in Pro so privacy-minded users stay happy.

### Copy status (updated 23 December 2026)

`readme.txt` and `README.md` now say:

> "Core sync is free forever: all 5 form plugins, unlimited rows, unlimited rules, retry queue, failure alerts, sheet tools, and all 3 connection modes. A Pro add-on is planned for power tools such as one-click Google connect, two-way sync, and an Entries list."

The readme FAQ has an "Is there a Pro version?" answer, and the old "100% free / completely free" wording is gone. Keep the unlimited rows promise. A Pro item must not remove anything listed in the Free section above.

---

## 4. What users will pay for (ranked)

1. **Finding and acting on a lead.** The retry queue and alerts stay free as trust builders. Pro sells the Entries page (search, filter, export, resend) that turns the stored rows into a usable list.
2. **Two-way sync and entries in WordPress.** Editing a sheet row or an entry inside WordPress is a new job the plugin does, not a limit removed.
3. **Skipping setup pain.** One-click OAuth connect with a shared Google app. Service Account JSON is too hard for many site owners.
4. **One tool for every form plugin.** Sites change form builders and agencies manage many. Extra providers (Fluent Forms, Formidable, JetFormBuilder) drive upgrades for agencies.
5. **WooCommerce orders to Sheets.** A different buyer, with budget.
6. **Multi-site licence and priority support.** Agencies and colleges buy the Agency tier.

Rules of thumb:

- Price the Pro feature that **makes money or saves money**. Leave limits off the core sync path.
- Put the upgrade trigger only where the Pro job fits: on Sync Logs, "Export to CSV — Pro"; on the Pro add-on page, the Entries list preview. Never on a form or a sync path.
- No nagging. Upgrade notices only on plugin pages, dismissible, and never blocking a form.

---

## 5. How to build it

### Step 1: Split features in code (no licence logic first)

Add a capability check that defaults to free:

```php
// includes/class-wpsus-license.php
class WPSUS_License {
    public static function is_pro() { ... }   // checks licence cache, plan, expiry
    public static function can( $feature ) { ... } // e.g. 'two_way_sync', 'entries_page'
    public static function plan() { ... }
}
```

- Wrap each Pro action on the server with `WPSUS_License::can()`, not only in JavaScript.
- When the licence is missing or expired, the plugin falls back to Free. It must never stop form submission or lose a row.
- Decision (23 December 2026): Pro is a **separate add-on plugin** that needs the Free plugin. The Free plugin stays clean for WordPress.org and keeps the Entries data layer; Pro adds the Entries page and the other Pro features. The two builds stay easy to tell apart, and the free ZIP has no Pro code or locked screens.

### Step 2: Freemius setup

1. Create a product in the Freemius dashboard with plans Free, Pro (1 site), Pro (5 sites), Agency (25 sites).
2. Add the Freemius WordPress SDK as `includes/freemius/` and initialise it in `wp-sheets-universal-sync.php`.
3. Connect the pricing, checkout, trial (optional 7-day trial or "free plan"), and 14-day refund settings.
4. Set the renewal price, and email reminders.
5. Release builds from one folder: Free build to WordPress.org, Pro-enabled build to Freemius customers. The SDK handles automatic updates.

### Step 3: Feature build order (sell the strongest first)

| Phase | Time | Deliverables |
| --- | --- | --- |
| **0. Prepare free** (done 23 Dec 2026) | — | Readme copy changed, `WPSUS_License` wrapper added, Entries data layer built. Nothing locked in Free. |
| **1. Launch Pro** | 4–6 weeks | OAuth one-click connect (our Google app + auth server; start Google verification first), Entries page in the Pro add-on (search, filter, export), CSV export of Sync Logs. Price $49 launch / $79 regular. |
| **2. Expand Pro** | 4–8 weeks | Two-way sync, conditional logic per rule, WooCommerce sync, 5 extra form builders. |
| **3. Agency** | when asked | 25-site plan, network dashboard, white-label. |
| **4. Hosted add-on** | after validation | AI lead scoring / summary pack at $19–$29/mo. |

### Step 4: What the Entries page should include (summary)

Because list views are a product strength:

- Filter by form, provider, date range, status.
- Search across all fields.
- Column picker, sorting, pagination (25–50 per page).
- Row detail drawer with full message data.
- Export to CSV and "resend to Google Sheet".
- Pro add-on only. Free stores the rows (data layer) and shows no locked screens or teasers.

---

## 6. Launch and marketing plan (2027)

### WordPress.org listing (main channel)

- Title: "WP Sheets Universal Sync – Contact Form 7, Elementor, WPForms, Gravity Forms to Google Sheets".
- Add to the description: "Free forever: unlimited rows, unlimited rules, all 5 form builders."
- Screenshots: rules page, field picker, sheet result, logs, entries. Add a short demo GIF.
- Keep the FAQ honest about what Pro adds.

### Comparison content and tutorials

- Pages: "Contact Form 7 to Google Sheets (free)", "Elementor Forms to Google Sheets", "WPForms to Google Sheets without a $399 licence", "Gravity Forms to Google Sheets ($118 vs free)".
- YouTube tutorials: set up in 5 minutes with Service Account, connect Google in one click, map fields automatically.
- Write one real case study (for example, a college admission team) with numbers: rows per month, minutes saved.

### Pricing page

- Show the table Free vs Pro vs Agency.
- "No per-row fees" and "Your data goes from your site to your Google account" as top badges.
- 14-day money-back guarantee.
- Show renewal price next to each plan.
- Add an FAQ: what happens when the licence expires? (Answer: Pro features stop, Free keeps syncing; nothing is deleted.)

### Affiliates and deals

- Affiliate program: 20%–30% for the first year (Freemius supports affiliates).
- Do not run AppSumo or a huge lifetime deal early. Lifetime at 3× annual is fine as a secondary plan.
- Seasonal spring sale (K-12 admissions season in India, January–March) and a Black Friday first-year discount.

### India focus

- USD pricing is default. Add INR pricing in Freemius if payments work well for local cards/UPI.
- Local support hours and simple English docs are a differentiator for colleges and coaching institutes.

---

## 7. Metrics to watch (first 90 days after Pro launch)

| Metric | How to measure | Target |
| --- | --- | --- |
| Active installs | WordPress.org API | Grow month over month |
| Activation rate | Installs that connect + save a rule within 24 hours (Freemius events) | 40%+ |
| Free-to-paid conversion | Paying sites / activated sites | 1%–3% early, then 3%–5% for Pro features like OAuth/entries |
| Refund rate | Freemius | Below 5% |
| Renewal rate | Year 2 | 50%+ |
| Average revenue per paying site | Freemius | $60–$80 |
| Support tickets per 100 installs | Help desk | Declining each month |

Simple example of the math: 5,000 activated installs × 2% conversion × $79 = $7,900 per year before fees. 20,000 installs × 3% × $79 = $47,400. Installs and conversion matter more than small price changes.

### Pricing tests after launch

1. First test: $49 vs $79 first-year price. Measure the revenue per visitor, not the number of buyers alone.
2. Second test: put "Two-way sync" in the free plan as a limited 1-rule feature or keep it Pro-only. Only do this on a trial basis and keep the free core promise.
3. Third test: an FAQ for "does it work with WooCommerce / Fluent Forms?" and measure Pro click-through.

---

## 8. Decision summary

- **Model:** open-core freemium. Free core sync with unlimited rows and rules, all 3 connection modes, retry queue, failure alerts, sheet tools, and logs. Pro (separate add-on) for one-click Google connect, Entries page, two-way sync, conditional logic, WooCommerce, extra form builders, log export.
- **Platform:** Freemius (~6.1% + $0.50 + gateway fees).
- **Prices:** Pro $49/yr launch, $79/yr regular (1 site); $149/yr 5 sites; Agency $199/yr 25 sites; lifetime $249 only as an option.
- **Promise to keep:** core sync is free forever, no per-row fees, your data stays on your site and your Google account.
- **First build:** Entries page in a new Pro add-on plugin, and start Google verification for the one-click connect Google app (up to 10 business days). Add OAuth one-click connect and log CSV export. Then launch.
- **Next step for this plugin:** update `readme.txt` copy so it no longer promises "everything is free", then start Phase 1.
- **Phase 1 status (in progress, 23 December 2026):** the Pro add-on plugin exists (`wp-content/plugins/wp-sheets-universal-sync-pro/`, version 0.1.0). Done: Entries page (list, search, form/date/status filters, paging, row detail, CSV export, licence lock) and Sync Logs CSV export (button added through the free `wpsus_logs_page_actions` hook; Pro feature `log_export`). Still open: OAuth one-click connect, which needs the shared Google app and auth server (start Google verification first).
- **Phase 0 status (23 December 2026):** done. `WPSUS_License` wrapper added (Free by default, filter hooks ready for Freemius, no network calls) and the Entries data layer is built (`wpsus_entries` table, sync engine saves every matched submission, retry success updates the entry). Readme copy is updated in `readme.txt` and `README.md`, and the free/Pro split is written down in section 3. Nothing is locked in the Free plugin. See `09-data-model-and-hooks.md`, `11-testing-and-release.md`, and `15-license-protection-rnd.md`.

---

## Sources (checked December 2026)

- SheetLink Forms pricing and blog: sheetlinkwp.com/pricing, sheetlinkwp.com/blog/pricing-simplified-free-core-three-tiers
- Bit Integrations and connector comparison: bit-integrations.com/pricing, themealley.com/wordpress-connector-plugins-checked-pair-by-pair
- Form builder and connector pricing: wpforms.com/pricing, fluentforms.com/pricing, gravitywiz.com/documentation/gravity-connect-google-sheets, ninjaforms.com/pricing, formidableforms.com/pricing
- Hosted form tools: quillforms.com/best-google-sheets-form-builders
- Freemius fees and WordPress pricing study: freemius.com/new-pricing, freemius.com/blog/new-freemius-pricing-2026, freemius.com/blog/merchant-of-record-licensed-software, wpbundle.net/reports/state-of-wordpress-plugins-2026, chargepanda.com/blog/post/how-to-price-wordpress-plugin, gatilab.com/building-selling-wordpress-plugins, jnkplugins.com/blog/license-and-sell-wordpress-plugin, wpbay.com/best-freemius-alternatives-for-wordpress-plugin-developers-in-2026, bigideasdb.com/how-to-sell-a-wordpress-plugin
