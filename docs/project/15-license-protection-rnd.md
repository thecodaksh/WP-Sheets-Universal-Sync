# R&D: How Elementor Pro Protects Its Licence, and How We Stop "Nulled" Pro (December 2026)

Research date: 23 December 2026.

This doc answers one question: **if we sell a Pro plugin, someone can remove the licence check and share a "nulled" copy. How do we stop this?**

Short answer: **you cannot fully stop it for code that runs only on the user's site.** Elementor Pro is nulled for this reason. The real defence is to put a small, needed part of the Pro feature on **our server**, so the copied plugin has nothing to unlock. Freemius then protects updates, and local checks only slow casual sharing.

---

## 1. How Elementor Pro works (from its licence code)

Elementor Pro uses the classic Easy Digital Downloads Software Licensing (EDD-SL) pattern. From `elementor-pro/license/api.php`:

1. The licence key is saved in a WordPress option on the user's site.
2. On activate, the plugin posts to `https://my.elementor.com/api/v1/licenses/` with `edd_action=activate_license`.
3. Every check posts again with `edd_action=check_license`. The answer is cached in the transient `elementor_pro_license_data` for **12 hours**. On an HTTP error it saves `http_error` for 30 minutes.
4. Updates and the Template Library need the same key. `get_version` and `get_plugin_package_url` return the download URL only when the key is valid.
5. Licence statuses: `valid`, `invalid`, `expired`, `deactivated`, `site_inactive`, `disabled`. Staging domains (`.local`, `.dev`, `.test`, `.staging`) do not count as activations.

**Where the lock sits:** all of it runs inside the plugin's PHP on the user's site. The Pro widgets are already in the ZIP.

**How nulled copies beat it** (seen in the wild, 2026):

- They write a fake key or fake "valid" value into the WordPress options table with `update_option()`. The plugin reads the option, sees "valid", and never calls Elementor's server.
- Or they add a `pre_http_request` filter. This WordPress hook can answer any outbound HTTP call before it leaves the site. The filter returns a fake `{"license":"valid"}` response for Elementor's API URL. The real server is never asked.
- The same hook redirects Template Library downloads to a third-party server, often with SSL checks turned off. This shows the real danger of nulled copies: the cracker can inject code and push it to every site that installs the copy.

**Lesson:** Elementor Pro's licence check is a local `if` plus a remote yes/no answer. Both can be faked. What Elementor still gets from it: paying users get updates, support, templates, and no malware. Its brand and account services carry the business, not the PHP check.

---

## 2. Why our plugin is different, and why it matters

Our planned Pro features are mostly **local PHP**: Entries page, two-way sync, alerts, routing, WooCommerce, extra form builders, CSV export. Each check is `if ( WPSUS_License::can( 'two_way_sync' ) )`. One line edit turns it on. So:

- Do not spend weeks making these checks "hard". That is a losing game.
- Do use them to stop casual key sharing (two friends using one key on ten sites).
- Put the **real** lock on the one Pro feature that already needs a server: **one-click Google connect with our own Google Cloud app**. Keep the OAuth client secret on our server. A secret inside plugin PHP is readable by anyone, so it can never ship in the ZIP. Without our server, a nulled copy cannot finish the Google sign-in. The cracker would have to build their own Google Cloud app, which is the exact setup work the user paid to skip.

This is the same model SheetLink, Gravity Connect, WPForms and Fluent Forms use (a vendor OAuth broker). Our free plugin keeps Service Account JSON, own-app OAuth and Apps Script Webhook with **no vendor in the data path**. So the promise must be worded honestly:

> "Your rows go from your site to your Google account. Data never passes through our server. Pro one-click connect uses our auth server only to swap Google sign-in tokens. You can still use your own Google app if you prefer."

---

## 3. The three layers (use all three, in this order)

### Layer 1 — Server-held secret (strong, real protection)

One-click OAuth connect for Pro:

