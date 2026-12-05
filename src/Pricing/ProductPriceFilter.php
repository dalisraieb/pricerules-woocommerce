<?php
/**
 * Shows PriceRules prices on single product pages.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Safety\Gate;

defined( 'ABSPATH' ) || exit;

/**
 * On a single product page, before any output: resolve the page's product (and its variations or
 * grouped children) for the logged-in customer in one call. Only if a PriceRules price applies,
 * mark the page uncacheable and filter the prices WooCommerce reads.
 *
 * Nothing is written: no product, meta or price is ever saved. Prices only change in memory, for
 * this request, for the products of this page. Related products and upsells are priced by
 * ListingPriceFilter; the cart's own product objects are priced by CartPricing (at their cart quantity), never here.
 */
class ProductPriceFilter {

	/** Quantity priced on the product page. */
	public const QUANTITY = 1;

	/**
	 * Product ID => PriceRules price for this request.
	 *
	 * @var array<int, string>
	 */
	private array $prices = array();

	/**
	 * IDs of the page's parent product(s) with priced children (variation price hash).
	 *
	 * @var array<int, true>
	 */
	private array $parents = array();

	/**
	 * Identifies the customer's prices in WooCommerce's variation price cache.
	 *
	 * @var string
	 */
	private string $hash_tag = '';

	/**
	 * Products of this page by ID (for the sale price guard).
	 *
	 * @var array<int, \WC_Product>
	 */
	private array $products = array();

	/**
	 * Depth of cart total calculations in progress.
	 *
	 * @var int
	 */
	private int $calculating_totals = 0;

	/**
	 * Constructor.
	 *
	 * @param Gate                  $gate       All conditions.
	 * @param PriceProvider         $provider   Prices.
	 * @param PageCache             $page_cache Page cache control.
	 * @param CartPricing|null      $cart       Cart pricing (its product objects are left to it).
	 * @param SalePriceGuard|null   $sale       Keeps a lower WooCommerce sale price.
	 * @param BasePriceMonitor|null $base_prices Compares PriceRules base prices with regular prices.
	 */
	public function __construct(
		private Gate $gate,
		private PriceProvider $provider,
		private PageCache $page_cache,
		private ?CartPricing $cart = null,
		private ?SalePriceGuard $sale = null,
		private ?BasePriceMonitor $base_prices = null
	) {}

	/**
	 * Hook in. Price filters themselves are only added once a price applies.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'prepare' ), 20 );
	}

	/**
	 * On template_redirect: resolve this page's prices and, if any applies, install the filters.
	 */
	public function prepare(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$customer_id = $this->gate->customer_for_current_user();
		if ( '' === $customer_id ) {
			return;
		}

		$product = wc_get_product( get_queried_object_id() );
		if ( ! $product ) {
			return;
		}

		$this->apply_for( $customer_id, $product );
	}

	/**
	 * Resolve prices for a product and its children, and install the filters if any applies.
	 *
	 * @param string      $customer_id Customer.
	 * @param \WC_Product $product     The page's product.
	 */
	public function apply_for( string $customer_id, $product ): void {
		$skus = $this->skus_for( $product );
		if ( ! $skus ) {
			return;
		}

		foreach ( $this->provider->quotes( $customer_id, $skus, self::QUANTITY ) as $product_id => $quote ) {
			$priced = $this->products[ $product_id ] ?? null;
			if ( null !== $this->base_prices && null !== $priced ) {
				$this->base_prices->observe( $priced, $quote );
			}
			if ( ! $quote->has_price() ) {
				continue;
			}
			if ( null !== $this->sale && null !== $priced && $this->sale->sale_is_lower( $priced, (string) $quote->price ) ) {
				continue;
			}
			$this->prices[ $product_id ] = (string) $quote->price;
		}

		if ( ! $this->prices ) {
			return;
		}

		$this->parents[ $product->get_id() ] = true;
		$this->hash_tag                      = hash( 'sha256', $customer_id . '|' . wp_json_encode( $this->prices ) );

		// This page now shows one customer's prices.
		$this->page_cache->disable();
		$this->page_cache->mark_applied();

		add_filter( 'woocommerce_product_get_price', array( $this, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( $this, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_variation_prices_price', array( $this, 'filter_variation_price' ), 99, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'filter_variation_prices_hash' ), 99, 2 );

		// The cart is priced by CartPricing, at cart quantities: never change a price while it is totalled.
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'start_totals' ), 0 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'end_totals' ), PHP_INT_MAX );
	}

	/**
	 * Product ID => SKU for the product and its children; products without a SKU are skipped.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<int, string>
	 */
	private function skus_for( $product ): array {
		$skus = array();
		$sku  = trim( (string) $product->get_sku() );
		if ( '' !== $sku ) {
			$skus[ $product->get_id() ]           = $sku;
			$this->products[ $product->get_id() ] = $product;
		}

		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child ) {
				continue;
			}
			// A variation without its own SKU reports its parent's.
			$child_sku = trim( (string) $child->get_sku() );
			if ( '' !== $child_sku ) {
				$skus[ (int) $child_id ]           = $child_sku;
				$this->products[ (int) $child_id ] = $child;
			}
		}

		return $skus;
	}

	/**
	 * Filter for woocommerce_product_get_price and woocommerce_product_variation_get_price.
	 *
	 * @param mixed       $price   WooCommerce's price.
	 * @param \WC_Product $product Product.
	 * @return mixed
	 */
	public function filter_price( $price, $product ) {
		if ( $this->calculating_totals > 0 || ! is_object( $product ) ) {
			return $price;
		}
		if ( null !== $this->cart && $this->cart->owns( $product ) ) {
			return $price;
		}
		return $this->prices[ $product->get_id() ] ?? $price;
	}

	/**
	 * Filter for woocommerce_variation_prices_price (variable product price ranges).
	 *
	 * @param mixed                 $price     WooCommerce's price.
	 * @param \WC_Product_Variation $variation Variation.
	 * @return mixed
	 */
	public function filter_variation_price( $price, $variation ) {
		return $this->filter_price( $price, $variation );
	}

	/**
	 * Gives this customer's prices their own entry in WooCommerce's variation price cache.
	 *
	 * @param array<mixed> $hash    Hash parts.
	 * @param \WC_Product  $product Variable product.
	 * @return array<mixed>
	 */
	public function filter_variation_prices_hash( $hash, $product ) {
		if ( is_array( $hash ) && is_object( $product ) && isset( $this->parents[ $product->get_id() ] ) ) {
			$hash[] = 'pricerules:' . $this->hash_tag;
		}
		return $hash;
	}

	/**
	 * Cart totals started.
	 */
	public function start_totals(): void {
		++$this->calculating_totals;
	}

	/**
	 * Cart totals finished.
	 */
	public function end_totals(): void {
		$this->calculating_totals = max( 0, $this->calculating_totals - 1 );
	}

	/**
	 * Prices applied in this request (for tests and debugging).
	 *
	 * @return array<int, string>
	 */
	public function applied_prices(): array {
		return $this->prices;
	}
}
