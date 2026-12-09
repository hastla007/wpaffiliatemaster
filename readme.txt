=== Affiliate Captain ===
Contributors: wpaffiliatecaptain
Tags: affiliate, partner program, referral, commission, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.5
Stable tag: 0.22.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Your own partner program: applications, partner codes and links, attribution, commission ledger with refunds, credit notes and SEPA payouts.

== Description ==

Affiliate Captain runs a complete affiliate/partner program inside WordPress – with or without WooCommerce.

* Partner applications with double opt-in, versioned terms acceptance, partner groups with own terms and form fields
* Cookie-free partner codes at checkout (classic and block checkout), referral links, landing pages, QR codes
* Attribution with priorities, self-referral protection and configurable fraud rules
* Commission rules per partner, group, product, category, tag and SKU/course code; monthly tiers; lifetime commissions
* Commission ledger in minor units with immutable snapshots, idempotent refunds, cancellations and chargebacks
* Payout runs and payout requests, credit notes (self-billing) with gapless numbering and VAT handling, SEPA XML export
* Partner area with statistics, links, creatives, commissions and statements
* Reports by partner, content and campaign; monthly summary e-mails; CSV exports
* Privacy: data export/erasure, retention periods, consent-aware tracking; REST API; German translation

Integrations (Pass Captain, Voucher Captain, connector add-ons) use a versioned public contract – see docs/CONTRACT.md.

