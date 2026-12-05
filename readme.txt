=== PriceRules for WooCommerce ===
Contributors: pricerules
Tags: b2b, wholesale, customer pricing, contract prices, price list
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Shows logged-in B2B customers their own prices from the PriceRules API. Guests and every error keep WooCommerce's normal prices.

== Description ==

PriceRules keeps your customer-specific prices (contract prices, group discounts, volume breaks) in one place. This plugin asks PriceRules for the logged-in customer's price and uses it on the product page, on shop and category pages, in the cart and at checkout.

* Guests always see your normal WooCommerce prices.
* Nothing is written to your products: prices change only on screen, for that customer.
* On product pages and in the cart, if PriceRules is slow (over 2.5 seconds), down or returns anything unexpected, the normal price is shown and the problem is logged under WooCommerce → Status → Logs (source "pricerules").
* Shop, category, tag and search pages, the [products] shortcode, product blocks, related products, upsells and cross-sells show the customer's prices too, priced in one request per listing. At most 48 products per page are priced (a setting); variable products keep their normal price or range there (they get the customer's prices on their product page). A setting switches listings off to save PriceRules resolutions.
* Pages showing a customer's own price are never page-cached, and carry an "X-PriceRules: applied" header (no customer data).
* If another pricing plugin or a currency switcher is active, or the store currency is not your PriceRules workspace currency, no PriceRules prices are shown and an admin warning explains why.
* Test mode (on by default): only administrators see PriceRules prices. A notice at the top of the settings tab says when it is on.

* When an order is placed, prices are confirmed with PriceRules once more. If a price changed, the order stops and the customer sees the new price. If PriceRules can't answer, the order is blocked by default; a setting can use WooCommerce prices instead.
* An active WooCommerce sale price lower than the PriceRules price is kept.
* Order lines record the PriceRules price, WooCommerce's price, the reason and the time, visible to admins only. The order screen shows a readable reason ("Contract price", "Customer group price", "Business price") next to the stored code.
* "Test connection" on the settings tab checks the key you typed (without saving it), or the saved key, and the store currency in one request.
* Admin warnings when the store's number of decimals or separators make prices look wrong (for example EUR with 3 decimals shows 16.65 as "16,650", or with "," as decimal and "." as thousand separator, typing 9.90 in a product price saves 990), and when PriceRules base prices differ from WooCommerce regular prices.
* Diagnostics: the last 100 API calls (time, status, duration, line count; no keys or customer data) and how many customers had no customer code.
* Find the settings from the Plugins page ("Settings") or WooCommerce → PriceRules.

= External service =

This plugin sends requests to the PriceRules API (https://pricerules.app/api/v1) when a logged-in customer views a product page, a page listing products (shop, category, search, related products, …) or the cart, or places an order. Each request contains your API key, the customer ID chosen in the settings (by default the WordPress user ID; the email address only if you choose it) and the product SKUs with quantities. Nothing is sent for guests. "Test connection" sends one request with your API key and a made-up SKU, without any customer ID. PriceRules terms: https://pricerules.app/terms. Privacy policy: https://pricerules.app/privacy

== Installation ==

1. Upload the plugin zip (Plugins → Add New Plugin → Upload Plugin) and activate it. WooCommerce must be active.
2. On WooCommerce → Settings → PriceRules, under Export for PriceRules, download products.csv and customers.csv and import them in PriceRules (products first), then create your pricing rules.
3. Paste your API key, click "Test connection", choose your workspace currency and what is sent as the customer ID, and save.
4. Tick "Enable". Leave test mode on and check a product page, a shop page and the cart as an administrator whose customer ID exists in PriceRules.
5. Turn test mode off and save. Customers now see their prices.

== Frequently Asked Questions ==

= Which customer ID is sent? =

By default the WordPress user ID. You can use a customer code stored in a user meta field instead, or the email address. Whatever you choose must match the customer codes in your PriceRules workspace. Customers PriceRules doesn't know keep their normal prices.

= What happens when the PriceRules API is down? =

Customers see your normal WooCommerce prices. After a failure, the plugin stops asking PriceRules for a short time (30 seconds, up to a minute when PriceRules asks for it, 5 minutes after the key is rejected, 15 minutes after the monthly limit), so an outage doesn't slow your pages.

= How do I check my API key? =

Click "Test connection" under the API key on WooCommerce → Settings → PriceRules. It tests the key typed in the field, without saving it, or the saved key if the field is empty; the result says which. If a typed key works, click Save changes to keep it. The test counts as one price resolution.

= Customers don't see their prices. Why? =

Check that test mode is off (while it is on, only administrators see PriceRules prices), that "Test connection" says connected, that the customer ID sent matches a customer code in PriceRules (Diagnostics counts customers without one or unknown to PriceRules), that the store currency is the workspace currency with no currency switcher, that no other pricing plugin is active, and that the plugin isn't pausing after errors (see WooCommerce → Status → Logs, source "pricerules"). Products without a SKU or without a rule keep their normal price.

= How many resolutions does it use? =

One per product line priced. The Free plan allows 250 products, 25 customers and 2,000 resolutions a month. Every product on a listing counts: a shop page of 24 simple products costs up to 24 resolutions per customer view, unless cached (300 seconds by default). Lower "Products priced per page" or turn off prices on shop and category pages to use fewer.

= Does it work with page caching? =

Pages showing a customer's price are marked not to be cached (DONOTCACHEPAGE and no-cache headers) and carry an "X-PriceRules: applied" header. If your cache or CDN serves cached pages to logged-in users anyway, exclude logged-in users.

= Does it work with other pricing plugins? =

When it detects B2BKing, Wholesale Suite, WooCommerce Dynamic Pricing, YITH Dynamic Pricing, Discount Rules for WooCommerce or similar plugins, it applies no prices unless you enable "PriceRules wins".

= How do I get my products and customers into PriceRules? =

On WooCommerce → Settings → PriceRules, under Export for PriceRules, click "Check what will be exported", then download products.csv and customers.csv. Upload them on the PriceRules Import page, products first, then customers, before any pricing rules. Rows that would make PriceRules reject a file are left out and listed in a skipped-rows report.

== Changelog ==

= 0.1.0 =
* First release.
* Customer prices from PriceRules on product pages, shop and category pages, shortcodes, product blocks, related products, upsells and cross-sells, in the cart and at checkout, for logged-in customers.
* Prices confirmed again when an order is placed; order lines record the PriceRules price and reason.
* Safety checks: guests, test mode, other pricing plugins, currency mismatches and switchers, API errors and timeouts keep WooCommerce prices.
* Test connection, diagnostics, number format and base price warnings.
* Export of products.csv and customers.csv for the PriceRules import.
* Deleting the plugin removes its options, transients and logs.
