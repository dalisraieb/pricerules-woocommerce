# PriceRules for WooCommerce

Open-source (MIT) WordPress plugin that shows logged-in B2B customers their own prices from the
[PriceRules](https://pricerules.app) API.

**Status: product pages, cart and checkout** (unreleased, on top of 0.1.0). Keep test mode on
until you have checked your prices as an administrator.

## What it does

- On a single product page, for a logged-in customer, it asks PriceRules for the price of the
  product and its variations (one request, quantity 1) and shows it through WooCommerce's price
  filters.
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
  the plugin stops calling for a short time instead of waiting for `Retry-After`.
- **Caches per customer + product + quantity** (transients, 30–3600 s, default 300). Building a
  cache key without a customer throws.
- **Pages with a PriceRules price are never page-cached:** `DONOTCACHEPAGE` and
  `nocache_headers()` are set before any output. WooCommerce's variation price cache gets a
  per-customer key.
- **Safety checks.** It applies no prices when:
  - another pricing plugin is active (B2BKing, Wholesale Suite, WooCommerce Dynamic Pricing, YITH
    Dynamic Pricing, Discount Rules for WooCommerce, Advanced Dynamic Pricing, WholesaleX and
    others). "PriceRules wins" overrides this;
  - the store currency, or the currency shown to the shopper, is not the workspace currency set in
    the plugin, or a currency switcher is active (WOOCS, CURCY, Aelia, Price Based on Country,
    WPML multi-currency, WooPayments multi-currency, …). Nothing overrides this.

  Admins see a warning naming the cause.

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
  e.g. EUR with 3 decimals and "," as separator shows 16.65 as "16,650". Plain text, nothing is
  changed. `pricerules_wc_currency_decimals` changes the expected decimals.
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
- **SKUs and codes are never changed.** A SKU or customer code that starts with `=`, `+`, `@`,
  a tab or a line break could run as a formula in a spreadsheet, so that row is skipped and
  reported. A leading `-` is allowed: SKUs such as `-10-BLUE` exist.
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
| Test mode | on | Only administrators see PriceRules prices. |
| API key | – | Stored as a WordPress option. Never printed back: shown as `pf_live_1a2b••••9f0e`. Saving an empty field keeps the stored key. |
| Connection | – | "Test connection" button (see Admin tools). Not a stored setting. |
| Workspace currency | – | Must be set. PriceRules responses carry no currency. |
| Customer ID | WordPress user ID | Or a customer code from a user meta field (default key `pricerules_customer_code`), or the email address. The email is used only if you choose it. |
| Cache lifetime | 300 s | 30–3600. |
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
plain checkout runs. To build a release, use `composer install --no-dev`.

Layout:

| Path | Role |
| --- | --- |
| `pricerules-woocommerce.php` | Plugin header, autoload, HPOS declaration, boot |
| `src/Api/` | `Client` (one call, 2.5 s, circuit breaker), `PriceQuote`, `ApiKey` (mask, fingerprint) |
| `src/Pricing/` | `ProductPriceFilter` (WooCommerce hooks), `PriceProvider`, `PriceCache`, `SalePriceGuard` |
| `src/Cart/` | `CartPricing` (cart lines, reason note, last-seen prices), `CheckoutGuard` (order placement) |
| `src/Order/` | `OrderLineMeta` (admin-only line item meta) |
| `src/Safety/` | `Gate` (every condition), `ConflictDetector`, `CurrencyGuard`, `PriceFormatCheck` (decimals, separators) |
| `src/Diagnostics/` | `ApiLog` (last 100 calls), `CustomerStats` (unmapped and unknown customers), `BasePriceMonitor` |
| `src/Settings/` | Options and the settings tab |
| `src/Customer/` | WordPress user → PriceRules `customer_id` |
| `src/Admin/` | `Notices` (warnings), `Menu` (Plugins page link, WooCommerce submenu), `ConnectionTest`, `DiagnosticsPanel`, `ExportScreen` (export box, check, downloads) |
| `src/Export/` | `ProductExport`, `CustomerExport` (rows and skips, in batches), `Exporter` (stream and count), `Run` (repeats, counts), `BasePrice`, `Csv` |
| `src/Http/PageCache.php` | `DONOTCACHEPAGE` + `nocache_headers()` |
| `tests/Unit/` | One test file per safety rule |

## Known limits

- Related products, shop and category pages use WooCommerce prices.
- The product page shows the quantity-1 price; the cart uses the line's quantity, so with volume
  breaks the cart can be lower than the product page.
- Cart pricing runs on the storefront and the Store API, not on `admin-ajax.php` requests.
- Variable products with more than 30 variations load some variation prices over AJAX. Those
  keep WooCommerce prices.
- Products without a SKU keep WooCommerce prices (PriceRules prices by SKU).
- Prices are interpreted like WooCommerce's own: including or excluding tax per
  "Prices entered with tax". PriceRules never adds or removes tax.
- The base price warning only covers products the storefront priced recently (for logged-in,
  mapped customers), not the whole catalogue.

## Next steps

1. Circuit breaker state on the diagnostics panel (the call log is done).
2. Docker end-to-end tests: WordPress + WooCommerce + a mock PriceRules API (timeouts, 503, 429),
   classic and block checkout.
3. Shop and category pages, and the AJAX variation endpoint.