Legal note: cookie consent, VAT treatment of credit notes and retention periods depend on your situation. Please have them reviewed by your data protection and tax advisors.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` and activate it.
2. Create pages with the blocks (or shortcodes) "Partner application form" `[wpac_affiliate_registration]` and "Partner area" `[wpac_affiliate_portal]`.
3. Configure pages, terms, default commission, hold period, payout and credit note details under Affiliate Captain → Settings.
4. Recommended in wp-config.php: `define( 'WPAC_ENCRYPTION_KEY', '<64 hex characters>' );` and `define( 'WPAC_STATEMENT_DIR', '/path/outside/webroot' );`
5. Moving from another affiliate plugin? Import your partners under Affiliate Captain → Import & export.

Requirements: WordPress 7.0+, PHP 8.5+ with the extensions sodium and dom (zip for the program export), MySQL 9.7+ or MariaDB 12.3+ (an older database server is not blocked, Site Health shows a warning). WooCommerce is optional (11.2.2+).

== External services ==

The plugin contacts two services, and a third one only if you configure it (object storage). Nothing else is sent anywhere, and no tracking or telemetry data leaves your site.

**EU VIES VAT number validation (European Commission)**

Used to confirm the EU VAT ID of a partner before reverse-charge credit notes are issued; a VAT ID that VIES reports as invalid blocks reverse-charge payouts.

* What is sent: the partner's VAT ID (country code and number) and – for a qualified confirmation with a consultation number – your own VAT ID from Settings → Payouts & credit notes. No names, addresses or bank details.
* When: in the background after a partner or an administrator saves payout details with an EU VAT ID, when an administrator clicks "Check with VIES" on the partner page, and once a day for results that are older than 30 days or were unavailable (at most 20 per day).
* Endpoint: `https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number`
* Off by default (opt-in): it only runs after you switch on "VIES check" in Settings → Payouts (tab "Payouts & credit notes"); while it is off, no VAT ID is sent to VIES.
* Service provided by the European Commission: [VIES](https://ec.europa.eu/taxation_customs/vies/), [legal notice and terms of use](https://commission.europa.eu/legal-notice_en), [privacy policy](https://commission.europa.eu/privacy-policy-websites-managed-european-commission_en). The suggested privacy policy text of the plugin names the European Commission as recipient.

**Loopback request to your own site**

To warn you when credit notes stored in the uploads folder could be downloaded by anyone, the plugin writes a random probe file into its statement folder and requests it over HTTP from your own site (`wp-content/uploads/wpac-statements/…`) – at most once a day, when Site Health, the monitoring check or the Integrations page needs the result. The request goes to your own domain only, contains no personal data, and the probe file is deleted immediately. It is skipped when the statement folder is outside the web root (`WPAC_STATEMENT_DIR`, recommended).

**Optional: S3-compatible object storage for credit notes (only when you configure it)**

Off by default. Only when you define the `WPAC_S3_*` constants in wp-config.php, the plugin stores the PDFs of credit notes, correction credit notes and cancellations in the S3-compatible bucket you name (for example AWS S3, Hetzner Object Storage, Wasabi, MinIO or Cloudflare R2) instead of a local folder, so that every app server reaches the same documents.

* What is sent: the credit note PDFs (they contain the partner's name, address, tax number or VAT ID and masked IBAN), their file names, and requests to read, list and delete them. Requests are signed with your access key; the secret itself is never sent.
* When: when a credit note, correction or cancellation is issued, downloaded or rebuilt, during the daily deletion after the retention period, when you run the migration or the connection test, and on uninstall with "delete all data".
* Endpoint: the endpoint you define in `WPAC_S3_ENDPOINT` (required; nothing is contacted unless all `WPAC_S3_*` constants are set).
* The service is chosen and contracted by you; its terms and privacy policy apply (for example [AWS S3](https://aws.amazon.com/service-terms/) / [AWS privacy](https://aws.amazon.com/privacy/), [Hetzner](https://www.hetzner.com/legal/privacy-policy), [Wasabi](https://wasabi.com/legal/privacy-policy), [Cloudflare](https://www.cloudflare.com/privacypolicy/)). Conclude a data processing agreement with the provider and choose the data location of the bucket.

== Frequently Asked Questions ==

= Does it work without cookies? =

Yes. Partner codes entered at checkout work without any cookie. The optional affiliate cookie is only set with marketing consent (WP Consent API or the `wpac_has_marketing_consent` filter).

= Does it work with page caches? =

Pages with the application form or the partner welcome (shortcode or block in the content) and pages opened with a referral parameter are marked as not cacheable before any output (DONOTCACHEPAGE and no-cache headers). If the form or the welcome box sits in a widget or theme template, or your cache/CDN ignores these headers, exclude those pages there. For "delay/combine JavaScript" features, exclude the script handle `wpac-beacon` (optional JavaScript tracking).

= Is WooCommerce required? =

No. WooCommerce (8.0 or newer, HPOS and classic or block checkout) is supported out of the box; the partner code field in the block checkout needs WooCommerce 8.9. Other sales sources – your own checkout, an app, a booking system – report sales and refunds through the public contract (`wpac_record_sale()`, `wpac_record_refund()` or REST `wpac/v1/sales`), see docs/CONTRACT.md.

= How are partners paid? Which payout methods are supported? =

Payout runs collect the approved commissions per partner and create a credit note or statement for each payout. You then pay by bank transfer: for EUR as a SEPA XML file (pain.001) for your online banking, for any currency as a transfer list (CSV) that you pay manually. After the transfer you mark the payouts as paid; partners see the date in their partner area. Partners enter their bank details (IBAN, stored encrypted) in the partner area, or – unless you switch it off – the details of another payment method such as PayPal or Wise, which you pay manually; for PayPal the plugin creates the file for the mass payout upload in your PayPal account (no PayPal API connection). Stripe or Wise API payouts are not built in.

= Can I use the credit notes outside Germany, Austria and Switzerland? =

The credit notes (self-billing) follow the VAT rules of the operator country set under Settings → Payouts & credit notes, with legal references for DE, AT and CH; other countries get the German wording. If self-billing is not common or not agreed in your country, switch "Issue statements as credit notes" off: the plugin then creates plain payout statements and your partners invoice you themselves. The VAT treatment can be changed with the `wpac_vat_treatment` filter. Please have the setup checked by your tax advisor.

= My site uses a page cache or CDN. Are partner links still counted? =

Pages opened with a partner link (`?partner=CODE`, parameter configurable) are sent with `DONOTCACHEPAGE` and no-cache headers, which most cache plugins respect. If your cache or CDN still serves such pages from the cache, enable Settings → Tracking → "Also record partner links via JavaScript": a small inline script (handle `wpac-beacon`) then reports the link to `wpac/v1/touch`. Exclude the handle `wpac-beacon` from "delay JavaScript" and JavaScript combining in your optimisation plugin, and do not strip the link parameter at the CDN. Partner codes typed in at checkout always work, with or without cache.

= Does it work on WordPress multisite? =

Yes. Network activation sets up every site (in batches for large networks), new sites are set up automatically and deleted sites drop their tables. Every site runs its own partner program with its own tables, settings, partners and payouts. If you set `WPAC_STATEMENT_DIR`, use a folder that is not shared with other sites' data you might delete.

= Is it GDPR compliant? =

The plugin is built for data minimisation: no IP addresses for attribution, cookie only with consent, partners never see customer names, e-mail or addresses (only order number, product, date, amounts, status and their own sub-ID), lifetime links store only a keyed hash, bank details are encrypted, retention periods delete old data automatically, and personal data export and erasure (including restriction of processing for records that must be kept) are connected to the WordPress privacy tools. It adds a suggested text to the privacy policy guide and ships a record of processing activities template (Settings → Data & maintenance). Whether your setup is compliant depends on your situation – have it reviewed by your data protection advisor.

= Does it work with Pass Captain and Voucher Captain? =

Yes. WP Pass Captain (ticket orders, refunds, cancelled events) and Voucher Captain (partner per voucher campaign) report their sales through the versioned public contract; when both are used together, commissions are only paid on the part that was paid with money, not on the voucher. Other plugins can integrate the same way (see docs/CONTRACT.md and the connector starter in the repository).

= How do I import my existing partners, for example from AffiliateWP or SliceWP? =

Under Affiliate Captain → Import & export, upload a CSV file with the columns name, email, website, status, codes, rate, rate_type, group, user_id and channel (only email is required). The file is checked first and every row with an error is listed; nothing is saved until you confirm. Column names of AffiliateWP and SliceWP exports are recognised. Large files: `wp wpac import partners partners.csv --dry-run`. The same page exports the whole program (partners, codes, rules, commissions, payouts) as a ZIP of CSV files.

= Where do I find the documentation? =

The operator handbook (setup, tracking, commissions, payouts, credit notes, privacy, multisite, WP-CLI, monitoring, troubleshooting) is in `docs/HANDBOOK.md`, the REST API in `docs/REST.md`, the integration contract in `docs/CONTRACT.md`.

== Screenshots ==

1. Dashboard with the key figures of the partner program and the report by partner, content and campaign.
2. Partner list with status, partner codes, balances, payout details and terms acceptance.
3. Partner details: key figures and the account statement with integrity check (further tabs: profile, codes, payout details, history).
4. Commission rules for all partners, partner groups, products, categories and SKUs, including exclusions.
5. Payout run: preview with minimum payout, then credit notes, SEPA export and the list of payouts.
6. Partner area: partner link with copy button, key figures and commissions.
7. Partner application form block with fields per partner group.
8. CSV import of partners with the check result before the import.

== Changelog ==

= Unreleased =
Add-on contract 1.14.1 (backwards compatible); database schema 17 (unchanged):
* Changed: a partial refund of an order line whose commission was limited by the rule's maximum per line recalculates the commission on the remaining amount and applies the maximum again ("cap on the rest") instead of reducing the capped amount in proportion – e.g. maximum 50, 10 % of 800 = 80 → 50; after refunding half the line 10 % of 400 = 40 stays (before: 25). Repeated partial refunds count together, a full refund still ends at 0; a refund that leaves the line at the maximum is booked with 0 (its amount still counts for later refunds and order edits); raising the line again pays up to the maximum. Lines without a maximum, below it or changed by the wpac_commission_amount filter are reduced in proportion as before
* New: ZUGFeRD / Factur-X credit notes – optionally the credit note PDF is a PDF/A-3 with the e-invoice embedded (Settings → Payouts & credit notes); the embedded XML is stored with the document when it is issued, so a rebuilt credit note, cancellation or correction is byte-identical to the original even if partner data or add-on filters change later
* New: minimum payout per payment method (SEPA, bank transfer outside SEPA, other method); the higher of the general and the method minimum applies. A method minimum above the maximum payout is refused – also when the maximum payout is lowered below a stored method minimum
* Changed: the add-on hint "PayPal payouts … with Pro" is gone (the function is not sold); headings in the partner area are h2/h3 in order
* Changed: a refund that deducts nothing (line stays at its cap) no longer flags the payout for a rebuild, no longer warns "the partner is charged twice" and no longer appears as a 0.00 line on the next credit note
* Changed: the payout run, the payout reminder and the blocked-payouts notice load all payout profiles in one query; the audit log and the creatives list load their users in one query
* Changed: the translation file is no longer loaded on every front-end request just for the role name; language packs also ship as .l10n.php (WordPress 6.5+)
* Accessibility: removing a row from the exchange-rate table keeps the keyboard focus on the table and announces it; each remove button names its currency
* Fixed: "delete all data on uninstall" also removes the option wpac_small_business_currency; two error messages of the payout API for add-ons are translatable; the partner page no longer calls a payment-method minimum "partner program"
* Developers: contract 1.11.0 – WooCommerce refund ID (source_refund_id) and refund_key in wpac_commission_adjusted for full refunds via the order status; 1.12.0 – filter wpac_partner_entry_label (partner area, CSV, REST /me); 1.13.0 – optional label_for in wpac_settings_rows; 1.14.0 – functions wpac_referral_param() and wpac_referral_link(), the sale in wpac_hold_until always has items and paid_at (also when the hold restarts at completion); 1.14.1 – PayoutService::preview() returns min_minor per row; Fx::min_payout()/min_payout_info() take an optional payment method; ProfileRepository::get_many(). wpac_einvoice_data/wpac_einvoice_xml run once when a Factur-X document is issued; wpac_refund_after_correction no longer fires for refunds that deduct nothing
* Docs: CONTRACT (method minimums, Factur-X keys and snapshot fields), HANDBOOK (wp wpac setting list|get|set|reset, --network), REST (sub on /touch, paging)

= 0.22.0 =
Settings for selling in more countries, part 2; add-on contract 1.10.0 (backwards compatible); database schema 17 (unchanged):
* New: setup wizard (Affiliate Captain → Setup wizard) – guided, skippable steps for country profile, company details, commission, pages, consent/cookie and a test order; every field uses the settings register and its checks, re-openable from the dashboard checklist and the settings page
* New: country profiles (DE, AT, CH, EU, other) with a preview of every value before it is applied; taxes per country (retention minimum, small business limits, VAT texts) are settings instead of code. All values are marked "legally and fiscally unchecked" until reviewed. Existing installations keep their current behaviour
* New: texts per language – partner disclosure, promotion guidelines and e-mail templates per installed language; a language per partner for e-mails and credit notes
* New: application form – wording of the terms checkbox, up to three extra consent boxes, imprint page and minimum age as settings; every consent is stored with its wording and time and included in the data export
* New: payout by bank transfer outside SEPA (account number, bank code/sort code/routing number, bank name and country); SEPA and "other payment method" can be switched off; the transfer list has four more columns while this method is switched on (otherwise it keeps its 9 columns)
* New: the settings export can include partner groups, commission rules, tier plans and e-mail templates (per language); the import shows per section what is new, changed or rejected, matches items by name/key instead of IDs and never deletes anything or touches partners and commissions (also via WP-CLI --sections)
* Settings page accessibility: every field is linked to its help text and error message, number fields carry the allowed range, required fields are marked; add-on rows are labelled groups
* Changed (already active since 0.21.0, now documented): switching on "delete all data on uninstall" needs the typed word DELETE/LÖSCHEN; the setting is no longer exported or imported
* Developers: commission status actions pass the ID of the history entry as third parameter (contract 1.10.0); filters wpac_country_profiles, wpac_retention_minimum_years, wpac_localized_setting, wpac_text_locales, wpac_bank_account_rules; wpac_statement_locale with partner language and third parameter; payout method bank
* Security: the program export with tax and bank data, lifting the retention hold, shortening the retention of statements, relaxing a fraud rule and resetting the security tab (or any reset of a protected value) now ask for the password confirmation; raising or tightening them does not
* Security: for bank accounts outside SEPA, a new BIC/SWIFT or account holder counts as a change of the bank details (partner password, approval after an access change, security e-mail); such accounts are checked by the fraud rule "same bank account"
* Privacy: the personal data export includes the partner's withholding, the amount withheld per payout and a bank change waiting for approval (masked)
* Fix: maximum payout – a correction of a commission that is still open (e.g. partial refund) is paid or held back together with its commission (partners with such a correction were never paid before); only one payout per partner and currency can be open at a time; a minimum payout per currency above the converted maximum is refused when saving
* Changed: with a withholding, the partner area shows the amount transferred after the withholding, with the amount before it in brackets
* Fix: the SEPA execution date uses the day in the site's time zone (exports just after midnight)
* Fix: payment requests remember the kind of each stage – nothing is sent after a final reminder, even when the number of stages is raised later; the payouts page counts sent reminders against the configured number of stages; payment requests and repayments can no longer be executed twice (double click, reload, parallel request)
* Fix: Austrian and Swiss German sites (de_AT, de_CH, de_CH_informal) get the German translation (formal, or informal for de_CH_informal) instead of English, also in the block editor and in texts written by country profiles
* Fix: applying the Switzerland country profile keeps Liechtenstein (or another country of the profile) as operator country
* Fix: Form Captain hand-overs are refused (consents_unsupported) while additional required consents or a minimum age are configured; the terms consent of a hand-over is stored as proof
* New: notes on credit notes per language; documents use the note of their language, otherwise the built-in text of that language; operators outside the EU and Switzerland get neutral built-in notes. Texts per language are limited to 20,000 characters (document notes 1,000)
* Fix: the setup wizard no longer saves a minimum payout above the maximum payout; settings import and WP-CLI accept amounts in minor units only as whole numbers
* Fix: chosen pages (terms, partner area, application, landing, imprint) are exported by their path and found again on import; missing or trashed pages are refused; "Reset tab" keeps them
* Fix: maintenance mode and the document start numbers are no longer exported, imported or reset; an import can no longer end the pause after a detected site copy; an import during a retention hold skips only that value with a notice
* Fix: resetting the default rate resets its type too, amounts are reset in the program currency; country profile, import, reset and WP-CLI previews show notices such as "amounts keep their value" after a currency change
* Fix: German operators updating from 0.21.0 with a program currency other than euro keep the euro small business check; a currency change mentions the limits
* Fix: texts per language are no longer lost when a language is not installed or the field is not shown; saving the settings after "verbose" logging ended no longer restarts it
* Rule form and partner profile: after an error nothing is saved, the input is kept and each problem is shown at its field; a taken vanity slug shows the slug that was stored; the reason for a change, deletion or deactivation is required
* Forms: every field of the rule preview and tier form has a visible label; help texts linked to their fields and required fields marked in the partner forms and payout details; country of residence chosen from a list (stored as ISO code)
* Add-on hints can be hidden where they appear; rules, tier and partner code tables scroll sideways on small screens; German: consistent terms "Partnerbedingungen" and "Audit-Log"
* Fix: the setup checklist is evaluated once per page load for the welcome notice and the setup hint
* Developers: contract 1.10.0 change log completed; all wpac_ filters documented in docs/CONTRACT.md (checked by a test), new filter wpac_translation_fallbacks; consent fingerprint formula documented; the upgrade test checks that settings, small business limits and the minimum retention survive the update

= 0.21.0 =
Settings for selling in more countries; add-on contract 1.9.0 (backwards compatible); database schema 17:
* New: commission base for WooCommerce orders – net (default) or gross (with a warning, marked "check legally"), optionally including shipping and fees as own positions; refunds use the same base, frozen per order. Existing orders and default settings calculate as before
* New: commission rules with a maximum commission per order line, a minimum line amount and a validity period (from/until, site time zone); the rule preview takes a payment date and shows the cap. Database schema 17 (columns added online)
* New: withholding per partner – a percentage with a mandatory note on the partner page; new payouts transfer the amount less the withholding, shown on the credit note, the cancellation, the e-invoice (as paid amount, valid EN 16931/XRechnung), the annual overview and the payout export. 0 % (default) changes nothing
* New: logo (from the media library) and footer on credit notes, correction credit notes and cancellations, with a sample credit note as preview; both are frozen with every document, issued documents never change. Logo in HTML e-mails
* New: document numbers – start number (can only be raised, never to or below the highest number issued this year; the raise is logged) and number of digits (4–10, default 6) per number range; year in the number and restart per year stay fixed; marked "check legally"
* New: payout reminder (monthly or quarterly on a chosen day) – e-mails the open payable amounts per currency to the notification address; nothing is booked, payout runs stay manual; partners see the payout day (marked "check legally"). Maximum payout per partner and currency (0 = no limit); the oldest commissions are paid up to the limit, the rest stays payable
* Removed: the former setting "payout period", which never had an effect; it is converted to "reminder off" on update and still accepted in imported settings files
* New: number of dunning stages (1–5) and the payment deadlines of payment requests/reminders and of the final reminder are settings (defaults 3 / 14 / 7 days as before, marked "check legally")
* New: exchange rates are entered as a table, with the date "rates as of" (set automatically, shown on the dashboard, with converted minimum payouts and in REST reports as rates_date) and an optional minimum payout per currency; stored format unchanged
* New: features can be switched off one by one (Settings → Program → Features): creatives, partner landing pages, monthly tiers, QR codes, broadcast mail. The menu item and partner area tab disappear, data are kept; filter wpac_feature_enabled. With landing pages off, partner short links redirect to the home page with the partner code; months during which monthly tiers were off are skipped after switching them on again (filter wpac_tier_month_skipped)
* New: technical log level in the settings (errors / notices / verbose); verbose switches back automatically after 7 days. WP_DEBUG and the filters wpac_log_level / wpac_log_debug win
* Developers: filters wpac_withholding, wpac_feature_enabled, wpac_log_level; wpac_wc_base_cap receives the commission base as third parameter; $rule in wpac_commission_amount carries max_amount_minor, min_base_minor, valid_from, valid_until (the amount arrives capped); $item['sale_date']; register type image; snapshot keys logo/footer/withholding

= 0.20.0 =
Settings register and add-on rows; add-on contract 1.8.0 (backwards compatible); database schema 16 (unchanged):
* New: all settings come from one register (key, type, default, tab, limits, label, help text, legal/secret marks). Defaults, tabs and labels are unchanged; every setting now has a help text on the settings page.
* New: the audit log shows old and new value of every changed setting (bank details, token, addresses and e-mail addresses redacted).
* New: former fixed business rules are settings now, with the same defaults: waiting period for new bank details, code requests per 30 days and code length, password confirmation time, privacy requests per day, confirmation link of applications, reminder interval for new terms, cancellation delay of claimed payouts, display of rejected payout requests, VIES re-check, refund-rate period and minimum orders. Existing filters still win.
* New: setting "Release of commissions" – automatically after the hold period (as before) or only by hand.
* New: export and import of the settings (JSON, with a preview of every change; bank details only on request and after a password confirmation), reset of a settings tab to the defaults with a preview, and WP-CLI commands "wp wpac setting list|get|set|reset|export|import".
* New: permissions per user role (program, partners, payouts, tax data) under Data & maintenance; administrators always keep all.
* New: grey notes at the end of a settings tab name features of the Affiliate Captain Pro add-on (text only – no fields, nothing locked); switch them off under Data & maintenance.
* Add-ons (contract 1.8.0): filters wpac_settings_schema, wpac_settings_rows, wpac_show_addon_hints, wpac_addon_hint_url and the action wpac_settings_saved – add-on fields on the settings tabs, replacing a note with the real field.

= 0.19.0 =
Add-on contract 1.7.0 (backwards compatible); database schema 16 (unchanged):
* Add-ons (contract 1.7.0): wpac_commission_approved, _rejected, _paid, _pending and _review pass the status before the change as a second parameter ($old), read under the row lock; callbacks with one parameter keep working. Workflow consumers no longer have to track the previous status themselves (suite specification 4.4, previous_status).
* Workflow Captain: decided – the core keeps no workflow interface of its own (no envelope, no workflow read functions); consumers use the documented actions and the read API. The guard test against a workflow interface in the core stays active for good. The actions were checked against the event catalogue of the suite specification (21 actions).
* Docs: order and refund references in the actions are strings of the source, not numbers (docs/CONTRACT.md).

= 0.18.0 =
Form Captain connector; add-on contract 1.6.0 and database schema 16 (both unchanged):
* New: Form Captain connector (action "Affiliate Captain: partner application") – a Form Captain form can hand over a partner application. It runs through the plugin's own application flow with double opt-in and confirmation mail; the partner is created only when the link is confirmed and always as "pending", even with "Approve automatically" – never an approval, code, coupon or commission. Idempotent per site, form and entry; a known e-mail answers "already exists" without details; plugin rate limits plus 30 hand-overs per form and hour. Starts as "detected"; the operator activates it. Requires Form Captain contract 1.x.
* New: deleting the Form Captain entry or withdrawing consent deletes an unconfirmed application and anonymises a partner that is still pending; approved, rejected or terminated partners stay and get an audit note.
* Docs: docs/FORM-CAPTAIN.md (setup, field mapping, data protection).

= 0.17.0 =
Review quality and suite readiness; add-on contract 1.6.0, database schema 16 (unchanged):
* Changed: requires WordPress 7.0 or newer (was 6.3) and, for the shop connection, WooCommerce 11.2.2 or newer (was 8.0; 11.2.0 and 11.2.1 carried order data of an earlier block checkout into the next one in the same PHP process) – same minimums for all Captain plugins; on an older WordPress the plugin does not load, with an older WooCommerce it shows an admin notice and does not track shop orders
* New: review quality (provisional until the shared suite specification is accepted): with a review plugin that fills the filter wpac_review_aggregates, the partner page and the report by campaign show the number of reviews, the average rating and the share of 4–5 and 1–2 stars of the partner's orders (verified, published reviews only, last 30/90/365 days, only from 10 reviews of 5 orders). Admins only, never stored, never shown to partners, never changes commissions
* New for add-ons: wpac_get_order_attribution() returns partner, campaign and method of an order (contract 1.6.0, provisional)
* Developers: docs/CONTRACT.md lists every action of the core in a "since" table (parameters, contract and plugin version, whether it fires after the commit); a test compares the table with the code and checks that booking actions fire after the commit with the documented parameters, never after a rollback, that bookings stay when a listener throws, and that the core never checks whether anyone listens
* Fix: on MariaDB 11.6.2 and newer (so on the supported 12.3) bookings switch off innodb_snapshot_isolation for their database session – with it on, a concurrent change between reading and locking a row ended in error 1020 and rolled the whole booking back; that error now also counts as an aborted booking that is retried instead of a partial write

= 0.16.0 =
Newest platform versions and several partner programs; add-on contract 1.5.0, database schema 16 (unchanged):
* Changed: requires PHP 8.5 or newer (was 7.4); supported database servers are MySQL 9.7 (LTS) or newer and MariaDB 12.3 (LTS) or newer – an older server is not blocked, Site Health shows a warning (filter wpac_minimum_db_versions); a new copy on a too old PHP no longer takes over an older copy of the plugin
* Add-ons (contract 1.5.0, backwards compatible): extension points for several partner programs ("a program is a partner group"): filter wpac_setting with partner/group/program context for default rate, hold period, cookie lifetime, attribution model, minimum payout and terms; wpac_affiliate_program() with filter; field and list filter "program" in wpac_get_affiliate(s)() and wpac_get_commission(s)(); program argument for the partner and campaign/content reports, filters wpac_report_programs, wpac_program_groups and wpac_portal_program_label; program parameter in wpac_portal_tabs/wpac_portal_labels, partner parameter in wpac_hold_until; new action wpac_affiliate_program_changed. Without an add-on nothing changes
* Docs: a project connector (e.g. for a customer project) brings its own licence; the core checks none
* Add-ons (several partner programs): a partner whose program has a longer hold period gets the monthly bonus only after that period (the daily recalculation books it); the admin shows the partner's own minimum payout on the partner page and differing program minimums at the payout run; the REST report route accepts program (invalid key: wpac_invalid_program); the dashboard figure "Active partners" counts the selected program; the suggested privacy text names the range of cookie lifetimes when a program changes it. Without an add-on nothing changes
* Compatibility: no VALUES() in INSERT … ON DUPLICATE KEY UPDATE any more (deprecated on MySQL 9.7); the daily visit summary uses a form that works without warning on MySQL 9.7 and MariaDB 12.3
* Dev: CI on PHP 8.5 (PHP 8.6 as experimental cell), MySQL 9.7 and MariaDB 12.3 (also lower_case_table_names=1 on MySQL 9.7); browser, smoke, minimum-version, multisite, upgrade and Plugin Check jobs on PHP 8.5; a test keeps all PHP minimum statements in sync
* Dev: new CI job "E-invoice (KoSIT validator)": sample e-invoices of every document kind and VAT category (EN 16931 and XRechnung 3.0) are checked with the official KoSIT validator and the XRechnung configuration (pinned versions, SHA-256 checked); every error-level finding fails the run – no findings, the e-invoice is unchanged
* Tests: browser tests against real WordPress and WooCommerce for the automatic partner coupon (classic cart, cart/checkout blocks, order) and the password confirmation before payout actions.
* Privacy: partner sub-ID statistics combine rows with fewer than 3 visits as well, so a sub-ID no longer disappears only when its reader buys
* Uninstall deletes credit notes in object storage before dropping the tables, in batches (S3 DeleteObjects) within a time budget; the rest is recorded and deleted by tools/purge-retained.php or later
* Kept credit notes of deleted network sites are only forgotten after they were really deleted, also from custom stores; failures are retried daily and shown in Site Health
* Privacy policy text and record of processing name the object storage provider when one is used and the recruiter (referred_by) purpose; recruiter changes are in the personal data export
* The automatic coupon note on orders is included in customer export/erasure and no longer set after consent was withdrawn
* "Keep data" uninstall keeps the partners' main code choice and code request history
* Security: an unlinked coupon credits a partner by name only when the partner code was generated; chosen codes (code requests, custom codes) need a coupon link. Code requests refuse typical campaign names (WELCOME, SALE, …) and the generated form. The coupon screen warns about coupons named like a partner code
* Security: the password confirmation now also covers manual bookings, approving commissions, creating payouts (also from requests), write-offs, repayments and changing a partner's e-mail address; only failed confirmations count towards the rate limit
* Fix: a later link of another partner replaces the automatically applied coupon also without adding a product
* Fix: only one partner coupon per order; a partner coupon entered by the customer replaces the automatic one
* Fix: requested codes cannot be activated through the code status form; self-recruitment is also detected by the recruiter's account e-mail and login device

= 0.15.0 =
New partner functions and add-on contract 1.4.0; database schema 16 (one new column with an index on the partner table):
* New: apply the partner's coupon automatically after a partner link (Settings → Promotion, default off) – once per shop session, classic and block cart/checkout, respects WooCommerce validity, usage limits and "individual use", never removes the customer's coupons, not for self-referrals or paused/blocked partners; the partner area shows the discount next to the link, the welcome box optionally too; filter wpac_auto_apply_coupon
* New: partners can request their own code (e.g. MARIA10) in the partner area – checked like admin codes, one open request and 3 per 30 days, approval or rejection with reason on the partner page (optionally as main code – earlier codes stay valid – and with a WooCommerce coupon), e-mail templates, audit log, data export and erasure; can be switched off under Settings → Program
* Security: money-relevant admin actions (approving bank details, linking/unlinking partner accounts, changing payout details, downloading SEPA/transfer/PayPal files, marking payouts as paid) require a password confirmation valid for 15 minutes in the login session, with the Two-Factor plugin's second factor when active; setting under Fraud & abuse (on by default); WP-CLI and REST unaffected
* New: "Recruited by" – the partner through whose referral a new partner registered is stored, shown and editable on the partner page, available in wpac_get_affiliate(s)() / wpac_update_affiliate() and via the new action wpac_affiliate_recruited for sub-affiliate add-ons
* Add-ons (contract 1.4.0, backwards compatible): wpac_create_adjustment() can refer to a commission (parent_id, reference – information only, refunds leave the booking untouched); new functions wpac_portal_url() and wpac_mail_sender(); new actions wpac_creative_created and wpac_creative_updated
* Changed: manual bookings for a commission (e.g. a penalty or a bonus) stay untouched when the order is refunded; the refund only reduces the calculated commission in proportion
* New: optional S3-compatible object storage for credit notes, correction credit notes and cancellations (AWS S3, Hetzner, Wasabi, MinIO, Cloudflare R2), configured only via WPAC_S3_* constants; Integrations → System status shows the store with a "Test connection" button; wp wpac statements migrate --to=s3 [--dry-run]; filter wpac_statement_store; retention deletion only marks a document deleted once the store confirmed it
* Privacy: the privacy policy text matches the cookie mode (consent: Art. 6(1)(a) GDPR and § 25(1) TDDDG; "always": no claimed legal basis plus an operator note, also in Site Health); shop-session storage is described as server-side
* Privacy: partner statistics by campaign and sub-ID combine rows with fewer than 3 sales into one "Other" row (filter wpac_subid_min_group); admin reports unchanged
* Fixed: commission status hooks and wpac_commission_paid/wpac_payout_paid could fire before the commit inside an outer transaction; all core events now wait for the commit and are dropped on rollback; wpac_code_request_rejected passes the row ID as fourth argument
* Not part of 0.15.0: a separate interface for workflow engines. A provisional draft (a core-built event envelope and workflow read functions) was taken out before the release and returns only after the shared suite specification is accepted; the documented actions and the read API of contract 1.4.0 are unchanged
* Fixed: no PHP warning in credit note PDFs when the frozen operator data has no address
* Docs/tests: one commission per order across WooCommerce, Pass Captain, Voucher Captain and REST/PHP is covered by tests; partners never see buyer data; Form Captain assessment and Review Captain proposal in docs/CONTRACT.md
* Dev: CI also runs the unit tests and one integration cell on PHP 8.5

= 0.14.0 =
Expert audit round 14 (12 perspectives); database schema 15 (one index widened online, new table visits_daily):
* New: credit notes, correction credit notes and cancellations as electronic invoice (EN 16931 CII XML; XRechnung 3.0 profile when all its data are known) – download next to every PDF in the partner area and admin, optional attachment to the partner e-mail (setting "Send e-invoice", automatic for domestic VAT-registered partners), Leitweg-ID setting, filters wpac_einvoice_xml / wpac_einvoice_data
* New: e-mail templates in the admin (Affiliate Captain → E-mail templates): subject and text of every partner e-mail with placeholders ({name}, {link}, {code}, {rate}, {portal_url}, {amount} …), reset to default, test send, optional simple HTML layout with plain-text part; the approval/welcome e-mail contains partner link, code and commission rate
* Security: linking, disconnecting and re-sending the account link, changing the e-mail of a partner with portal access or payout details and the VIES check need the payout permission; new bank details entered within 30 days after an e-mail change or account link wait for approval; partner (also at the previous address) and admin are informed
* Security: no code validity oracle via consent script, cookie or landing status; IP limit for unknown codes
* Fixed: unsubscribe links only act after confirmation (mail scanners no longer unsubscribe partners); one-click unsubscribe (RFC 8058) for Gmail/Yahoo
* Fixed: the self-referral address check compares whole words and the exact house number (neighbours no longer lose their commission)
* Fixed: unpublished landing pages and links of paused, terminated or unknown partners lead to the default landing page instead of a 404; new monitor check
* Fixed: partner statistics, monthly table and CSV export use the site time zone; the date filter of the partner payouts tab works
* Fixed: partners whose partnership ended can update their payout details while money is open
* Fixed: refund rate counts only refunds, cancellations and chargebacks; conversion rate counts only sales from link clicks and shows "—" without visits
* Fixed: after a reinstall, stale coupon and order meta no longer point to new partners; uninstall and tools/purge-retained.php handle deleted network sites and pending scheduled tasks
* SEO: "noindex, follow" for pages with partner parameters, the partner area and confirmation pages; landing redirects pass on all utm_* parameters and click IDs; bot filter extended; reserved names are refused as referral parameter
* Partner area: tier bonus explained in plain words with a progress bar; copyable HTML text link with rel="sponsored noopener"; labelling duty with channel examples and an optional visible disclosure label in banner embed codes; status-specific messages for pending, rejected and terminated applicants
* Privacy: consent banner status is only green with a connected banner (handbook recipes for Borlabs, Complianz, Real Cookie Banner, Usercentrics, CCM19, Cookiebot); customers' right to object in the privacy policy text; record of processing activities corrected, English template; terms proof covers the rendered page; notice for cookie lifetimes above 395 days
* Terms template: independence (§ 89b HGB), credit note format incl. e-invoice, small business status, labelling duty, data protection roles
* Performance (database schema 14): partner statistics by campaign and sub-ID are answered from a widened visit index (changed online, without locking the table) and cached for 10 minutes per partner and period; the editor's "Partner traffic" box is cached; the report cache generation is no longer autoloaded
* Performance: daily aggregation of partner link visits (table visits_daily): partner area, admin reports and monthly e-mails read visit counts per partner, day, campaign and sub-ID from a few rows instead of millions; existing visits are added in the background, until then the raw data are used; deleted on partner erasure and after the retention period; the campaign table in the partner area shows 25 rows per page
* Performance: the rate-limit clean-up continues with a time budget until no expired counter is left; the monitor warns when it falls behind
* Privacy: erasing a partner with millions of link visits deletes them in short batches; the WordPress eraser continues page by page and a background task finishes the rest
* Tracking: the beacon route stays reachable when security plugins block the REST API for guests, falls back to admin-ajax.php, and Site Health and the monitor report a blocked beacon; reloads no longer resend the beacon; the WooCommerce cart is only loaded for visitors with a shop session; the beacon is excluded from "delay JavaScript" in WP Rocket, LiteSpeed Cache, Perfmatters and FlyingPress
* Dev: CI checks deprecations and notices, integration tests on PHP 7.4 and 8.4, smoke test on PHP 8.4, PHPStan level 3

= 0.13.0 =
Expert audit (8 reviewers); database schema 13 (indexes only):
* Fixed: a payout claimed by a payment provider add-on can no longer be exported again (SEPA, transfer list, PayPal file) – it could have been paid twice; a claimed payout can be cancelled in the admin only 45 days after the claim (filter wpac_claim_cancel_after)
* Fixed: a cancelled payout no longer gets a credit note without its cancellation document
* Fixed: correction credit notes compute VAT per VAT group of the corrected credit note (treatment at the time of the service), leave non-taxable amounts out and no longer accumulate rounding; mixed credit notes are corrected per group; settled corrections are shown separately on the next credit note
* Fixed: amounts like "1.000" in repayments and manual bookings were read as 1.00; input with too many decimals is refused
* Fixed: credit, cancellation and correction prefixes must differ (no duplicate document numbers)
* Fixed: the partner broadcast e-mail could never be sent
* Fixed: a cancelled order with a not yet released increase could recover too much; a deleted WooCommerce refund now gives its deduction back
* Security: creating a WooCommerce coupon for a partner also needs the WooCommerce permission to publish coupons; blocked or expired partner codes are not offered
* Privacy: the statement sweep marker stores only hashes and covers correction credit notes; attributions are deleted after the retention period; applications never decided are anonymised after a configurable period; customer erasure removes the order meta and reports what is kept; the personal data export includes audit entries, tax history and mail opt-outs; e-mail addresses are masked in logs; uninstall removes all options, user meta and cron hooks
* Performance: portal.css only loads where the partner area or a block is shown; the statement sweep runs in cron instead of visitor requests; new indexes and cached totals for the audit log and commissions; reports cached for 10 minutes and cleared on bookings
* Accessibility: labels for all admin form fields, autocomplete in the partner area, per-field registration errors, better contrast, payout method switch without JavaScript, announced notices
* Admin: the payout export reloads the page only after the download started; payout run cut-off and month in the site time zone
* Fixed (audit round 13, 9 reviewers): a deadlock or lock timeout in the middle of a booking is rolled back and retried instead of reporting success; order edits, refunds and refund deletions run under a per-order lock
* Fixed: repayments and write-offs no longer count as taxable net on credit notes, the annual summary and the small business warning; a deleted refund gives back exactly what was deducted (also for fixed rates per piece); a partial refund of a raised line takes back the open increase first
* Fixed: ambiguous amounts like "12,345" are refused instead of read as thousands; currencies use their real number of decimals (BTC 8)
* Privacy: the personal data export no longer contains internal reasons or fraud markers and masks bank details; a changed customer key keeps old links and warns until confirmed; old commissions are pseudonymised after the retention period
* Add-ons: new action wpac_affiliate_erased after a partner erasure; wpac_commission_review and the error codes wpac_affiliate_db / wpac_status_not_saved are documented in the contract; wpac_get_payouts() loads payout profiles once per page
* Compatibility: all WooCommerce currencies accepted; refused payloads of the integration contract are listed under Integrations; hints for edge caches and multisite cron; read/write API validates arguments strictly

= 0.12.0 =
Database schema 12:
* Payouts: correction credit notes for paid payouts (own gapless number series "KG-…", prefix configurable): corrected net amount with reason, before/after/difference with the VAT treatment frozen on the original credit note; the difference is booked to the partner account (shortfall paid in the next run, overpayment offset later); an open objection is resolved automatically; PDF by e-mail and in the partner area
* Money: line items raised or added after payment are booked automatically ("Order increase", at the rate of the original commission; new lines with the current rules); refunds afterwards include the increase
* Partners: "Create coupon for partner" creates a WooCommerce coupon and links it to a partner code in one step
* Admin: audit log, payouts and creatives lists with sortable columns, search, paging and rows-per-page screen options
* Privacy: credit notes deleted after the retention period are also removed on every other app server (per-server sweep, new command wp wpac statements sweep); deleted credit notes are never served or rebuilt
* WordPress.org: icon, banner and screenshots
* Add-ons (contract 1.3.0): public read/write functions for partners and commissions (wpac_get_affiliate(s), wpac_get_commission(s), wpac_update_affiliate, wpac_set_affiliate_status, wpac_set_commission_status, wpac_create_adjustment), portal hooks for white-label add-ons (wpac_portal_before/after, wpac_portal_classes, wpac_portal_labels, wpac_mail_from_name), wpac_commission_created for every new ledger booking and new action wpac_payout_cancelled
* Add-ons (contract 1.3.0): payouts can be paid through a payment provider add-on – read, claim, mark paid or release a payout with the same guards against paying twice as the export files; a claimed payout cannot be cancelled in the admin for 7 days

= 0.11.0 =
Renamed to "Affiliate Captain" (folder and text domain "affiliate-captain"); expert review rounds 5 to 7 (money, VAT, privacy, tracking, operations, partner area); database schema 11:
* Fixed: saving a partner, a public name/website change, a creative draft or a commission event now reports an error (and rolls the booking back) instead of claiming success when a value is too long or the database refuses it
* Admin: count bubble and dashboard notice for commissions that need review; optional hourly digest e-mail to the operator (off by default)
* Reports: the admin campaign report lists each partner's campaigns separately instead of adding up same-named campaigns
* Fixed: with WPML/Polylang, mails to partners without their own language, mails to the operator and credit notes use the site's default language instead of the current request's language
* New filter wpac_uninstall_time_budget for network uninstalls
* Fixed: uninstalling with unlimited statement retention no longer fails on MySQL 8 in strict mode (zero date in the retention check)
* Money: a partial refund before booking a previously failed sale is no longer deducted twice; tax-only refunds no longer cause a fatal error; a fully refunded order that is completed later no longer restores the full commission
* Money: trashing or deleting an order reverses its commission, restoring it reinstates it; line items lowered after payment are corrected; commissions of orders on hold or in a chargeback dispute are not released
* Money: amount refunds are spread net over the line items; negative fees and redeemed gift cards reduce the base, gift card purchases earn no commission, bundles count as one line; the commission base is capped at the order total
* Money: amounts in currencies with three decimals (KWD, BHD …) are no longer multiplied by 1000 when settings are saved; changing the programme currency converts minimum payout, review limit, fixed default rate and exchange rates
* VAT: clawbacks, dunning, repayments and write-offs include the VAT of the original credit note; a settled balance gets a correction document automatically; repayments and write-offs are shown as not taxable
* VAT: the treatment follows tax status and rate at the time of the commission, not the payout date; no payouts with a negative or too small gross amount; tax changes by partners apply only after admin approval (mail with old and new values); VAT ID format and country check; domestic businesses can enter a tax number; an invalid VIES result also blocks credit notes with German VAT; warning when small-business limits are exceeded
* Security: lifetime customer links are only created by orders with a customer account and a commission, never by guest orders; links are visible and removable in the order box and via `wp wpac customer-link`
* Security: changing IBAN or payment details in the partner area requires the password; early approval and order (re)attribution need the payout capability; new read-only role "Tax advisor"; tax data is hidden in the audit log and export without the tax capability
* Security: private partner groups only open on pages whose form a partner manager approved; only partner managers can promote content as partner targets; `CF-Connecting-IP`/`X-Real-IP` are only trusted when enabled by filter; a disabled checkout code field can no longer be bypassed; all exception messages are escaped
* Data integrity: terminations, Art. 18 restrictions, rejections and settings with umlauts at the length limit are stored reliably (character-safe truncation); follow-up actions only run after a successful save
* Lifecycle: after an uninstall that keeps records, partner IDs stay reserved and are never reused; taking over the old "WP Affiliate Captain" copy no longer switches off a multisite network and disables "delete all data" of the old copy; an update into the old folder switches to the new main file; site clones and staging copies are detected and switch to maintenance mode
* Tracking: consent given in the banner after landing (WP Consent API or `wpacConsentGranted()`) still stores the partner link; the attribution survives an aborted payment; expired or inactive first touches no longer block valid partner links
* Tracking: prefetch/prerender, link previews, monitors, canonical redirects, reloads and own clicks of partners and admins no longer count as visits; `?add-to-cart=…&partner=…` is fully tracked; the beacon no longer loses touches behind CDNs
* Caching: with JavaScript tracking, landing pages stay cacheable for guests; partner area, `/partner/slug/` and `/codes/{code}` are never cached; UTM placeholders such as "*_STRIPPED" are dropped; new setting "Cookie domain" for landing and shop on different subdomains; referral cookie per site in multisite
* Fraud: self-referral detection compares billing name and address with the payout profile; the same IBAN at several partners is reported; new rule "coupon replaced another partner's referral"; new installs start with sensible thresholds; usage limits of partner codes hold under parallel orders
* Privacy: the GDPR export is complete and paged (objections, VIES result, dunning, balances, all lifetime links and orders); data of ended partnerships is anonymised after the retention period; the referrer host is only stored with consent; temporary export files are private and deleted on abort
* Contract: `wpac_record_reinstatement()` and `POST /reinstatements`; refunds that arrive before the sale are parked; stricter payload validation (duplicate item IDs, dates, amounts, limits); REST 503 with `Retry-After`; errors from the contract leave an order note
* Payouts: credit note PDFs are created in the background queue (no timeouts with many partners); "available for payout" shows the real gross amount; payout requests and the minimum work in every currency; failed cancellation documents are retried automatically; credit notes and cancellations are mailed to the partner with the PDF
* Payouts: new PayPal payout file, transfer list for German Excel, feedback after SEPA/CSV/PayPal download, status filter; SEPA names are transliterated; terminating with "forfeit" cancels payouts not yet exported; the "payout schedule" setting was removed (it had no effect)
* Credit notes: one note per VAT treatment, no German legal references outside DACH, always in the site language; long order numbers and product names wrap; characters outside CP1252 are transliterated; a statement missing on one app server is rebuilt on download
* Partner area: new "Statistics" tab (period filter, conversion, earnings per month, campaigns and sub-IDs); partner links accept a sub-ID (`&sub=`); amounts in all booking currencies; own conditions and the accepted terms version are shown; filters, CSV export and paging for commissions and payouts
* Partner area: the link generator accepts www and case variants and paths and creates a QR code; creatives with embed code, dimensions and sub-ID; mail preferences and broadcast mails to all partners or a group; partners land in the partner area after login and get a "Partner area" entry in WooCommerce "My account"
* Rules: rules on parent categories apply to subcategories; finer rule selection (variation, exact SKU); new settings "Rule precedence", "Hold period starts" (payment/completion) and "Commission on renewals for (months)"; manual bookings and corrections, rejected commissions can be reopened
* Admin: settings reorganised (new tabs "E-mails & reports" and "Data & maintenance"); integrations page in tabs; partner list with code, balance, payout data, terms and login columns, screen options and bulk rejection; help tabs; product search and category picker in rules; partner picker without the 500/1000 limit; setup checklist after activation with a draft of the partner terms
* E-mails: central sending with filter `wpac_mail` and logging of failures; configurable sender and Reply-To; unsubscribe link and `List-Unsubscribe` for the monthly mail; confirmation for applicants; optional commission mails; visitor-triggered admin mails in the operator's language
* Operations: the balance reconciliation checks all accounts incrementally within a time budget; old visits are purged even at very high click volumes; daily maintenance and tier bonuses continue after minutes instead of the next day; reports, monthly mails and tiers follow the site time zone; new indexes, redundant ones removed
* Operations: failed sales stay in the queue with a new "Dismiss" button; a missing integration uses no attempts; `wp wpac support`, `wp wpac jobs list` and `--network` for WP-CLI; failing cron steps show in Site Health; the monitoring token survives a salt rotation; unreadable bank details are detected and block payouts
* Blocks: CSS classes, anchors, alignment and spacing; several application forms per page have unique IDs and their own errors; the application form prevents page caching in builder templates, patterns and widgets
* Accessibility and i18n: contrast in dark mode, stronger focus ring, labelled copy buttons, screen-reader friendly code table and QR code; admin dates, percentages and country names localised; RTL support; complete German translation
* CI: plugin check and coverage jobs fail again on errors (pipefail); release notes are taken from the changelog section only

= 0.10.0 =
Second five-expert review (money, legal, operations, business flows, CI); database schema 8:
* Money: VAT mode and rate are stored per payout item; corrections keep the treatment of the original credit note, are printed in their own section with a reference to it, and VAT is shown per rate; operator data is frozen per payout; payouts are blocked with a clear reason for reverse charge without the operator's VAT ID, self-billing without a terms page, or a VAT ID that VIES reports as invalid
* Monthly mail: failures are stored per month, the retry is locked against parallel runs, a daily watchdog restarts a stalled batch chain; reports and the monthly mail show write-offs
* Privacy: an erasure request restricts processing (Art. 18 GDPR) instead of changing booking texts; free texts, terms records and objections are deleted once the retention period has ended; retention minimum by operator country (DE 8, AT 7, CH 10 years); partners can request restriction in the portal
* Privacy: extended policy text (beacon, retention periods, legal bases, recipients, rights) and a note in the application form; the beacon only sends the host of the previous page and only with marketing consent; the data export now covers commissions, attributions, visits, payouts and notes; double opt-in for all applications; name/website changes of approved partners are reviewed
* New: objections to credit notes (portal + admin), VIES check of VAT IDs, annual overview PDF for partners, record of processing activities template, tools/purge-retained.php for deleting retained data after uninstall
* Operations: schema check case-insensitive and limited to own tables, alarm for a stuck migration, every cron step isolated (queue first), job time budget with continuation, credit note generation with claim and back-off, own rate-limit table, notice for partners who cannot be paid
* Operations: Site Health test and debug info, monitoring endpoint wpac/v1/health with token and daily alarm mail, WP-CLI (wp wpac status|health|upgrade|jobs|cron|verify|maintenance), Action Scheduler when available, WooCommerce logger, maintenance mode, multisite network activation in batches
* Business flows: subscription renewals inherit the partner; commissions are reinstated after a won chargeback or a reactivated order; orders can be re-attributed to another partner; clawbacks before payment are taken out of the open payout; reminder flow and repayment booking for negative balances of ended partners; daily balance reconciliation with alarm; transfer list (CSV) for payouts in any currency
* CI: browser and cross-plugin tests (also with Redis object cache), MySQL 8.4, lower_case_table_names, multisite, upgrade from the previous release, PHPCS/WPCS security sniffs, PHPCompatibilityWP, PHPStan, composer audit, coverage; the release publishes exactly the tested ZIP

= 0.9.0 =
* Partner area: new tab "My account" – partners change name, website and channel themselves; a new e-mail address is used after confirmation via link
* Operators can change a partner's e-mail; warning when no WordPress user is linked (the partner cannot log in)
* Negative balance (clawbacks without new earnings): can be written off with a reason (audited, account stays consistent)
* WooCommerce Subscriptions: new setting "Commission on subscription renewals" (default on, as before)
* Optional JavaScript tracking for full-page caches/CDNs that serve pages with the referral parameter from the cache; a visit is never counted twice (REST wpac/v1/touch, off by default)

= 0.8.0 =
Review of all modules (security, money, legal, operations, usability):
* Money: a refund that arrives while the sale is still in the retry queue is no longer lost; corrections are only paid out after their commission is approved; balances are booked from the locked current status; refunds with a filtered commission base, several refund lines per item and WooCommerce refunds with 0-total lines are handled correctly
* Foreign currencies: fixed-amount rules are converted with the exchange rates (never replaced by a broader percent rule)
* WooCommerce: "failed" after payment counts as chargeback; the checkout code field is no longer prefilled from the link/cookie
* Tiers: no bonuses for paused or terminated partners, late approvals are re-checked, months cannot be closed before their hold period ended
* Payout requests are settled by regular payout runs
* Lifetime customer links: removed when the first order is fully reversed; Pass Captain no longer maps a typed guest e-mail to a user
* Tracking: signed referral cookie with a server-side attribution window, first touch also across shop sessions, withdrawing consent also ignores the consent-based session referral, referral landings bypass full-page caches
* Security: registration stores nothing before nonce/honeypot/rate-limit checks; private group signatures are bound to the published page; vanity slugs only work in links (not at checkout or via REST); unknown codes no longer cause full table scans
* Credit notes: name, address and (for small businesses) tax number or VAT ID are required, also the operator's address and VAT ID/tax number; with self-billing a payout needs accepted terms; VAT notes follow the operator country (DE/AT/CH); every payout needs its PDF before export or payment
* Retention: statements at least 10 years, cancellations from their own date, new "tax audit / legal hold" switch, financial audit log kept as long as the statements, uninstall keeps records that must still be retained
* Privacy: bank details of erased partners are deleted once everything is settled; free-text reasons are scrubbed; rejected applications are anonymised after 180 days; terms acceptance stores text, page, revision and time
* Operations: schema upgrades with a lock, warning when scheduled tasks do not run, isolated daily steps, jobs with lease (a crashed run no longer retries forever), time budget for the hourly approval, stable batches for the monthly mail, new report indexes (database schema 7)
* Partner area: reasons for rejected commissions, payout requests and account status; read-only access for terminated partners; "transferred on" dates; the payout form keeps entries after an error; mobile-friendly tables
* E-mails: welcome mail for auto-approved partners, "payout transferred" mail
* Admin: confirmations for destructive actions, labelled reason fields, readable statuses
* Note for the update: partners whose payout details lack name or address (or, as small businesses, a tax number or VAT ID) are held back from payouts until they complete them; the payout preview shows the reason. Enter your own address and VAT ID or tax number under Settings → Payouts.

= 0.7.0 =
* Faster campaign and content reports with many visits (new indexes, database schema 6)
* Old visits and audit entries are deleted in small batches
* Accessibility: labels for all admin form fields, better contrast and link marking (checked with axe)
* Browser test suite (Playwright + axe) in tests/e2e
* WordPress multisite: network activation sets up every site, new sites are set up automatically, deleted sites drop their tables, uninstall per site
* Privacy: with the WP Consent API but no consent banner, the affiliate cookie is no longer set (the API alone is not a consent)
* The monthly report is sent only once when cron runs overlap
* Cookie-free referrals keep campaign and content for the reports
* No database errors in the log when the same order is reported concurrently

= 0.6.0 =
* Integration contract 1.1.0 (compatible with 1.0.0): new `wpac_current_touch()` for sources with their own checkout
* Adapters for WP Pass Captain (native ticket orders, refunds, cancellations, event cancellations) and Voucher Captain (partner per code campaign)
* Forms return to the page they were sent from (fix for sites where the referer equals the form URL)

= 0.5.0 =
* Partner account ledger: append-only, hash-chained bookings with running balance and integrity check (account statement per partner)
* Monthly tier bonuses are recalculated after closing; differences are booked as corrections
* Partner and commission lists use the WordPress list table (sorting, views, search, bulk actions)
* Internal restructuring: WooCommerce integration split into focused classes, shared paging helper

= 0.4.0 =
* Setup checklist with automatic creation of the application, partner area and landing pages
* Settings, rules and partner details organised in tabs; dependent fields in the rule form
* Partner area: start section with partner link, copy buttons and next steps; helpful empty states; status badges
* Application form keeps entries and marks the faulty field; required fields explained
* Admin messages no longer passed in the URL; readable source/type labels; confirmations for destructive actions
* Accessibility: labels, focus styles, aria-current, live announcements; improved German wording

= 0.3.0 =
* Credit notes (self-billing) with VAT handling, gapless numbering and cancellation documents
* Double opt-in for applications, random partner codes, proxy-aware rate limiting
* Consent-aware shop session tracking, complete privacy export/erasure, retention periods
* Atomic ledger and payout state changes, refund locking, payout cut-off handling
* Performance: indexes, request cache, targeted editor statistics, batched monthly e-mails
* Blocks use block.json (apiVersion 3)

= 0.2.0 =
* Reporting, editor blocks, REST API, German translation, fraud rules, multi-currency rules

= 0.1.0 =
* Initial version

== Upgrade Notice ==

= 0.22.0 =
No database change. New setup wizard, country profiles, texts per language and payout outside SEPA; defaults keep the current behaviour. Add-ons keep working (contract 1.10.0).

= 0.21.0 =
Database schema 17 (rule columns, added online). New settings for commission base, withholding, logo on documents, document numbers, payout reminder and feature switches; defaults keep the current behaviour.

= 0.20.0 =
Settings register with help texts for every setting; optional notes about Pro add-on features (can be switched off). No database change; add-ons keep working.

= 0.19.0 =
Add-on contract 1.7.0: commission status actions also pass the previous status. No database change; existing add-ons keep working.

= 0.18.0 =
New optional Form Captain connector for partner applications (always pending, double opt-in). No database change, no contract change.

= 0.17.0 =
Requires WordPress 7.0+ and WooCommerce 11.2.2+. New read-only review quality for admins (needs a review plugin) and documentation of all add-on actions. No database change.

= 0.16.0 =
Requires PHP 8.5 or newer; MySQL 9.7 or MariaDB 12.3 recommended. Check the PHP version of your host before updating (Tools → Site Health → Info → Server). No database change. Coupons named like a chosen partner code now need a coupon link.

= 0.15.0 =
New: automatic partner coupon after a partner link, code requests by partners, password confirmation before money-relevant admin actions, "Recruited by" and the add-on contract 1.4.0. Back up first; schema 16 adds one column with an index to the partner table.

= 0.14.0 =
Security and compliance update: e-invoice (EN 16931 XML) for credit notes, editable e-mail templates, approval for bank-detail changes after account changes. Back up first; schema 15 widens one index online and adds a visit summary table filled in the background.

= 0.13.0 =
Audit fixes: no double payouts of claimed payouts, correct VAT on correction credit notes, safe retries after database deadlocks. Back up first; schema 13 only adds indexes (waits at most 10 s for locks, retried later by cron).

= 0.12.0 =
Make a backup first; the database update to schema 12 (new table for correction credit notes) runs automatically. New: correction credit notes for paid payouts, automatic booking of raised order lines, coupon creation for partners, sortable admin lists and the add-on contract 1.3.0.

= 0.11.0 =
Renamed to "Affiliate Captain" (folder "affiliate-captain"). Make a backup first; the database update to schema 11 runs automatically. Install it next to "WP Affiliate Captain" and activate it: the old copy is switched off, all data stays. Then delete the old copy. Needs WordPress 6.3+.

= 0.10.0 =
Database update to schema 8 (new columns on payouts and payout items) – make a backup before updating. Payouts are now blocked with a clear reason when your own VAT ID, the terms page or a valid partner VAT ID is missing; check the payout preview after the update.

