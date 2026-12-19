=== PriceRules for WooCommerce ===
Contributors: pricerules
Tags: b2b, wholesale, customer pricing, contract prices, price list
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.2.1
License: MIT
License URI: https://opensource.org/licenses/MIT

Logged-in B2B customers see their own PriceRules prices. Guests keep normal prices; if PriceRules can't answer, checkout is blocked by default.

== Description ==

PriceRules keeps your customer-specific prices (contract prices, group discounts, volume breaks) in one place. This plugin asks PriceRules for the logged-in customer's price and uses it on the product page, on shop and category pages, in the cart and at checkout.

* Guests always see your normal WooCommerce prices.
* Nothing is written to your products: prices change only on screen, for that customer.
* On product pages, listings and in the cart, if PriceRules is slow (over 2.5 seconds), down or returns anything unexpected, the normal WooCommerce price is shown and the problem is logged under WooCommerce → Status → Logs (source "pricerules"). Checkout is different: see below.
* Shop, category, tag and search pages, the [products] shortcode, product blocks, related products, upsells and cross-sells show the customer's prices too, priced in one request per listing. At most 48 products per page are priced (a setting); variable products keep their normal price or range there (they get the customer's prices on their product page). A setting switches listings off to save PriceRules resolutions.
* Pages for a logged-in customer who could get PriceRules prices are marked not to be cached (DONOTCACHEPAGE and no-cache headers), before any output. A page priced before output also carries an "X-PriceRules: applied" header (no customer data). Read "Page caching" below before going live.
* If another pricing plugin is active, no PriceRules prices are shown unless you tick "PriceRules wins". If a currency switcher is active, or the store currency is not your PriceRules workspace currency, no PriceRules prices are shown (nothing overrides this). An admin warning explains why.
* Test mode (on by default): only administrators see PriceRules prices. A notice at the top of the settings tab says when it is on.

* When an order is placed, prices are confirmed with PriceRules once more. If a price changed, the order stops and the customer sees the new price. If PriceRules can't answer, the order is blocked by default; a setting can use WooCommerce prices instead.
* An active WooCommerce sale price lower than the PriceRules price is kept.
* Order lines record the PriceRules price, WooCommerce's price, the reason and the time, visible to admins only. The order screen shows a readable reason ("Contract price", "Customer group price", "Business price") next to the stored code.
* "Test connection" on the settings tab checks the key you typed (without saving it), or the saved key, and the store currency in one request.
* Admin warnings when the store's number of decimals or separators make prices look wrong (for example EUR with 3 decimals shows 16.65 as "16,650", or with "," as decimal and "." as thousand separator, typing 9.90 in a product price saves 990), and when PriceRules base prices differ from WooCommerce regular prices.
* Diagnostics: the last 100 API calls (time, status, duration, line count; no keys or customer data) and how many customers had no customer code.
* Find the settings from the Plugins page ("Settings") or WooCommerce → PriceRules.

= Page caching =

PriceRules prices are for logged-in customers. If you use a page-cache plugin or a CDN full-page cache, do not cache pages for logged-in users, or customers could see each other's prices.

* Tested: WP Super Cache.
* Not tested: CDN full-page caches and other cache plugins.

CDN full-page caches: if your CDN caches full pages (for example a Cloudflare "Cache Everything" rule), set it to bypass the cache when the WordPress logged-in cookie (wordpress_logged_in_) is present. Edge caches can ignore the no-cache headers this plugin sends. This setup has not been tested with PriceRules.

Before going live, test on a staging site with two customer accounts and a guest window: load a product page as customer A, then the same URL as customer B and as a guest. Each should see only their own price, and the guest the normal price.

== External services ==