1. User clicks "Connect with Google" in Pro. Plugin sends them to our auth server (`auth.thecodaksh.com` or a Cloudflare Worker) with their site URL and licence key.
2. Our server checks the licence (Freemius API), checks the site activation, then starts the Google consent flow with **our** client ID.
3. Google sends the code to our server. Our server exchanges it with **our** client secret.
4. Our server stores the refresh token, tied to site + licence, and gives the plugin an access token. When the token needs refresh, the plugin asks our server again. If the licence is expired or refunded, our server refuses to refresh.

Result: if someone nulls the plugin, the OAuth connect still cannot work. The local `can()` checks on other features can be bypassed, but the most valuable feature (skip the Google Cloud setup) cannot.

Costs and rules to plan for:

- We run one small service with a database. Keep it simple and log errors. This server becomes a single point of failure (competitor reviews show this pain: `ERR_CONNECTION_TIMED_OUT` on the vendor OAuth domain). Keep own-app OAuth and Service Account in Pro as fallback, and show a clear error when our server is down.
- **Google verification:** use only scopes **`spreadsheets`** (sensitive) and **`drive.file`** (non-sensitive). Do **not** use `drive.metadata.readonly` or `drive.readonly` in the shared app, because Drive scopes are restricted and need a yearly paid security assessment (CASA). Sensitive scope verification takes up to 10 business days and needs a real site, privacy policy and demo video. No CASA needed for sensitive scopes only.
- While Google's app is in "Testing", only 100 test users are allowed and refresh tokens die after 7 days. So publish and verify the app before selling Pro.
- One Google account can hold 100 refresh tokens per client ID. Fine for early sales. Watch it as we grow.
- Limit one site per licence on the auth server (compare site URL + activation). Refunds and chargebacks revoke at Freemius and our server on the next check.

### Layer 2 — Freemius SDK (strong for updates, low cost)

- Pro ZIP comes only from Freemius, only to sites with a valid licence. Nulled copies get **no updates and no security fixes**. That is the biggest practical loss for a pirate, and it limits how long a stolen old copy keeps working.
- Freemius preprocessor builds two packages: the **Free** ZIP for WordPress.org has all Pro code removed, and the **Pro** ZIP has it. WordPress.org guideline 5 forbids locked or restricted features in the free plugin, so this split is required anyway.
- Freemius handles checkout, VAT/tax, licence limits, renewals and refunds. ~6.1% + $0.50 per sale.
- Never put the Freemius secret key in the plugin. Only the public key goes in the plugin.

### Layer 3 — Local checks (deterrence only)

- `WPSUS_License::can( $feature )` in PHP, checked on every Pro action on the server side (AJAX handlers, sync engine, cron). Never only in JavaScript.
- Cache the licence state in a transient; recheck with Freemius daily (or on a schedule), not on every page load.
- Add a **grace period** (for example 7–14 days) when the licence check cannot reach Freemius. Never break a working site because the network is down.
- Activation limit per plan (1 / 5 / 25 sites), tied to the site URL. This stops one key from being posted publicly and used everywhere.
- When the licence expires: Pro tools stop, Free core keeps syncing. Never delete data, never block a form submission, never stop a row from reaching the sheet.

---

## 4. What not to do

| Idea | Why not |
| --- | --- |
| Obfuscate or encrypt PHP, or "phone home" to disable the site | Breaks debugging and trust; WordPress.org rules; security scanners flag it; bad reviews; a killed site is a support nightmare. |
| Check the licence only in JavaScript | Trivially bypassed; hides features from real users with script blockers. |
| Stop sync or form submission when the licence is invalid | Loses user data. One bad review about missing leads erases our trust advantage. |
| A "kill switch" that deletes data or locks admin | Dangerous, possibly illegal, and never worth it. |
| Making every Pro feature remote | Too much server cost and risk; then any outage breaks paying customers. |
| Spending months on DRM before the first sale | The first sale needs the product, not the lock. Most pirates would not have bought it anyway. |

---

## 5. Attack and defence table

