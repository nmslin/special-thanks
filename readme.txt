=== Special Thanks ===
Contributors: nmslin
Tags: donation, sponsor, alipay, payment, thank-you
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

A lightweight WordPress donation and supporter thank-you wall plugin with Alipay Face-to-Face, Xiaodou Pay, YiFuT, CSV import/export, and a tamper-resistant credential vault.

== Description ==

**Special Thanks** is a lightweight WordPress donation and supporter wall plugin designed for clean integration with modern themes (including WPCOM JustNews).

Key features:
* Preset and custom donation amounts, supporter messages, and optional anonymous or custom nicknames.
* Live public thank-you wall with sorting (newest or highest amount) and pagination.
* Logged-in supporters who do not choose anonymous mode automatically display their WordPress avatar (`get_avatar_url()`).
* Anonymous supporters always display an anonymous badge and anonymous avatar on the frontend, even when a custom nickname is provided or while logged in.
* Multiple payment gateways: Alipay Face-to-Face (`alipay.trade.precreate`), Xiaodou Pay (Epay MD5 compatible & Open Platform v1 RSA2), and YiFuT (V2 SHA256WithRSA & V1 MD5).
* Local pure-JavaScript SVG QR code generation with zero external CDN dependencies.
* Tamper-resistant credential vault: `wp-config.php` read-only constant overrides, AES-256-GCM encryption (with CBC+HMAC fallback), HMAC-SHA256 integrity seal, admin password re-verification, and an independent security audit log.
* Admin management: add offline historical records manually, CSV batch import with downloadable template, CSV export with UTF-8 BOM and formula-injection escaping, single-record delete, and bulk hide/show/delete actions.

Developed by [nmsl.in](https://www.nmsl.in).

== Installation ==

1. Upload the `special-thanks` folder to the `/wp-content/plugins/` directory, or upload `special-thanks-v1.3.0.zip` via Plugins -> Add New -> Upload Plugin.
2. Activate the plugin through the Plugins menu in WordPress.
3. Configure payment gateways and display settings from the plugin admin page.
4. Add the `[wp_sponsor_wall]` shortcode to any page, or use the one-click page creator inside the plugin settings.

== Changelog ==

= 1.3.0 =
* Unified anonymous supporter rules across `class-db.php`, `templates/sponsor-page.php` (SSR), and `assets/js/frontend.js` (AJAX): all unbound records (`user_id <= 0`, including CSV imports and logged-out guests) and anonymous donations always display the gray default anonymous avatar and the `匿名` badge even when a custom nickname is provided.
* Placed the `匿名` badge directly to the right of the supporter nickname (before the date).
* Strengthened `.sl-avatar.is-anon` neutral gray styling and `.sl-tag-anon` contrast.

= 1.2.0 =
* Refined frontend anonymous display rules: always show the anonymous badge and anonymous avatar when anonymous donation is selected, even with a custom nickname or while logged in.
* Updated plugin author info and admin description with link to https://www.nmsl.in.
* Renamed plugin to trademark-safe `Special Thanks` (`special-thanks`) and resolved WordPress.org Plugin Check items (removed hidden files, updated `Tested up to: 7.2`, switched `date()` to `gmdate()`, removed direct PHP file stream operations, and updated `readme.txt` to English).

= 1.1.0 =
* Added CSV batch import and downloadable template.
* Added single-record delete button and bulk hide/show/delete actions.
* Updated admin supporter display rules for anonymous and logged-in users.
* Fixed UTF-8 BOM and CSV formula-injection escaping in CSV export.

= 1.0.3 =
* Improved Alipay F2F GBK/GB18030 decoding and `error_response` error reporting.
* Added HTTP status code and response snippet diagnostics for Alipay and YiFuT.

= 1.0.2 =
* Changed gateway failure HTTP status from 502 to 422 to prevent Cloudflare from replacing JSON error responses.

= 1.0.1 =
* Fixed `sl_safe_substr()` parameter signature bug.
* Bumped asset version for cache-busting and logged `order_gateway_failed` in the audit log.

= 1.0.0 =
* Initial release.
