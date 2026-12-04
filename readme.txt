=== PriceRules for WooCommerce ===
Contributors: pricerules
Tags: b2b, wholesale, customer pricing, contract prices, price list
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Shows logged-in B2B customers their own prices from the PriceRules API. Guests and every error keep WooCommerce's normal prices.

== Description ==

PriceRules keeps your customer-specific prices (contract prices, group discounts, volume breaks) in one place. This plugin asks PriceRules for the logged-in customer's price and shows it on the product page.

* Guests always see your normal WooCommerce prices.
* Nothing is written to your products: prices change only on screen, for that customer.
* If PriceRules is slow (over 2.5 seconds), down or returns anything unexpected, the normal price is shown and the problem is logged under WooCommerce → Status → Logs (source "pricerules").
* Pages showing a customer's own price are never page-cached.
* If another pricing plugin or a currency switcher is active, or the store currency is not your PriceRules workspace currency, no PriceRules prices are shown and an admin warning explains why.
* Test mode (on by default): only administrators see PriceRules prices.

This version prices product pages only. The cart and checkout still use WooCommerce prices, so keep test mode on until cart pricing ships.

= External service =

This plugin sends requests to the PriceRules API (https://pricerules.app/api/v1) when a logged-in customer views a product page. Each request contains your API key, the customer ID chosen in the settings (by default the WordPress user ID; the email address only if you choose it) and the product SKUs with quantities. Nothing is sent for guests. PriceRules terms: https://pricerules.app/terms. Privacy policy: https://pricerules.app/privacy

== Installation ==

1. Upload the plugin and activate it. WooCommerce must be active.
2. Go to WooCommerce → Settings → PriceRules.
3. Paste your API key, choose your workspace currency and how customers are identified.
4. Tick "Enable". Leave test mode on and check a product page as an administrator.

== Frequently Asked Questions ==

= Which customer ID is sent? =

By default the WordPress user ID. You can use a customer code stored in a user meta field instead, or the email address. Whatever you choose must match the customer codes in your PriceRules workspace. Customers PriceRules doesn't know keep their normal prices.

= What happens when the PriceRules API is down? =

Customers see your normal WooCommerce prices. After a failure, the plugin stops asking PriceRules for a short time (up to a minute, or 5 minutes after the key is rejected), so an outage doesn't slow your pages.

= Does it work with other pricing plugins? =

When it detects B2BKing, Wholesale Suite, WooCommerce Dynamic Pricing, YITH Dynamic Pricing, Discount Rules for WooCommerce or similar plugins, it applies no prices unless you enable "PriceRules wins".

== Changelog ==

= 0.1.0 =
* First version: settings, product page prices for logged-in customers, safety checks.