| Attack | Effect on our plugin | Defence |
| --- | --- | --- |
| Edit `can()` to `return true` | Entries page, two-way sync, alerts work illegally | Accepted loss. Costs us little; deterrence only. |
| Fake a licence key in the options table | Local checks pass | Freemius state comes from its server; no updates; Pro OAuth still fails at layer 1. |
| Add a `pre_http_request` filter to fake Freemius/our auth response | Local check passes; fake licence screen | Our auth server still holds the Google secret. Faked token response = no working Google token. |
| Share a real key on a forum | Many sites try to activate | Activation limit per plan, domain binding, server-side revocation. |
| Use a refunded or expired key | Pro keeps working offline | Server-side refresh refuses; grace period ends; Pro stops, Free keeps working. |
| Report nulled copy to us | Pirate site uses our brand | Send a DMCA or WordPress.org report; do not argue in public. |
| Security researcher finds a flaw | Embarrassment | Clear security page, `security@` mail, public changelog. |

---

## 6. What this means for Phase 0 and Phase 1

1. **Phase 0 (no licence server yet):** keep the free plugin clean of locked screens. Add `WPSUS_License` as a thin wrapper that defaults to Free and can call Freemius later. Build the Entries data layer in free (no lock).
2. **Phase 1 (first Pro sale):**
   - Freemius product, plans, prices, preprocessor builds (Free ZIP to WordPress.org, Pro ZIP to customers).
   - Pro add-on plugin (separate, depends on free 2.x): Entries page, alerts, log export, plus one-click Google connect.
   - Auth server for one-click connect: licence check + Google token swap + refresh + rate limit. Use `spreadsheets` + `drive.file` scopes only. Start Google verification early (up to 10 business days).
   - Keep own-app OAuth and Service Account working in Pro as fallback, so our server is never a single point of failure.
3. **WordPress.org listing copy:** say clearly that Free is the full core sync forever, and Pro adds power tools. Do not put "Pro" locks inside the free plugin.

**Final answer on the Elementor question:** yes, study Elementor Pro — it shows what *not* to rely on. Its check is local and fakeable, which is why free "nulled Elementor Pro" copies exist everywhere. We do better by making the paid shortcut depend on a secret only our server holds, and by using Freemius for paid updates. Everything else is deterrence, and should cost us almost nothing.

---

## Sources (checked December 2026)

- Elementor Pro licence code: `elementor-pro/license/api.php` (GitHub mirror), `my.elementor.com/api/v1/licenses/`, EDD Software Licensing actions.
- Nulled Elementor Pro analysis: Imunify360 blog, "Nulled WordPress Plugins: What a Modified Elementor Pro Reveals About the Real Cost" (April 2026) — `update_option()` injection, `pre_http_request` filter, template redirects with `sslverify => false`.
- Freemius blog, "How to Deal with Nulled WordPress Plugins and Themes"; Freemius docs: software licensing, deployment process (preprocessor builds), software updates distribution, license utilization; Freemius software licensing best practices (Nov 2026).
- Ajax Search Pro blog, "The Real Price of WordPress GPL and Nulled Plugins" (May 2026) — server-returned data cannot be faked by `pre_http_request`.
- Elite Licenser, "How to Protect WordPress Plugin from Piracy" (May 2026) — client-side vs server-side validation.
- Conicplex, "How to Build a License and Subscription System for a WordPress Plugin" (Nov 2026) — keys tied to activation records, separate update server.
- WordPress.org Detailed Plugin Guidelines, guideline 5 (no trialware or locked features).
- Google: Sheets API scopes (`spreadsheets` sensitive, `drive.file` non-sensitive, `drive` restricted); OAuth app state overview (100 test users, 7-day refresh tokens in Testing); sensitive scope verification (up to 10 business days); restricted scope security assessment (CASA).
- Local docs: `13-freemium-strategy.md`, `14-competitive-rnd.md`, `includes/class-wpsus-google-oauth.php`.
