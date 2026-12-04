# PriceRules for WooCommerce

Open-source (MIT) WordPress plugin that shows logged-in B2B customers their own prices from the
[PriceRules](https://pricerules.app) API.

**Status: 0.1.0, product pages only.** The cart and checkout still use WooCommerce prices, so keep
test mode on in production until cart pricing ships (see [Next steps](#next-steps)).

## What it does

- On a single product page, for a logged-in customer, it asks PriceRules for the price of the
  product and its variations (one request, quantity 1) and shows it through WooCommerce's price
  filters.
- **Never writes product data.** Prices only change in memory, for that request. A test scans
  `src/` for product writes.
- **Guests always see normal prices.** No request is made for them.
- **Fails open.** A timeout (2.5 s total, no retries), a connection error, any non-200, an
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

## Settings

WooCommerce → Settings → PriceRules:

| Setting | Default | Notes |
| --- | --- | --- |
| Enable | off | The on/off switch. |
| Test mode | on | Only administrators see PriceRules prices. |
| API key | – | Stored as a WordPress option. Never printed back: shown as `pf_live_1a2b••••9f0e`. Saving an empty field keeps the stored key. |
| Workspace currency | – | Must be set. PriceRules responses carry no currency. |
| Customer ID | WordPress user ID | Or a customer code from a user meta field (default key `pricerules_customer_code`), or the email address. The email is used only if you choose it. |
| Cache lifetime | 300 s | 30–3600. |
| Pricing reason | off | Stored now. Used once cart pricing ships. |
| PriceRules wins | off | Apply prices even with another pricing plugin active. |

Filters: `pricerules_wc_customer_id`, `pricerules_wc_api_base_url`,
`pricerules_wc_conflicting_pricing_plugins`, `pricerules_wc_currency_switcher_plugins`.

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
| `src/Pricing/` | `ProductPriceFilter` (WooCommerce hooks), `PriceProvider`, `PriceCache` |
| `src/Safety/` | `Gate` (every condition), `ConflictDetector`, `CurrencyGuard` |
| `src/Settings/` | Options and the settings tab |
| `src/Customer/` | WordPress user → PriceRules `customer_id` |
| `src/Admin/Notices.php` | Admin warnings |
| `src/Http/PageCache.php` | `DONOTCACHEPAGE` + `nocache_headers()` |
| `tests/Unit/` | One test file per safety rule |

## Known limits of 0.1.0

- Product pages only. Related products, shop and category pages, the cart, the mini-cart and
  checkout use WooCommerce prices, so a customer can see one price on the product page and another
  in the cart. That's why test mode is on by default.
- Variable products with more than 30 variations load some variation prices over AJAX. Those
  keep WooCommerce prices.
- Products without a SKU keep WooCommerce prices (PriceRules prices by SKU).
- PriceRules doesn't know WooCommerce sale prices. A customer's rule price can be above a public
  sale price.
- Prices are interpreted like WooCommerce's own: including or excluding tax per
  "Prices entered with tax". PriceRules never adds or removes tax.

## Next steps

1. Cart and checkout pricing: quantity breaks with the cart line quantity, one call per cart
   (≤ 500 lines), cart hash per customer, fail-open vs fail-closed choice per customer.
2. The reason note under each cart line (`match_reason` / rule name), behind the existing toggle.
3. An admin log page: recent calls, failures, request ids, circuit breaker state.
4. An "Export for PriceRules" button: products (SKU, price) and customers in PriceRules' import format.
5. Docker end-to-end tests: WordPress + WooCommerce + a mock PriceRules API (timeouts, 503, 429).
6. Shop and category pages, and the AJAX variation endpoint.
