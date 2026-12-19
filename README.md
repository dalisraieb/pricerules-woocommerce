# PriceRules for WooCommerce

Available on WordPress.org: https://wordpress.org/plugins/pricerules-for-woocommerce/

Open-source (MIT) WordPress plugin that shows logged-in B2B customers their own prices from the
[PriceRules](https://pricerules.app) API.

![The same product priced for a customer, an admin, a 10-unit order and a guest](assets/demo.gif)

**Version 0.2.1.** Version 0.2.0 was hand-tested on 5 December 2026 on WooCommerce 11.3,
WordPress 7.1 and PHP 8.2: the product page, shop listings, the cart (quantity break and coupon), the block checkout with
cash on delivery (order recorded with the PriceRules price, store price and reason), the settings
tab with "Test connection", and the export check. 0.2.1 (fixes from the WordPress.org review:
page-cache headers without an output buffer, CSV protection of SKUs and customer codes starting
with `-`) was re-tested by hand on 6 December 2026 on the same versions, as an admin, a customer
and a guest: the product page, shop listing and cart totals (customer 7.92, admin 8.91, guest
unchanged at 9.90; 11 units in the cart at the quantity-break price of 6.93 each, checked through
the WooCommerce Store API); the `no-cache` and `X-PriceRules: applied` headers on priced pages for
a logged-in customer, and neither for a guest; the CSV export of a product with SKU `-10-BLUE`,
written as `" -10-BLUE"` (one leading space); and no PHP notices. Not re-tested on 0.2.1: placing an
order on the block checkout, coupons, variable products, the settings tab and "Test connection",
WP Super Cache, and the classic checkout. 0.2.1 does not change the checkout, coupon or settings code.

- Requires WordPress 6.4+, PHP 8.1+, WooCommerce 8.2+.
- Other WooCommerce versions, multisite and CDN page caches are untested.
- **Not tested:** the classic (shortcode) checkout, card payment gateways, tag and search pages,
  and shortcodes, product blocks, related products, upsells and cross-sells. Variable products on
  listings show the store's price range.

- [Page caching](#page-caching)
- [Quick start](#quick-start)
- [What is priced where](#what-is-priced-where)
- [Plans and resolutions](#plans-and-resolutions)
- [Troubleshooting](#troubleshooting)
- [Caching](#caching)
- [Known limits](#known-limits)

## Page caching

PriceRules prices are for logged-in customers. Every page for a logged-in customer who could get
PriceRules prices is marked as not cacheable (`DONOTCACHEPAGE` and no-cache headers) before any
output, whether or not a price ends up applied. A page where a price was applied before output
started also gets an `X-PriceRules: applied` header.

If you use a page-cache plugin or a CDN full-page cache, do not cache pages for logged-in users.
Before going live, test on a staging site with two customer accounts and a guest window: load a
product page as customer A, then the same URL as customer B and as a guest. Each should see only
their own price, and the guest the normal price.

- **Tested:** WP Super Cache.
- **Not tested:** CDN full-page caches and other cache plugins.

CDN full-page caches: if your CDN caches full pages (for example a Cloudflare "Cache Everything"
rule), set it to bypass the cache when the WordPress logged-in cookie (wordpress_logged_in_) is
present. Edge caches can ignore the no-cache headers this plugin sends. This setup has not been
tested with PriceRules.

More detail in [Caching](#caching).

## Quick start

1. **Install.** WooCommerce must be active. Either route works:
   - **From WordPress.org.** In WordPress, go to Plugins → Add New Plugin, search for
     "PriceRules for WooCommerce", install and activate it. Or download the zip from
     https://wordpress.org/plugins/pricerules-for-woocommerce/ and upload it as below. A new
     plugin can take a day or two to show up in the in-dashboard search.
   - **From GitHub.** Download `pricerules-for-woocommerce-0.2.1.zip` from the
     [0.2.1 release](https://github.com/dalisraieb/pricerules-woocommerce/releases/tag/v0.2.1).
     In WordPress, go to Plugins → Add New Plugin → Upload Plugin, upload
     `pricerules-for-woocommerce-0.2.1.zip` and activate it.
2. **Send your catalogue to PriceRules.** On WooCommerce → Settings → PriceRules, under *Export
   for PriceRules*, click *Check what will be exported*, then download `products.csv` and
   `customers.csv`. On the PriceRules Import page, upload products first, then customers. Create
   or import your pricing rules after that (see
   [Getting your catalogue into PriceRules](#getting-your-catalogue-into-pricerules)).
3. **Connect.** On the same tab, paste your API key, click *Test connection*, choose the
   workspace currency and what is sent as the customer ID (WordPress user ID, a customer code
   from a user meta field, or the email address). It must match the customer codes in PriceRules.
   Click *Save changes*.
4. **Check in test mode.** Tick *Enable* and leave *Test mode* on (a notice at the top of the tab
   says it is on): only administrators see PriceRules prices. Logged in as an administrator whose
   customer ID exists in PriceRules, open a product page, a shop page and the cart. A product
   page or shop page priced before output sends the `X-PriceRules: applied` header.
5. **Go live.** Untick *Test mode* and save. Log in as a customer and check their prices. Guests
   keep your normal prices.

## What is priced where

Only for logged-in customers, and only for products with a SKU. Guests always get WooCommerce's
prices.

| Where | PriceRules price | Status | Notes |
| --- | --- | --- | --- |
| Product page | Yes, quantity 1 | hand-tested (0.2.1) | Simple products and each variation of a variable product, in one request. |
| Cart | Yes, at the line's quantity | hand-tested (0.2.1) | One request for the whole cart. With volume breaks the cart can be lower than the product page. |
| Block checkout | Yes, confirmed again | hand-tested (0.2.0) | Prices are asked for once more when the order is placed. A changed price stops the order with a notice; if PriceRules can't answer, the order is blocked by default (a setting can use WooCommerce prices). |
| Classic (shortcode) checkout | Yes, confirmed again | not hand-tested | Same as the block checkout. |
| Shop and category pages | Yes, simple products, quantity 1 | hand-tested (0.2.1) | One request per listing, at most 48 products per page view (setting). Variable and grouped products keep the store's price or range (see [Listings](#listings)). |
| Tag and search pages, `[products]` and other product shortcodes, product blocks, related products, upsells, cross-sells | Yes, simple products, quantity 1 | not hand-tested | Same as shop and category pages. |
| Orders | Recorded | hand-tested (0.2.0) | Each priced line stores the PriceRules price, WooCommerce's price, the reason and the time (admins only). |
| Export (`products.csv`, `customers.csv`) | No | 0.2.1: export of a "-" SKU checked; full round trip with 0.1.0; variable-product export not tested | Read-only and no API call: `base_price` is the WooCommerce regular price. |
| Price sorting, price filter, older All Products block, AJAX product lists | No | – | See [Known limits](#known-limits). |

## Plans and resolutions

PriceRules counts **resolutions**: one product line priced, at any quantity. The **Free plan**
allows **250 products, 25 customers and 2,000 resolutions a month** (and 20 requests a minute).

- **Every product on a listing counts.** A shop page showing 24 simple products costs up to 24
  resolutions when a customer opens it, and so do category pages, search results, related
  products, upsells and cross-sells. A product page costs one per product or variation, the
  cart one per line, and placing an order one per line again.
- **The cache saves resolutions.** Prices are cached per customer, product and quantity (300 s by
  default, up to 3600 s), so a customer reloading a page within that time costs nothing.
- **To use fewer:** lower *Products priced per page*, raise *Cache lifetime*, or untick *Show
  PriceRules prices on shop and category pages* (product pages, cart and checkout keep PriceRules
  prices).
- *Test connection* costs one resolution.
- When the monthly limit is reached, customers see your normal prices and the plugin asks again
  every 15 minutes. *Test connection* says when the limit is reached.

## Troubleshooting

**No PriceRules prices showing.** Check, in this order:

1. **Test mode.** While it is on, only administrators see PriceRules prices. A notice at the top
   of the settings tab says so.
2. **Enable and API key.** *Enable* must be ticked and *Test connection* must say connected. A
   rejected key (401) shows an admin warning.
3. **Customer ID mapping.** What the plugin sends as the customer ID must exist as a customer code
   in PriceRules. *Diagnostics* (below the settings) counts customers with no customer code and
   customer codes PriceRules didn't know. `customers.csv` shows exactly the code sent for each
   user.
4. **Currency.** The store currency, and the currency shown to the shopper, must be the workspace
   currency set in the plugin, and no currency switcher may be active. An admin warning names
   the problem.
5. **A conflicting plugin.** Another pricing plugin (B2BKing, Wholesale Suite, Dynamic Pricing,
   …) stops PriceRules prices, with an admin warning naming it. *PriceRules wins* overrides this.
6. **The plugin pausing after errors.** After a timeout, a connection error or a 5xx answer,
   the plugin stops asking PriceRules for as long as the answer's `Retry-After` header says (at
   most 60 s; PriceRules sends 10–15 s with a 503 while its pricing engine is unavailable), or
   30 seconds when there is no `Retry-After` (a timeout, a connection error or another 5xx);
   5 minutes after a rejected key and 15 minutes after the monthly limit. Normal
   prices show meanwhile. *Test connection* with the saved key ends the pause. The call log
   (*Diagnostics*) and WooCommerce → Status → Logs (source `pricerules`) show what happened.
7. **The product.** Products without a SKU, or with a SKU PriceRules doesn't know or no rule for
   the customer, keep their normal price. On listings, variable and grouped products keep the
   store's price.
8. **A page cache.** See [Caching](#caching).

**9.90 saved as 990.** With "," as decimal separator and "." as thousand separator, typing 9.90 in
a product price saves 990. Type 9,90. The settings tab warns about this setting.

**Prices look wrong (16.65 shown as "16,650").** The store shows more decimals than the currency
has. Check *Number of decimals* under WooCommerce → Settings → General; the settings tab warns
about it.

## Caching

- **Page caches.** Every page for a logged-in customer who could get PriceRules prices sets
  `DONOTCACHEPAGE` and sends no-cache headers, before any output.
  Tested with WP Super Cache; other cache plugins, hosting caches and CDN full-page caches are not
  tested (see [Page caching](#page-caching)). If a cache or CDN in front of
  WordPress serves cached pages to logged-in users regardless of headers, exclude logged-in users
  (the `wordpress_logged_in_*` cookie) or customers would see each other's prices.
- **Check a page:** `X-PriceRules: applied` is sent when a PriceRules price was applied before
  output started (no customer data in it): product pages, shop, category, tag and search pages,
  and the cart and checkout when WooCommerce totals the cart before output.
- **Listings found late** (shortcodes, product blocks, related products, upsells, cross-sells)
  are priced after output has started, so they can't add the `X-PriceRules` header: a page
  priced only there has no header, although it shows PriceRules prices. The page is still not
  cached: the no-cache headers were sent before output. The plugin uses no output buffer.
- **The plugin's own cache** holds prices per customer, product and quantity, as transients (an
  object cache such as Redis is used when present). A changed rule shows after at most the cache
  lifetime (300 s by default).
- **Guests** are never priced, so guest pages can be cached as before.

## What it does

- On a single product page, for a logged-in customer, it asks PriceRules for the price of the
  product and its variations (one request, quantity 1) and shows it through WooCommerce's price
  filters.
- On shop, category, tag and search pages, the `[products]` shortcode, product blocks (Product
  Collection, Product Price, as in Twenty Twenty-Five) and related products, upsells and
  cross-sells, it asks PriceRules for the listed products in one request per listing, before they
  render, at quantity 1 (see [Listings](#listings)).
- In the cart, it asks PriceRules for every line in one request, at the line's quantity, and uses
  that price for the line. Lines without a SKU keep WooCommerce's price.
- When an order is placed, it asks once more. If a price differs from what the customer saw, the
  order stops with a notice; it is never charged silently. If PriceRules can't answer then, the
  order is blocked by default (a setting can use WooCommerce prices instead).
- An active WooCommerce sale price lower than the PriceRules price wins (and is logged).
- Each order line priced by PriceRules records the PriceRules price, WooCommerce's price, the
  reason and the time, visible to admins on the order screen only.
- **Never writes product data.** Prices only change in memory, for that request. A test scans
  `src/` for product writes (the only write allowed is order line item meta).
- **Guests always see normal prices.** No request is made for them.
- **Product pages and the cart fail open.** A timeout (2.5 s total, no retries), a connection error, any non-200, an
  unexpected body, an unknown customer or a product without a rule keeps WooCommerce's price,
  and the problem is logged (WooCommerce → Status → Logs, source `pricerules`). After a failure
  the plugin stops calling for the `Retry-After` duration (at most 60 s; 30 s without one)
  instead of waiting and retrying inside the page request.
- **Caches per customer + product + quantity** (transients, 30–3600 s, default 300). Building a
  cache key without a customer throws.
- **Pages that can show a PriceRules price are never page-cached:** for every logged-in customer
  who could be priced, `DONOTCACHEPAGE` and `nocache_headers()` are set on `template_redirect`,
  before any output (see [Listings](#listings)). WooCommerce's variation price cache gets a per-customer key.
- **`X-PriceRules: applied`** response header when a PriceRules price was applied before output
  started (product page, main shop/category/tag/search listing, cart and checkout when totalled
  before output, Store API). It carries no customer data and is absent for guests and whenever
  nothing was applied, so it shows (browser dev tools, `curl -I` with a session cookie, CDN logs)
  whether a page was priced. It is also absent on a page priced only by a listing found while the
  page renders (shortcodes, blocks, related products, upsells, cross-sells).
- **Safety checks.** It applies no prices when:
  - another pricing plugin is active (B2BKing, Wholesale Suite, WooCommerce Dynamic Pricing, YITH
    Dynamic Pricing, Discount Rules for WooCommerce, Advanced Dynamic Pricing, WholesaleX and
    others). "PriceRules wins" overrides this;
  - the store currency, or the currency shown to the shopper, is not the workspace currency set in
    the plugin, or a currency switcher is active (WOOCS, CURCY, Aelia, Price Based on Country,
    WPML multi-currency, WooPayments multi-currency, …). Nothing overrides this.

  Admins see a warning naming the cause.

## Listings

Shop, category, tag, attribute and product search pages, the `[products]` shortcode (and
`[product_category]`, `[sale_products]`, …), product blocks and the related products, upsells and
cross-sells sections show the customer's PriceRules prices, the same as the product page, cart and
checkout.

- **One request per listing.** The products about to be shown are collected first and priced in
  one `POST /pricing/resolve` (at most 500 SKUs, 2.5 s, no retries), through the same
  per-customer cache: a repeat view within the cache lifetime costs nothing. The prices are then
  shown through `woocommerce_product_get_price`; nothing is written.
- **Quota protection.** At most **48 products per page view** are priced ("Products priced per
  page", 1–500); the rest of the page shows store prices. Each product priced is one resolution,
  unless cached. "Show PriceRules prices on shop and category pages" (on by default) switches
  listings off entirely; product pages, cart and checkout keep PriceRules prices.
- **Variable and grouped products keep the store's price or range on listings.** Pricing a
  variable product's range means pricing every variation (a 30-variation product would cost 30
  resolutions per view). They get PriceRules prices on their product page, in the cart and at
  checkout. Products without a SKU keep the store price everywhere.
- **Same checks as product pages:** guests, plugin off, test mode (administrators only), another
  pricing plugin, a currency mismatch or switcher, an API error or timeout all keep WooCommerce's
  prices. An active sale price lower than the PriceRules price is kept.
- **Caching.** For a logged-in customer who could be priced, `DONOTCACHEPAGE` and no-cache
  headers are set on `template_redirect` (priority 30), before any output, whether or not a
  listing is priced. `X-PriceRules: applied` is sent when the main query's listing is priced
  there. A listing found while the page renders (a shortcode, a block, related products, upsells,
  cross-sells) is priced after output has started: its prices show, but `X-PriceRules: applied`
  can no longer be sent. No output buffer is used.
- **Diagnostics.** Each listing call appears in the call log as "Listing prices" with its line
  count, duration and result (no SKUs or prices).

Where the products of a listing are found:

| Listing | Hook |
| --- | --- |
| Shop, category, tag, attribute, product search (main query) | `template_redirect` (priority 30), from the main query's posts, before any output. A block theme's Product Collection block set to "inherit" shows the same products, already priced. |
| Product Collection block (not inherit) and other blocks or widgets running a product `WP_Query` | `the_posts`, after `template_redirect` only |
| `[products]` and the other product shortcodes (they query IDs only, so `the_posts` doesn't run) | `woocommerce_shortcode_products_query_results` |
| Related products, upsells, cross-sells (not `WP_Query`) | `woocommerce_before_template_part`, with the products the template is about to show |

The Product Price block calls `get_price_html()`, which reads the filtered price. Nothing is
priced before `template_redirect`, so the admin, REST (including the Store API's product
endpoints used by the older All Products block) and AJAX requests keep store prices.

## Admin tools

- **Where to find it:** a "Settings" link under the plugin's name on the Plugins page, and
  WooCommerce → PriceRules in the menu. Both open WooCommerce → Settings → PriceRules. There is no
  top-level menu item. The settings tab links to [pricerules.app](https://pricerules.app) to
  manage rules.
- **Test connection** (next to the API key): tests the key typed in the API key field, or the
  saved key when the field is empty, without saving anything. One `POST /pricing/resolve`,
  anonymous, for one made-up SKU (it counts as one resolution). The answer starts with "Tested the
  key you typed (not saved yet)." or "Tested the saved key." and is one of: connected (with the
  resolutions left this period), key rejected (401), PriceRules unreachable (timeout, connection
  error, 5xx), key valid but rate or monthly limit reached (429), or key valid but the store
  currency doesn't match the workspace currency (or no workspace currency is set). A typed key
  that works ends with a reminder to click Save changes.
  - The typed key is sent only in the nonce-protected AJAX request (`manage_woocommerce`
    required), used for that one call and dropped: it is never saved, logged, put in the
    diagnostics or printed back. Testing it changes nothing stored for the saved key (no "key
    rejected" notice, the pause after errors is kept).
  - A test of the saved key also ends any pause after an earlier error, and a 401 shows the "key
    rejected" notice.
  - The key is never part of the answer.
- **Order screen:** the `_pricerules_reason` line meta shows a readable label ("Contract price",
  "Customer group price", "Business price") next to the stored code, e.g.
  `Contract price MOST_SPECIFIC_RULE (Acme contract)`. The stored value is unchanged.
- **Number format warning:** when the store shows more decimals than the workspace currency has
  (ISO 4217: EUR 2, JPY 0, KWD 3, …), fewer (PriceRules prices then show rounded), or the same
  character as decimal and thousand separator. The warning shows an example in the store's format,
  e.g. EUR with 3 decimals and "," as separator shows 16.65 as "16,650". With "," as decimal and
  "." as thousand separator it warns that typing 9.90 in a product price saves 990. Plain text,
  nothing is changed. `pricerules_wc_currency_decimals` changes the expected decimals.
- **Diagnostics** (below the settings): the last 100 API calls and client-side errors (time, call
  type, HTTP status, duration, line count, result code, request ID), and how many logged-in
  customers had no customer code, and how many customer codes PriceRules didn't know. No key,
  customer code, email, SKU or price is stored; customers are counted through a keyed one-way hash
  (`wp_hash`). Stored as transients (not autoloaded); the log is best effort under concurrent
  requests.
- **Base price warning** (on the settings tab and the Products list): products whose PriceRules
  `base_price` differs from the WooCommerce regular price. Every resolve answer carries
  `base_price` per line, so products are compared as the storefront prices them: no extra request,
  nothing counted. A product leaves the list when it is seen matching, or when its regular price
  now matches. At most 50 products are kept.

## Getting your catalogue into PriceRules

PriceRules prices by SKU and customer code, so it needs your products and customers first. The
plugin exports both in PriceRules' import format
([import docs](https://pricerules.app/docs/imports)).

1. **Export.** On WooCommerce → Settings → PriceRules, under *Export for PriceRules*, choose
   which roles to export besides Customer and what fills the customers' `group` column (blank by
   default), then click *Save changes*. Click *Check what will be exported*: you see how many
   products and customers will be exported and how many are skipped, and why. Then download
   `products.csv` and `customers.csv`, plus the skipped-rows report for any file that has one.
2. **Upload.** In PriceRules, open the **Import** page and upload `products.csv` first, then
   `customers.csv`. Wait for each to show *Completed*.
3. **Then pricing rules.** Pricing rules refer to SKUs and customer codes, so import or create
   them only after products and customers exist.

Read before importing:

- **One bad row rejects the whole file.** The export leaves out rows that would break the import
  and lists them in the skipped-rows report: products without a SKU or regular price, regular
  prices that aren't a plain number (for example `12,50` stored by another import), below 0 or
  with more than 8 digits before the point, repeated SKUs or customer codes (ignoring case: the
  first is exported), customers without a customer code or a name, and groups with a comma or
  more than 80 characters. Fix them in WooCommerce and export again if you need them.
- **Plan limits.** The Free plan allows 250 products, 25 customers and 5 groups. An import that
  would take you over your plan's limit is rejected whole (updates of existing records don't
  count).
- **SKUs that differ only in case** from a product already in PriceRules (`abc-1` vs `ABC-1`)
  make PriceRules reject the file. The export can't see your workspace, so check this if an
  import fails.
- **Prices entered with tax.** `base_price` is the regular price as entered in WooCommerce. If
  "Prices entered with tax" is on, it includes tax; PriceRules never adds or removes tax. The
  export warns about this, and when the store and workspace currencies differ (prices are not
  converted).
- **Email as the customer code.** If "Customer ID" is set to the email address, `customers.csv`
  contains your customers' emails. The export warns about this; keep the file private and
  delete it after the import.

What is in the files:

| File | Columns | Rows |
| --- | --- | --- |
| `products.csv` | `sku,name,base_price,category,group` | Each published simple product and each enabled variation of a published variable product (its own SKU; the variable parent is never a row). `base_price` is the regular price, never the sale price, written as a plain number with `.` as the decimal point whatever the store's display settings (more than 4 decimals are rounded). `name` is the product name, or the SKU when blank. `category` is the first category name (a variation uses its parent's). `group` is always blank, so PriceRules keeps each product's group: groups are never made from categories. |
| `customers.csv` | `code,name,country,group` | Each user with the Customer role or a role you selected. `code` is exactly what the plugin sends at checkout (the "Customer ID" setting, including the `pricerules_wc_customer_id` filter). `name` is the billing company, else the display name. `country` is the billing country (ISO code). `group` is blank, or the user's role, or a user meta field. Nothing else: no address, phone, email (unless it is the code) or order history. |

How it behaves:

- **Admin only and read-only.** The check and the downloads need `manage_woocommerce` and a
  nonce. Nothing in the store is changed (a test scans the export code for writes).
- **Never saved on the server.** Files are streamed in the download response and never written
  to disk. The check keeps only counts and short hashes of SKUs and codes (to find repeats) in a
  transient for the current user, removed when the check ends (or after an hour).
- **Large stores.** Products are read 100 and users 200 at a time; WordPress's in-memory object
  cache is emptied after each batch, and each batch is sent as soon as it is ready. The check
  runs in AJAX steps of about 8 seconds, and the download lifts PHP's time limit.
- **SKUs and customer codes.** A SKU or customer code that starts with `=`, `+`, `@`, a tab or a
  line break could run as a formula in a spreadsheet, so that row is skipped and reported. A
  leading `-` is allowed (SKUs such as `-10-BLUE` exist) and gets one space in front, like names:
  the file holds ` -10-BLUE`, and PriceRules' import removes the spaces around SKU and customer
  code values, so the imported value is `-10-BLUE`. Every other SKU and code is written exactly
  as stored.
- **Names, categories and groups** that start with `=`, `+`, `-`, `@`, a tab or a line break get
  one space in front. Spreadsheets then show them as text, and PriceRules trims spaces around
  values, so the imported value is unchanged.
- **Format:** UTF-8 with a byte-order mark, comma delimiter, CRLF line ends, double quotes only
  around values containing a comma, quote or line break (a quote inside is doubled).

## Settings

WooCommerce → Settings → PriceRules:

| Setting | Default | Notes |
| --- | --- | --- |
| Enable | off | The on/off switch. |
| Test mode | on | Only administrators see PriceRules prices. A notice at the top of the tab says when it is on. |
| API key | – | Stored as a WordPress option. Never printed back: shown as `pf_live_1a2b••••9f0e`. Saving an empty field keeps the stored key. |
| Connection | – | "Test connection" button (see Admin tools). Not a stored setting. |
| Workspace currency | – | Must be set. PriceRules responses carry no currency. |
| Customer ID | WordPress user ID | Or a customer code from a user meta field (default key `pricerules_customer_code`), or the email address. The email is used only if you choose it. |
| Cache lifetime | 300 s | 30–3600. |
| Shop and category pages | on | "Show PriceRules prices on shop and category pages" (also tags, search, shortcodes, blocks, related products, upsells, cross-sells). Switch off to save resolutions. |
| Products priced per page | 48 | 1–500. Beyond this, listings show store prices. |
| Pricing reason | off | Shows a label such as "Your contract price" under PriceRules-priced cart lines. |
| If PriceRules is unavailable at checkout | Block checkout | Or "Use WooCommerce prices". |
| PriceRules wins | off | Apply prices even with another pricing plugin active. |
| Also export these roles | – | Roles exported to `customers.csv` besides Customer. |
| Customer group | Leave blank | Or the user's role, or a user meta field (Group meta key). |

Filters: `pricerules_wc_customer_id`, `pricerules_wc_api_base_url`,
`pricerules_wc_conflicting_pricing_plugins`, `pricerules_wc_currency_switcher_plugins`,
`pricerules_wc_cart_reason`, `pricerules_wc_currency_decimals`.

## API contract

See [docs/api-contract.md](docs/api-contract.md): endpoints, fields, `match_reason`, errors,
limits, precedence, rounding and the "API is down" guidance, plus how the plugin applies them.

## Development

Requirements: PHP 8.1+, Composer.

```bash
composer install
composer test        # PHPUnit + Brain Monkey (no WordPress needed)
composer lint        # phpcs, WordPress Coding Standards + PHPCompatibility (8.1+)
composer lint:fix    # phpcbf
```

The plugin has no runtime dependencies. Without `vendor/` it uses its own PSR-4 loader, so a
plain checkout runs.

To build the release zip:

```bash
bin/build-release.sh          # from HEAD; or bin/build-release.sh <commit>
```

It writes `dist/pricerules-for-woocommerce-<version>.zip` with one top-level folder,
`pricerules-for-woocommerce/`, holding runtime files only (the plugin file, `uninstall.php`, `src/`,
`assets/js/`, `readme.txt`, `LICENSE`). Tests, docs, the rest of `assets/` (the demo GIF and any
README images), `README.md`, dev config, this script and `vendor/` are left out (`export-ignore` in
`.gitattributes`). It stops if the header version,
`PRICERULES_WC_VERSION` and the readme's stable tag differ, and packages committed files only. It
tags and publishes nothing.

Layout:

| Path | Role |
| --- | --- |
| `pricerules-for-woocommerce.php` | Plugin header, autoload, HPOS declaration, boot |
| `uninstall.php` | Removes options, transients and logs when the plugin is deleted (nothing while another copy is installed) |
| `assets/js/admin.js` | Settings tab script: Test connection button, export check |
| `bin/build-release.sh` | Builds the release zip |
| `src/Api/` | `Client` (one call, 2.5 s, circuit breaker), `PriceQuote`, `ApiKey` (check, mask, fingerprint) |
| `src/Pricing/` | `ProductPriceFilter` (product page), `ListingPriceFilter` (shop, category, shortcodes, blocks, related products), `PriceProvider`, `PriceCache`, `SalePriceGuard` |
| `src/Cart/` | `CartPricing` (cart lines, reason note, last-seen prices), `CheckoutGuard` (order placement) |
| `src/Order/` | `OrderLineMeta` (admin-only line item meta) |
| `src/Safety/` | `Gate` (every condition), `ConflictDetector`, `CurrencyGuard`, `PriceFormatCheck` (decimals, separators) |
| `src/Diagnostics/` | `ApiLog` (last 100 calls), `CustomerStats` (unmapped and unknown customers), `BasePriceMonitor` |
| `src/Settings/` | Options and the settings tab |
| `src/Customer/` | WordPress user → PriceRules `customer_id` |
| `src/Admin/` | `Notices` (warnings), `Menu` (Plugins page link, WooCommerce submenu), `ConnectionTest`, `DiagnosticsPanel`, `ExportScreen` (export box, check, downloads), `AdminScript` (enqueues `admin.js` on the settings tab) |
| `src/Export/` | `ProductExport`, `CustomerExport` (rows and skips, in batches), `Exporter` (stream and count), `Run` (repeats, counts), `BasePrice`, `Csv` |
| `src/Http/PageCache.php` | `DONOTCACHEPAGE` + `nocache_headers()`, `X-PriceRules: applied` (no output buffer) |
| `tests/Unit/` | One test file per safety rule |

## Known limits

- **Price sorting and price filters** (widget or block) use the store's prices: they read
  WooCommerce's price lookup table, not the prices shown.
- **The older All Products block** renders from the Store API in JavaScript and keeps store
  prices. Use the Product Collection block.
- **AJAX product lists** (quick view, infinite scroll, load more and similar plugins) keep store
  prices. Cart pricing runs on the storefront and the Store API, not on `admin-ajax.php` requests.
- **Variable and grouped products on listings** keep the store's price or range: pricing a range
  means pricing every variation. They get PriceRules prices on the product page, in the cart and
  at checkout.
- On listings at most 48 products per page view are priced (setting), at quantity 1.
- The product page shows the quantity-1 price; the cart uses the line's quantity, so with volume
  breaks the cart can be lower than the product page.
- Variable products with more than 30 variations load some variation prices over AJAX. Those
  keep WooCommerce prices.
- Products without a SKU keep WooCommerce prices (PriceRules prices by SKU).
- Prices are interpreted like WooCommerce's own: including or excluding tax per
  "Prices entered with tax". PriceRules never adds or removes tax.
- The base price warning only covers products the storefront priced recently (for logged-in,
  mapped customers), not the whole catalogue.

## Uninstalling

Deleting the plugin (Plugins → Delete) removes its options, its transients (cached prices, the
call log, diagnostics, the pause after errors) and its WooCommerce log entries (source
`pricerules`, database or files), on every site of a network. Orders keep their PriceRules line
item meta: it is part of the order record.

## Next steps

1. Circuit breaker state on the diagnostics panel (the call log is done).
2. Docker end-to-end tests: WordPress + WooCommerce + a mock PriceRules API (timeouts, 503, 429),
   classic and block checkout.
3. The AJAX variation endpoint (variable products with more than 30 variations).
