# PriceRules API contract (as used by this plugin)

Summarised from the `pricing-engine` repository (read-only) at commit `adb5b23`:
`contract/api-contract.json` (contract_version 1), `app/api/v1/pricing/resolve/route.ts`,
`app/api/v1/pricing/resolve/bulk/route.ts`, `lib/validators/pricing-resolve.ts`,
`server/pricing-engine/request-limits.ts`, `plan/index.ts`, `lib/service-status/engine.ts`,
and the docs copy in `lib/docs/api-availability.ts` ("If the PriceRules API is down"),
`lib/pricing/scopes.ts` (precedence), `lib/pricing/money.ts` (rounding) and
`lib/pricing/currency-tax.ts`.

When the engine changes, re-check this file against `contract/api-contract.json`.

## Base URL and auth

- Base URL: `https://pricerules.app/api/v1` (the Node SDK's `DEFAULT_BASE_URL`).
- Auth: `Authorization: Bearer <key>`. Keys look like `pf_live_` followed by 48 lowercase hex
  characters (`server/auth/generate-key.ts`). A missing or unknown key is `401 UNAUTHORIZED`
  with `WWW-Authenticate: Bearer`.
- Every response carries an `X-Request-Id` header, also in `meta.request_id`.

## POST /pricing/resolve

Request:

```json
{
  "customer_id": "ACME-BUILD",
  "products": [ { "sku": "BOLT-10", "quantity": 12 } ],
  "mode": "business",
  "as_of": "2026-11-02"
}
```

| Field | Rules |
| --- | --- |
| `customer_id` | Optional string. Omitted = anonymous (only rules for everyone). |
| `products` | 1 to 500 entries. More than 500 = `422 MAX_PRODUCTS_EXCEEDED`, nothing priced or counted. |
| `products[].sku` | String. |
| `products[].quantity` | Optional number, 1 to 10000 (not required to be an integer). Drives minimum-quantity rules. |
| `mode` | `business` (default) or `best_price`. |
| `as_of` | Optional `YYYY-MM-DD` or a time with offset, within 5 years. Default: today in the workspace's time zone. |

Response 200:

```json
{
  "mode": "business",
  "as_of": "2026-11-02",
  "time_zone": "UTC",
  "success": true,
  "data": {
    "customer": { "id": "ACME-BUILD", "found": true, "group": "CONTRACTORS" },
    "warnings": [],
    "items": [
      {
        "sku": "BOLT-10",
        "product_group": null,
        "base_price": 10,
        "quantity": 12,
        "final_price": 8,
        "applied_rule": {
          "id": "rule-1-acme-bolt", "name": "Acme bolt contract", "type": "fixed", "value": 8,
          "constraints": { "minimum_quantity": 10, "valid_from": "2026-01-01", "valid_to": "2026-12-31" },
          "target": { "customer": { "type": "customer", "code": "ACME-BUILD" }, "product": { "type": "sku", "code": "BOLT-10" } }
        },
        "match_reason": "MOST_SPECIFIC_RULE",
        "pricing_summary": { "savings": 2, "message": "Customer saved 2.00 due to active pricing rules" }
      }
    ]
  },
  "billing": { "limit": 500000, "usage": 7, "remaining": 499993 },
  "meta": { "request_id": "req_…", "processing_ms": 2.5 }
}
```

- `data.items[i]` answers `products[i]` (same order, same SKU).
- `data.customer` is `null` when no `customer_id` was sent.
- `customer.found: false` plus a `CUSTOMER_NOT_FOUND` warning when the code is unknown. **This is a
  200, not an error**: the customer is priced as anonymous (rules for everyone only).
- `applied_rule` is `null` when no rule set the price. `skipped_rules[]` appears for amount-off
  rules that were skipped (`reason: AMOUNT_EXCEEDS_BASE_PRICE`).
- `final_price` and `base_price` are `null` for `PRODUCT_NOT_FOUND`.
- No field carries a currency code.

### match_reason

| Value | Meaning |
| --- | --- |
| `MOST_SPECIFIC_RULE` | This customer + this SKU. |
| `CUSTOMER_GROUP_SKU_RULE` | Customer's group + this SKU. |
| `SKU_LEVEL_RULE` | Everyone + this SKU. |
| `CUSTOMER_PRODUCT_GROUP_RULE` | This customer + the product's group. |
| `CUSTOMER_GROUP_PRODUCT_GROUP_RULE` | Customer's group + the product's group. |
| `PRODUCT_GROUP_RULE` | Everyone + the product's group. |
| `CUSTOMER_LEVEL_RULE` | This customer + all products. |
| `CUSTOMER_GROUP_RULE` | Customer's group + all products. |
| `DEFAULT_RULE` | Everyone + all products. |
| `LOWEST_PRICE_WINS` | `best_price` mode: lowest price among matching rules. |
| `NO_RULE` | No rule applies: `final_price` = PriceRules' `base_price`. |
| `RULE_EXCEEDS_BASE_PRICE` | The only matching amount-off rule wasn't below the base price: `final_price` = `base_price`. |
| `PRODUCT_NOT_FOUND` | SKU unknown to the workspace: prices are `null`. |

Rule types: `fixed` (price becomes the value), `discount` (percent off base), `amount_off`
(amount off base; skipped when not below base). Targets: customer side `customer` /
`customer_group` / `everyone`; product side `sku` / `product_group` / `all`.

## POST /pricing/resolve/bulk

```json
{ "requests": [ { "customer_id": "A", "products": [ … ] }, { "products": [ … ] } ], "mode": "business", "as_of": "…" }
```

- At most 10 entries in `requests` (`422 MAX_REQUESTS_EXCEEDED`), each with at most 500
  products (`422 MAX_PRODUCTS_EXCEEDED`, with `details.request_index`).
- `data` is an array; `data[i]` answers `requests[i]` and has the single-resolve `data` shape.
- One `mode` and `as_of` for every entry.

The plugin prices one customer per page or cart, so it only uses `/pricing/resolve`.

## Errors

Every error has the same body:

```json
{ "success": false, "error": { "code": "…", "message": "…", "details": { } }, "meta": { "request_id": "…" } }
```

| Status | Code | Notes |
| --- | --- | --- |
| 400 | `INVALID_JSON` | |
| 400 | `VALIDATION_ERROR` | `details.issues[]` with `path` and `message`. |
| 401 | `UNAUTHORIZED` | Missing or unknown key. |
| 422 | `MAX_PRODUCTS_EXCEEDED` | > 500 products in one request. |
| 422 | `MAX_REQUESTS_EXCEEDED` | > 10 entries in a bulk request. |
| 429 | `RATE_LIMIT_EXCEEDED` | Per-minute limit. Headers: `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`, `X-RateLimit-Reset`. |
| 429 | `MONTHLY_LIMIT_REACHED` | Usage quota for the period used up. No `Retry-After`. |
| 500 | `INTERNAL_ERROR` | |
| 503 | `PRICING_ENGINE_UNAVAILABLE` | `details.reason` is `cache_unreachable` (`Retry-After: 10`) or `cache_rebuilding` (`Retry-After: 15`). Nothing priced, nothing counted. |

Order of checks on the server: auth → rate limit → JSON → schema → caps → resolve (503) → usage
(429 monthly). Usage is only counted when prices were produced.

## Limits

| Plan | Requests per minute | Resolutions per period |
| --- | --- | --- |
| Free | 20 | 2,000 |
| Starter | 200 | 50,000 |
| Growth | 1,000 | 500,000 |

A resolution is one product line, so a request for a variable product with 30 variations
counts 30. Server-side processing is capped at 15 seconds per request.

## Precedence

- Nine scopes, most specific first. Product side decides first: this SKU, then the product's
  group, then all products. On each, this customer before the customer's group before everyone.
  The first scope that produces a price wins.
- Within a scope: rules whose dates don't include the pricing date don't exist; only rules whose
  minimum quantity is met count, and the highest minimum quantity reached wins; then highest
  priority; then the later start date; then the lowest resulting price; then the newest rule.
  In `best_price` mode the lowest price wins.
- Rules don't stack: one rule per line, always applied to the base price.
- An unknown customer (or no `customer_id`) only gets the "everyone" scopes.
- No rule prices a product below 0. A `fixed` rule may be above the base price
  (`savings` negative).

## Rounding

- `final_price` is rounded once, after the winning rule, half-up. 2 decimals, or 4 when the base
  price or the winning fixed / amount-off value has more than 2 decimals. Percentages never
  trigger 4 decimals.
- `base_price` and `applied_rule.value` are returned as stored (up to 4 decimals).
  `savings` = `base_price` − rounded `final_price`.
- Unit prices only. Totals are the caller's job.

## Currency and tax

- A workspace has one currency, but the API doesn't say which. Prices are plain numbers.
- No tax is added or removed.

## "If the PriceRules API is down" (the docs' wording, summarised)

What the API does:

- 503 `PRICING_ENGINE_UNAVAILABLE` with `Retry-After` 10 s or 15 s. It never answers with a base
  price without rules or with stale data.
- The API is unreachable: the client sees a connection error or a timeout.

What the Node SDK does: per-attempt timeout, retries on 429/502/503/504 and connection errors,
waits for `Retry-After`. With defaults, a call during an outage takes 20–45 s. The docs tell
pages a shopper waits for to use a short timeout and `maxRetries` 0 or 1.

What the docs recommend a store does (a recommendation, not API behaviour):

- Keep the last price per customer, SKU and quantity break for a short time (about 15 minutes)
  and use it when a call fails.
- Mark orders priced from that copy for review.
- Past that, **fail closed** ("price on request" or hold the order) rather than show the list
  price, especially for contract customers.

## How this plugin applies the contract

Every call: one `POST /pricing/resolve`, `mode: business`, at most 500 SKUs (more: no request,
treated as a failure), total timeout 2.5 s, no retries.

- A price is used only when `success` is `true`, `data.customer.found` is `true`, the item's SKU
  matches, `applied_rule` is not `null` and `final_price` is a finite number ≥ 0. `NO_RULE`,
  `RULE_EXCEEDS_BASE_PRICE` and `PRODUCT_NOT_FOUND` keep the WooCommerce price, because
  PriceRules' `base_price` may differ from the store's.
- If the product has an active WooCommerce sale price lower than the PriceRules price, the sale
  price is kept and a note is logged. A customer never pays more than the price every guest sees.
- After 429 / 503 / timeouts the plugin stops calling for a short time
  (`Retry-After` capped at 60 s); after 401, for 5 minutes. It never waits.

### Product pages

- One request per page: the product plus its variations, de-duplicated by SKU, quantity 1.
- Any error, timeout or unexpected body: WooCommerce's own price shows and the problem is logged.
  Product pages **fail open**.

### Listings

- Shop, category, tag and search pages, product shortcodes, product blocks, related products,
  upsells and cross-sells: one request per listing, before its products render, quantity 1, with
  the listing's products de-duplicated by SKU. Normally one request per page; a page with several
  listings (for example a category page plus related products) makes one per listing, and a
  listing already priced on that page view is not asked again.
- At most `listing_limit` products (default 48, 1–500, never more than the API's 500 per request)
  are priced per page view; the rest show store prices. Variable, variation and grouped products
  and products without a SKU are not sent. Each line sent is one resolution, unless cached
  (same per-customer cache as product pages).
- Failures keep store prices (fail open), as on product pages; after a failure the pause applies
  to the rest of the page, so a second listing on the same page doesn't wait again.
- The call log records these calls as kind `listing` ("Listing prices"): duration, line count,
  result, `X-Request-Id`. No SKUs or prices.
- Every page for a logged-in customer who could be priced gets `DONOTCACHEPAGE` and no-cache
  headers on `template_redirect`, before any output. `X-PriceRules: applied` is sent when a price
  was applied before output started (also on product pages, cart and checkout; never for guests
  or when nothing was applied). A listing priced while the page renders (shortcodes, blocks,
  related products, upsells, cross-sells) can no longer send it. No output buffer is used.

### Cart

- On `woocommerce_before_calculate_totals`: one request for every cart line with a SKU, each at its
  cart quantity (so `minimum_quantity` breaks apply). A SKU in several lines is sent once, at the
  lines' total quantity. Lines without a SKU keep WooCommerce's price.
- The price is applied by filtering `get_price()` for the cart's own product objects; nothing is
  written to the product. Answers are cached per customer + product + quantity.
- Any failure keeps WooCommerce's prices in the cart (fail open), like product pages.
- With "Pricing reason" on, a customer-facing label derived from `match_reason` is shown under the
  line ("Your contract price", "Your customer group price", "Business price", …). Rule names are
  not shown (they are internal); `pricerules_wc_cart_reason` changes the text.

### Placing an order

- When the order is placed, the plugin asks once more, bypassing the cache. For each line it
  compares the price the customer last saw (kept in the WooCommerce session), the price the order
  would charge and the fresh answer. If any differs, the order is stopped with a notice naming the
  old and new price; the customer sees the new price and places the order again. A price change is
  never charged silently.
- If PriceRules can't answer at that moment, the setting "If PriceRules is unavailable at checkout"
  decides:
  - **Block checkout** (default): the order is stopped with "We couldn't confirm your prices right
    now…". This follows the docs' **fail closed** advice for contract customers.
  - **Use WooCommerce prices**: cached PriceRules prices are dropped and WooCommerce prices are
    used. If the customer was shown PriceRules prices, the order still stops once (prices changed)
    so they see the WooCommerce prices before paying.
- With "Block checkout", an outage is always reported as such: if the order request's cart could
  not be priced (it fell back to WooCommerce prices), the order stops with "We couldn't confirm
  your prices right now…" without asking PriceRules again, never with a price-changed message.
  "The price of X has changed" is kept for real changes (PriceRules answered with a different
  price).
- Classic checkout: checked on `woocommerce_after_checkout_validation`. Block checkout (Store
  API): checked on `woocommerce_store_api_cart_errors`, which the Store API fires while it
  validates the cart, right after totalling it. Recent WooCommerce versions (seen in 11.3) then
  compare the total the shopper confirmed (`expected_total`) with the recalculated one and stop
  the order with "The order total changed from X to Y…"; checking first means that message is not
  shown for a PriceRules outage. `woocommerce_store_api_checkout_update_order_meta` (before
  payment) stays as a second check point; the answer is computed once per request.
- Each order line priced by PriceRules stores, as admin-only line item meta: `_pricerules_price`,
  `_pricerules_wc_price` (WooCommerce's price for the line), `_pricerules_reason`
  (`match_reason` and rule name) and `_pricerules_priced_at` (UTC, ISO 8601).
- The docs' "keep the last price for 15 minutes and use it when a call fails" is not used at
  checkout: a stale price is never charged.

### Admin

- **Test connection:** one `POST /pricing/resolve` with the key typed in the settings field (sent
  to WordPress only in the nonce-checked AJAX request, never stored) or, if the field is empty,
  the saved key; no `customer_id`, one
  product (`pricerules-connection-test`, quantity 1), `mode: business`. It is answered
  `PRODUCT_NOT_FOUND` and, since usage counts product lines once prices are produced, it counts
  as **one resolution** (checked in `app/api/v1/pricing/resolve/route.ts`: `quantity =
  products.length`). There is no free endpoint to check a key. Mapping: `200` + `success` =
  key valid (then the store currency is compared with the workspace currency locally, since the
  API carries no currency); `401` = rejected; `429` = key valid (auth is checked before limits),
  limit reached; timeout, connection error, `5xx` = unreachable; anything else = unexpected. It
  ignores the pause after errors. Only for the saved key does a success end that pause and the
  401 notice, and a 401 set it; a typed key changes nothing stored.
- **Base prices:** `data.items[i].base_price` (the workspace's base price for the SKU, up to 4
  decimals, `null` for `PRODUCT_NOT_FOUND`) is kept with each quote, also for `NO_RULE` and
  unknown customers, and compared with the product's WooCommerce regular price (to 4 decimals).
  Differences are listed for admins. This only uses answers the storefront already asked for.
- **Call log:** for every call, time, HTTP status (0 without a response), duration, number of
  product lines, result (`OK`, the API's `error.code`, `timeout`, the `WP_Error` code,
  `UNEXPECTED_RESPONSE`, `TOO_MANY_SKUS`) and `X-Request-Id`. Never the key, `customer_id`, SKUs or
  prices.
