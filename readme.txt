=== CertiBill – E-Invoicing for Factur-X and WooCommerce ===
Contributors: yuuc
Tags: factur-x, woocommerce, en16931, facture electronique, e-invoicing
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Factur-X PDF/A-3 + EN 16931 CII XML invoices & credit notes for WooCommerce, with compliance audit, B2B checkout, webhooks & CSV/XML e-reporting.

== Description ==

**CertiBill – E-Invoicing for Factur-X and WooCommerce** prepares your WooCommerce store for the **2026/2027 French & European Electronic Invoicing reform (Facturation Électronique & E-Reporting)** with a clean, HPOS-native, PHP 8.1+ architecture.

Unlike flat visual PDF invoice tools, this plugin builds **hybrid Factur-X PDF/A-3b files** embedding a strictly structured **UN/CEFACT CII XML (`factur-x.xml`)** conforming to **European Standard EN 16931** (profiles **EN 16931 / COMFORT** and **BASIC**), verifies mandatory compliance rules before issuance, adds B2B SIREN/SIRET fields at checkout, exports B2C e-reporting summaries in CSV and XML, and connects cleanly to external accounting tools via HMAC-SHA256 webhooks.

*Trademark & Affiliation Notice:* **CertiBill** is an independent open-source plugin developed by [DeepFix](https://deepfix.fr/). It is not affiliated with, endorsed by, or sponsored by FNFE-MPE, FeRD (Factur-X), or Automattic / WooCommerce.

= Complete Feature Set (100% Free & Unlocked) =

* **Hybrid Factur-X Invoices & Credit Notes (PDF/A-3b + CII XML EN 16931):**
  * Generates PDF/A-3b documents with embedded `sRGB.icc` OutputIntent, Unicode TrueType fonts, `/AFRelationship /Alternative`, embedded `factur-x.xml`, and Factur-X 1.0 XMP metadata.
  * Native PHP `DOMDocument` CII XML generation (`rsm:CrossIndustryInvoice`) supporting both **EN 16931** and **BASIC** profiles.
  * Full support for **WooCommerce Refunds as Credit Notes (UNTDID 1001 TypeCode `381`)** referencing the original invoice (`BT-25` / `BT-26`), alongside Commercial Invoices (`380`).
  * Immutable sequential annual numbering with customizable prefixes (`FA-2026-00001` / `AV-2026-00001`) protected against concurrent collisions.
  * Automatic generation on configurable WooCommerce order statuses and optional automatic attachment to customer emails + My Account download button.

* **Built-in EN 16931 Compliance Validator:**
  * Audits every order before invoice generation: Seller & Buyer legal identity, French 9-digit **SIREN** & 14-digit **SIRET** validation (official Luhn checksum including the INSEE La Poste rule), EU VAT number syntax & French control-key verification, complete postal addresses, ISO 3166-1 / ISO 4217 codes, and exact **HT / VAT / TTC** arithmetic coherence.
  * Visual compliance badges (**EN 16931 Compliant** green, **Warnings** orange, **Missing Data** red with error tooltip) directly in the WooCommerce Orders list (HPOS & Legacy) and Order Detail meta box.
  * Scalable **AJAX Batch Audit & Generation** tool using paginated HPOS queries to audit and generate Factur-X files for historical orders without memory spikes.

* **Smart B2B Checkout & Opt-In French SIREN/SIRET Lookup:**
  * Adds **Customer Type (Individual / Business)**, **SIREN / SIRET**, **EU VAT Number**, and optional **Service / Routing Code (Chorus Pro / PDP `BT-10`)** to both **Classic WooCommerce Checkout** and **WooCommerce Checkout Blocks**.
  * Optional, **disabled by default** administrator opt-in auto-completion of company legal name, street address, postcode, city, and French EU VAT number from the free official French Government public API (`recherche-entreprises.api.gouv.fr`) — no API key required.

* **Universal HMAC-SHA256 Outgoing Webhooks (n8n, Make, Zapier, ERP):**
  * Disabled by default; once explicitly enabled and configured by the store administrator, automatically sends structured JSON payloads containing invoice data, VAT breakdowns, download links, and optional Base64-encoded XML & PDF/A-3b files whenever an invoice or credit note is generated.
  * Cryptographically signed via `X-CertiBill-Signature: sha256=<hmac>` plus `X-CertiBill-Event` and `X-CertiBill-Timestamp` headers.
  * Includes a one-click **Send Test Webhook** diagnostic button inside WooCommerce settings.

* **B2C & Multi-VAT / EU OSS E-Reporting Export (CSV & Structured XML):**
  * Select any date range and download a consolidated **UTF-8 CSV** (Excel-ready with BOM and formula-injection protection) or **Structured XML** summary grouped by period, destination country, tax regime (Domestic FR / EU OSS / Non-EU Export), VAT rate, and payment method.

* **100% WooCommerce HPOS & WordPress.org Standards Compliant:**
  * Officially declares compatibility with **High-Performance Order Storage (HPOS)** and **Cart & Checkout Blocks**.
  * Exclusively uses WooCommerce CRUD APIs (`wc_get_order()`, `wc_get_orders()`, `$order->get_meta()`, `$order->update_meta_data()`, `$order->save()`).
  * Stores generated PDF/XML invoices in a protected upload directory (`wp-content/uploads/certibill-for-factur-x-and-woocommerce/`) using 160-bit cryptographically random filenames guarded by `.htaccess`, `web.config`, `index.php`, and authenticated nonce-verified downloads.

= Developer Hooks & Extensibility =

Developers can customize every stage of the pipeline using standard WordPress actions and filters:

* `certibill_after_invoice_generated` & `certibill_after_credit_note_generated` — Trigger custom accounting, ERP, or PDP transmissions.
* `certibill_validate_vat_number` — Plug live VAT verification (e.g. VIES) into Checkout & Compliance Audit.
* `certibill_invoice_xml_dom` & `certibill_ereporting_xml_dom` — Extend or customize the generated XML `DOMDocument`.
* `certibill_pdf_theme_colors`, `certibill_pdf_logo_path`, and `certibill_custom_source_pdf_path` — Customize PDF visual appearance or wrap custom PDF templates into PDF/A-3b.
* `certibill_webhook_payload` — Enrich outgoing JSON webhook payloads.

Need technical assistance or custom ERP/PDP integration? Visit [deepfix.fr](https://deepfix.fr/).

= External Services =

This plugin makes **zero** external network requests out of the box. Two optional external integrations are **disabled by default** and activate only after explicit opt-in by the store administrator:

1. **French Company Registry Auto-Completion (Optional — Disabled by Default):**
   * **When enabled:** If an administrator explicitly enables *SIREN / SIRET Auto-Completion* under *WooCommerce → CertiBill → Checkout B2B*, the plugin queries the official free French government public API (`https://recherche-entreprises.api.gouv.fr/search`) operated by DINUM / Etalab / INSEE when a business customer enters a valid 9-digit SIREN or 14-digit SIRET at checkout.
   * **Data transmitted:** Only the numeric SIREN or SIRET identifier entered in the checkout field (no personal customer email, personal name, IP address, or order details are sent).
   * **Purpose:** Pre-filling the buyer's official company legal name and registered French postal address. Responses are cached locally for 24 hours in WordPress transients.
   * **Documentation & Terms of Use:** [https://recherche-entreprises.api.gouv.fr/docs/](https://recherche-entreprises.api.gouv.fr/docs/) and [https://www.data.gouv.fr/fr/terms/](https://www.data.gouv.fr/fr/terms/)
   * **Privacy Policy:** [https://www.data.gouv.fr/fr/suivi/](https://www.data.gouv.fr/fr/suivi/)

2. **Custom Outgoing Webhooks (Optional — Disabled by Default):**
   * **When enabled:** If an administrator explicitly enables *Outgoing Webhooks* and enters a destination URL under *WooCommerce → CertiBill → Webhooks & API*, the plugin sends HMAC-SHA256 signed JSON invoice payloads (and optional Base64 XML/PDF files) strictly to that administrator-configured URL.
   * **Terms & Privacy:** Governed by the operator of the destination endpoint chosen by the store administrator.

== Installation ==

1. Ensure your site runs **WordPress 6.4+**, **WooCommerce 8.9+**, and **PHP 8.1+** (with `dom`, `libxml`, `mbstring`, and `zlib` PHP extensions).
2. Upload the `certibill-for-factur-x-and-woocommerce` folder to `/wp-content/plugins/` or install the ZIP file via **Plugins → Add New → Upload Plugin**.
3. Activate **CertiBill – E-Invoicing for Factur-X and WooCommerce** through the WordPress **Plugins** menu.
4. Go to **WooCommerce → CertiBill → Company** and fill in your company legal name, 9-digit SIREN, EU VAT number (or VAT exemption art. 293 B), and complete postal address.
5. Configure your preferred Factur-X profile (`EN 16931` recommended), sequential numbering prefixes, B2B checkout fields (and optional opt-in SIREN lookup), and optional webhooks.

== Frequently Asked Questions ==

= Is this plugin compatible with WooCommerce HPOS (High-Performance Order Storage)? =

Yes. CertiBill declares official HPOS and Cart/Checkout Blocks compatibility and exclusively uses WooCommerce CRUD methods (`wc_get_order()`, `wc_get_orders()`, `$order->get_meta()`, `$order->update_meta_data()`, `$order->save()`).

= Does it generate real PDF/A-3 hybrid Factur-X invoices with embedded XML? =

Yes. Every generated invoice and credit note is a PDF/A-3b file with embedded `sRGB.icc` color profile, embedded Unicode fonts, Factur-X 1.0 XMP metadata, and an embedded `factur-x.xml` CII D16B EN 16931 XML attachment linked via `/AFRelationship /Alternative`.

= Are WooCommerce refunds supported as EN 16931 Credit Notes? =

Yes. When a partial or full refund is created in WooCommerce, the plugin automatically generates a dedicated Factur-X Credit Note (`TypeCode 381`) with its own sequential credit note number (`AV-YYYY-NNNNN`) and a `ram:InvoiceReferencedDocument` link back to the original invoice number and issue date.

= Does the plugin send data to external servers by default? =

No. Both the French SIREN/SIRET auto-completion (`recherche-entreprises.api.gouv.fr`) and Outgoing Webhooks are turned OFF by default and only run if explicitly enabled by the store administrator.

= How can I verify webhook authenticity in n8n, Make, or my ERP? =

Every outgoing webhook includes the `X-CertiBill-Signature` header formatted as `sha256=<hex_hmac>`, computed using HMAC-SHA256 over the exact UTF-8 JSON request body and your configured signing secret.

= Does it work if I am VAT-exempt (Micro-entreprise / Art. 293 B CGI)? =

Yes. Enable "Company is VAT-exempt" under **WooCommerce → CertiBill → Company**. The plugin automatically applies UNTDID 5305 VAT category `E` (0.00%) with your legal exemption mention (`BT-120` / `VATEX-EU-O`) in both the CII XML and the visual PDF.

== Screenshots ==

1. Seller EN 16931 identity configuration with instant SIREN Luhn validation and French VAT calculator.
2. Smart B2B WooCommerce Checkout with Customer Type selector and optional SIREN/SIRET company lookup.
3. WooCommerce Orders list (HPOS) featuring EN 16931 compliance badges, error tooltips, and one-click PDF/XML downloads.
4. Outgoing HMAC-SHA256 webhook settings with live Test Webhook diagnostics for n8n, Make, Zapier, and ERPs.
5. Retroactive paginated AJAX batch compliance audit and Factur-X generation progress tracker.
6. B2C / Multi-VAT / EU OSS E-Reporting CSV & Structured XML summary exporter.

== Changelog ==

= 1.0.0 =
* Initial public release of CertiBill – E-Invoicing for Factur-X and WooCommerce.
* Hybrid Factur-X PDF/A-3b + CII XML generator supporting EN 16931 (COMFORT) and BASIC profiles.
* Full WooCommerce Commercial Invoice (`380`) and Credit Note (`381`) sequential generation.
* Built-in EN 16931 compliance validator (Luhn SIREN/SIRET, EU VAT format, addresses, HT/VAT/TTC parity).
* Classic Checkout & WooCommerce Blocks B2B fields with opt-in `recherche-entreprises.api.gouv.fr` auto-completion.
* HMAC-SHA256 signed universal webhook dispatcher with live admin test sender.
* B2C / Multi-VAT / OSS E-Reporting CSV and Structured XML exporter.
* Paginated AJAX batch compliance audit and generation processor.
* Full WooCommerce HPOS compatibility and protected storage download controller with 160-bit random filenames.

== Upgrade Notice ==

= 1.0.0 =
First stable release ready for 2026/2027 Factur-X EN 16931 compliance on WooCommerce HPOS.