This plugin connects to the PriceRules API (https://pricerules.app/api/v1), run by PriceRules, to get the prices you set up in your PriceRules workspace for each logged-in customer. The plugin has no prices of its own: without the service it changes nothing.

When it sends data:

* When a logged-in customer views a product page, a page listing products (shop, category, tag, attribute and search pages, the [products] shortcode and other product shortcodes, product blocks such as Product Collection, related products, upsells, cross-sells) or the cart, unless the price is already cached (300 seconds by default). The cart is priced whenever WooCommerce works out its totals: on the cart and checkout pages and when products are added.
* When a logged-in customer places an order, to confirm the prices once more (this request is never answered from the cache).
* When an administrator clicks "Test connection" on the settings tab.

Nothing is sent for guests, while the plugin is switched off, when no API key is saved, or while a safety check stops PriceRules prices (another pricing plugin, unless "PriceRules wins" is ticked; a currency mismatch or a currency switcher). Nothing is sent for a customer with no customer ID, or for products without a SKU. Nothing is sent on activation or in the background. While test mode is on, only administrators' views send requests.

What each request contains:

* Your PriceRules API key, in the Authorization header.
* The customer ID chosen in the settings: the WordPress user ID (default), a customer code from a user meta field, or the customer's email address if you choose that option. A developer can change it with the pricerules_wc_customer_id filter.
* The SKU and quantity of each product being priced (up to 500 per request), and the pricing mode ("business").
* The plugin's name and version, in the User-Agent header ("pricerules-woocommerce/" and the version number). Like any web request, it also reveals your server's IP address.

"Test connection" sends the API key typed in the field (or the saved key if the field is empty) and one made-up SKU (pricerules-connection-test), with no customer ID.

The plugin does not send customer names, addresses, order totals or payment details. The products.csv and customers.csv export files are downloaded to your computer; the plugin never sends them to PriceRules.

PriceRules Terms of Service: https://pricerules.app/terms
PriceRules Privacy Policy: https://pricerules.app/privacy

== Installation ==

1. In WordPress, go to Plugins → Add New Plugin, search for "PriceRules for WooCommerce", click Install Now, then Activate. WooCommerce must be active.
2. On WooCommerce → Settings → PriceRules, under Export for PriceRules, download products.csv and customers.csv and import them in PriceRules (products first), then create your pricing rules.
3. Paste your API key, click "Test connection", choose your workspace currency and what is sent as the customer ID, and save.
4. Tick "Enable". Leave test mode on and check a product page, a shop page and the cart as an administrator whose customer ID exists in PriceRules.
5. Turn test mode off and save. Customers now see their prices.

To install from a ZIP file instead (for example a GitHub release), replace step 1: go to Plugins → Add New Plugin → Upload Plugin, choose pricerules-for-woocommerce-0.2.1.zip, click Install Now, then Activate.

= Upgrading from 0.1.0 =

Version 0.1.0 was installed from GitHub in a folder named pricerules-woocommerce. Deactivate it, delete that folder with a file manager or FTP (not from the Plugins screen: deleting 0.1.0 there also deletes its settings), then install this version. Your settings carry over.

== Frequently Asked Questions ==

= Which customer ID is sent? =

By default the WordPress user ID. You can use a customer code stored in a user meta field instead, or the email address. Whatever you choose must match the customer codes in your PriceRules workspace. Customers PriceRules doesn't know keep their normal prices.

= What happens when the PriceRules API is down? =

On product pages, listings and in the cart, customers see your normal WooCommerce prices. At checkout, the order is blocked by default, with a notice asking the customer to try again, because prices can't be confirmed; the setting "If PriceRules is unavailable at checkout" can use WooCommerce prices instead. After a failure, the plugin stops asking PriceRules for a short time (as long as PriceRules' Retry-After header asks, usually 10 to 15 seconds and at most a minute, or 30 seconds when there is none; 5 minutes after the key is rejected, 15 minutes after the monthly limit), so an outage doesn't slow your pages.

= How do I check my API key? =

Click "Test connection" under the API key on WooCommerce → Settings → PriceRules. It tests the key typed in the field, without saving it, or the saved key if the field is empty; the result says which. If a typed key works, click Save changes to keep it. The test counts as one price resolution.

= Customers don't see their prices. Why? =

Check that test mode is off (while it is on, only administrators see PriceRules prices), that "Test connection" says connected, that the customer ID sent matches a customer code in PriceRules (Diagnostics counts customers without one or unknown to PriceRules), that the store currency is the workspace currency with no currency switcher, that no other pricing plugin is active (or "PriceRules wins" is ticked), and that the plugin isn't pausing after errors (see WooCommerce → Status → Logs, source "pricerules"). Products without a SKU or without a rule keep their normal price.

