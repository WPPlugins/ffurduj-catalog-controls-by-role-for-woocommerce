=== Ffurduj Catalog Controls by Role for WooCommerce ===
Contributors: ffurduj, freemius
Tags: product visibility, user role, hide products, role based, private store
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Product visibility by user role for WooCommerce. Hide products from guests or roles, redirect direct links, HPOS & Block ready, zero nag banners.

== Description ==

**Ffurduj Catalog Controls by Role for WooCommerce** lets you hide products from specific user roles (or guests) — or show products **only** to chosen roles such as wholesale customers, VIP members, or B2B accounts — without slowing down your catalog or cluttering your WordPress dashboard with promo banners.

= Why Ffurduj Catalog Controls? =

* **Zero admin nag banners:** No dashboard popups, upsell bars, or ads injected across unrelated WordPress screens.
* **Built for speed on large catalogs:** Stores rules in its own dedicated, indexed database table (`{prefix}crvw_rules`) and filters catalog queries using indexed SQL `NOT EXISTS` subqueries with versioned caching instead of slow `postmeta` scans or huge `post__not_in` arrays.
* **Modern WooCommerce ready:** Explicitly declares compatibility with High-Performance Order Storage (**HPOS**) and **Cart & Checkout Blocks**, and filters WooCommerce **REST API** and **Store API** product endpoints.
* **Built-in Rule Tester:** Enter any product ID and simulate any role (including Guests) right inside *WooCommerce → Role Visibility → Rule Tester* to verify whether it is hidden or visible and see which rule matched.
* **Safe by default:** Administrators and Shop Managers stay exempt unless you opt out, and uninstalling keeps your rules unless you explicitly enable *Delete data on uninstall*.

= Free Features =

* Hide individual products from selected user roles, all logged-in users, or guests (logged-out visitors).
* Show individual products **only** to selected user roles.
* Set an explicit *Always visible* override on any product.
* Direct URL handling when a restricted visitor opens a product link:
  * Return HTTP `404 Not Found`
  * Redirect to *My Account / Login* (and safely return to the product after login)
  * Redirect to the *Shop* page
  * Redirect to a custom internal URL on your site
* Automatically removes hidden products from Shop, category/tag archives, WordPress search, shortcodes, related products, upsells, cross-sells, REST API, and Store API (Product Collection blocks).
* Blocks direct `?add-to-cart=` URL bypasses and marks hidden products non-purchasable.
* Optional lightweight *Role Visibility* badge column in *Products → All Products*.
* Centralized *Active Rules* table with one-click removal.
* Built-in *Rule Tester* simulator.

= Pro Features (14-Day Free Trial, No Card Required) =

* **Category & Tag Visibility:** Hide or restrict entire product categories (with automatic child subcategory inheritance) and product tags, including direct archive URL protection.
* **Navigation Menu & Widget Filtering:** Automatically remove restricted products, categories, and tags from frontend navigation menus and category widgets.
* **Hide Prices & Add to Cart by Role:** Replace prices on simple and variable products with a custom message (and optional login link) while redacting raw price payloads from variation JSON and Store API responses.
* **Payment Gateways & Shipping Methods by Role:** Show or hide payment methods (such as Invoice / BACS) and shipping methods per role on both Classic and Block Checkout.
* **Bulk Rules & JSON Export/Import:** Apply rules to multiple products or categories at once and move configurations cleanly between staging and production sites.

== Installation ==

1. Ensure **WooCommerce** (8.0 or newer) is installed and active.
2. Upload the `ffurduj-catalog-controls-by-role-for-woocommerce` folder to `/wp-content/plugins/`, or install it directly via **Plugins → Add New**.
3. Activate the plugin through the **Plugins** screen.
4. Go to **WooCommerce → Role Visibility** to choose your default direct-URL behavior (404, login redirect, shop, or custom internal URL).
5. Edit any WooCommerce product, click the **Role Visibility** tab inside *Product Data*, pick a mode and roles, and save.

== Frequently Asked Questions ==

= Will I accidentally hide products from myself while editing the store? =

No. By default, **Administrators** and **Shop Managers** (users with the `manage_woocommerce` capability) are exempt from visibility rules. Use the **Rule Tester** tab or a private/incognito browser window to verify what guests see.

= Is it compatible with WooCommerce HPOS and Block themes? =

Yes. It declares full compatibility with `custom_order_tables` (HPOS) and `cart_checkout_blocks`, does not touch order post meta, and filters both `WP_Query` and the WooCommerce Store API `/wc/store/.../products` endpoint used by Product Collection blocks.

= Does it slow down stores with thousands of products? =

Rules live in a dedicated indexed SQL table (`{prefix}crvw_rules`) rather than unindexed post meta. If no visibility rules are saved yet, the plugin skips adding any SQL `WHERE` clause altogether.

= Which rule wins when both a product and a category have rules (Pro)? =

A direct rule set on an individual product always takes precedence over category and tag rules. This lets you hide an entire wholesale category while marking one sample product *Always visible*.

= What happens when I uninstall the plugin? =

By default, your rules and settings remain in the database so you do not lose work during reinstallations or troubleshooting. To remove the database table and options completely upon deletion, enable **Delete data on uninstall** in *WooCommerce → Role Visibility → General*.

== External services ==

This plugin optionally connects to the **Freemius** service ([https://freemius.com/](https://freemius.com/)) solely for opt-in diagnostic/usage feedback, security notices, licensing, automatic updates, and optional upgrades to the Pro version. No data is sent to Freemius unless you explicitly opt in on the activation screen or activate a Pro license/trial.

* Service provider: Freemius, Inc.
* Terms of Service: [https://freemius.com/terms/](https://freemius.com/terms/)
* Privacy Policy: [https://freemius.com/privacy/](https://freemius.com/privacy/)

== Screenshots ==

1. Clean Product Data tab with per-product role checkboxes and zero clutter.
2. General settings screen under WooCommerce → Role Visibility.
3. Built-in Rule Tester simulating Guest or role-based access with match reasons.
4. Active Rules overview table with one-click reset.

== Changelog ==

= 1.0.0 =
* Initial release.
* Indexed `{prefix}crvw_rules` database table with versioned caching and SQL `NOT EXISTS` query filtering.
* Per-product hide, show-only, and always-visible override rules supporting Guests, Logged-in users, and all custom WordPress roles.
* Direct URL handling (404, login redirect with safe return, shop redirect, custom internal URL).
* Direct add-to-cart blocking, REST API, and WooCommerce Store API product filtering.
* WooCommerce HPOS and Cart & Checkout Blocks compatibility declaration.
* Active Rules summary table, optional Products column badge, and built-in Rule Tester.

== Upgrade Notice ==

= 1.0.0 =
Initial public release.