= How many resolutions does it use? =

One per product line priced. The Free plan allows 250 products, 25 customers and 2,000 resolutions a month. Every product on a listing counts: a shop page of 24 simple products costs up to 24 resolutions per customer view, unless cached (300 seconds by default). Lower "Products priced per page" or turn off prices on shop and category pages to use fewer.

= Does it work with page caching? =

Pages for a logged-in customer who could get PriceRules prices are marked not to be cached (DONOTCACHEPAGE and no-cache headers) before any output. A page priced before output also carries an "X-PriceRules: applied" header; a listing priced further down a page (a shortcode, a block, related products) shows PriceRules prices but can't add that header. Do not cache pages for logged-in users in your cache plugin or CDN. Only WP Super Cache was tested; CDN full-page caches and other cache plugins were not. Before going live, test on a staging site with two customer accounts and a guest, as described under "Page caching" above.

= Does it work with other pricing plugins? =

When it detects B2BKing, Wholesale Suite, WooCommerce Dynamic Pricing, YITH Dynamic Pricing, Discount Rules for WooCommerce or similar plugins, it applies no prices unless you enable "PriceRules wins".

= How do I get my products and customers into PriceRules? =

On WooCommerce → Settings → PriceRules, under Export for PriceRules, click "Check what will be exported", then download products.csv and customers.csv. Upload them on the PriceRules Import page, products first, then customers, before any pricing rules. Rows that would make PriceRules reject a file are left out and listed in a skipped-rows report.

== Changelog ==

= 0.2.1 =
* Fixes from the WordPress.org plugin review.
* Export: SKUs and customer codes starting with "-" get one space in front in products.csv and customers.csv, like names, so a spreadsheet doesn't read them as a formula. PriceRules' import removes the space, so the imported value is unchanged.
* Page caching: the plugin no longer holds the page in an output buffer. Pages for a logged-in customer who could get PriceRules prices are marked not to be cached before any output. A listing priced further down a page (shortcodes, blocks, related products, upsells, cross-sells) no longer adds the "X-PriceRules: applied" header.
* readme: the description, FAQ and page-caching advice now say that checkout is blocked by default when PriceRules can't answer, and that "PriceRules wins" overrides the other-pricing-plugin check.

= 0.2.0 =
* The plugin folder, main file and text domain are now pricerules-for-woocommerce, ready for WordPress.org. Settings, order data and hooks keep their names, so nothing is lost.
* Deleting the plugin keeps all data while another copy of it is still installed.
* The settings tab's scripts are now a file loaded only on that tab.
* An API key with characters "Test connection" would refuse is no longer saved; the settings screen says why and keeps the previous key.
* Works on WordPress 6.4 (a PHP 8.1 function WordPress only provides from 6.5 is no longer used).
* Suggested text for your privacy policy, under Settings → Privacy → Policy Guide.
* readme: an External services section listing exactly what is sent to PriceRules, and when.

= 0.1.0 =
* First release.
* Customer prices from PriceRules on product pages, shop and category pages, shortcodes, product blocks, related products, upsells and cross-sells, in the cart and at checkout, for logged-in customers.
* Prices confirmed again when an order is placed; order lines record the PriceRules price and reason.
* Safety checks: guests, test mode, other pricing plugins (unless "PriceRules wins" is ticked), currency mismatches and switchers keep WooCommerce prices. API errors and timeouts keep them on product pages, listings and in the cart; at checkout the order is blocked by default (a setting can use WooCommerce prices).
* Test connection, diagnostics, number format and base price warnings.
* Export of products.csv and customers.csv for the PriceRules import.
* Deleting the plugin removes its options, transients and logs.

== Upgrade Notice ==

= 0.2.1 =
Fixes from the WordPress.org review: safer CSV export of SKUs and customer codes starting with "-", and no output buffer for page-cache headers. No settings change.

= 0.2.0 =
The plugin folder and slug changed to pricerules-for-woocommerce. If you installed 0.1.0 from GitHub, deactivate it, delete the old folder by file manager or FTP (not from the Plugins screen), then install this version. Your settings carry over.
