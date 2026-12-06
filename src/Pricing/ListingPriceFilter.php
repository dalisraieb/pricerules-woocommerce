<?php
/**
 * Shows PriceRules prices on shop, category and other product listings.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prices the products of a listing in one API request, before they render, then shows those
 * prices through woocommerce_product_get_price. Nothing is written.
 *
 * Where the products of a listing become known:
 * - the main query of a shop, category, tag, attribute or search page: on template_redirect,
 *   before any output (a block theme's Product Collection block with "inherit" reuses it);
 * - any other product WP_Query run while the page renders (a Product Collection block, other
 *   product blocks): the_posts;
 * - the [products] shortcode and its variants (its query fetches IDs only): woocommerce_shortcode_products_query_results;
 * - related products, upsells and cross-sells (not WP_Query): woocommerce_before_template_part,
 *   with the products the template is about to show.
 *
 * Quota: at most Settings::listing_limit() products are priced per page view; the rest keep
 * WooCommerce's price. Variable and grouped products keep WooCommerce's price or range (a
 * 30-variation product would cost 30 resolutions); products without a SKU too. Quantity 1.
 *
 * Nothing runs before template_redirect, so the admin, REST (including the Store API) and AJAX
 * requests are never priced here.
 */
class ListingPriceFilter {

	/** Quantity priced on listings. */
	public const QUANTITY = 1;

	/** Product types that keep WooCommerce's price on listings. */
	public const SKIPPED_TYPES = array( 'variable', 'variation', 'grouped' );

	/** Templates that list products, and the argument holding them. */
	public const TEMPLATES = array(
		'single-product/related.php'  => 'related_products',
		'single-product/up-sells.php' => 'upsells',
		'cart/cross-sells.php'        => 'cross_sells',
	);

	/**
	 * The customer listings are priced for; '' until prepare() found one.
	 *
	 * @var string
	 */
	private string $customer_id = '';

	/**
	 * Product ID => PriceRules price for this request.
	 *
	 * @var array<int, string>
	 */
	private array $prices = array();

	/**
	 * IDs already considered in this request (priced or not): never asked twice.
	 *
	 * @var array<int, true>
	 */
	private array $seen = array();

	/**
	 * Products sent for pricing in this request (counts against the cap).
	 *
	 * @var int
	 */
	private int $priced_count = 0;

	/**
	 * Requests made in this request (for tests and debugging).
	 *
	 * @var int
	 */
	private int $batches = 0;

	/**
	 * Whether the price filters are installed.
	 *
	 * @var bool
	 */
	private bool $filtering = false;

	/**
	 * Depth of cart total calculations in progress.
	 *
	 * @var int
	 */
	private int $calculating_totals = 0;

	/**
	 * Constructor.
	 *
	 * @param Gate                  $gate        All conditions.
	 * @param PriceProvider         $provider    Prices.
	 * @param Settings              $settings    Settings.
	 * @param PageCache             $page_cache  Page cache control and the X-PriceRules header.
	 * @param CartPricing|null      $cart        Cart pricing (its product objects are left to it).
	 * @param SalePriceGuard|null   $sale        Keeps a lower WooCommerce sale price.
	 * @param BasePriceMonitor|null $base_prices Compares PriceRules base prices with regular prices.
	 */
	public function __construct(
		private Gate $gate,
		private PriceProvider $provider,
		private Settings $settings,
		private PageCache $page_cache,
		private ?CartPricing $cart = null,
		private ?SalePriceGuard $sale = null,
		private ?BasePriceMonitor $base_prices = null
	) {}

	/**
	 * Hook in. The price filter itself is only added once a price applies.
	 */
	public function register(): void {
		// After ProductPriceFilter (20), which prices the product of a single product page.
		add_action( 'template_redirect', array( $this, 'prepare' ), 30 );
		add_filter( 'the_posts', array( $this, 'on_posts' ), 10, 1 );
		add_filter( 'woocommerce_shortcode_products_query_results', array( $this, 'on_shortcode_results' ), 10, 1 );
		add_action( 'woocommerce_before_template_part', array( $this, 'on_template_part' ), 10, 4 );
	}

	/**
	 * On template_redirect: decide whether this visitor gets listing prices, and price the main
	 * query's products (shop, category, tag, search) before any output.
	 *
	 * A customer who could be priced gets DONOTCACHEPAGE and no-cache headers now, before any
	 * output: a listing, or the cart, may still be priced while the page renders, when headers can
	 * no longer be sent. No output buffer is used.
	 */
	public function prepare(): void {
		$customer_id = $this->gate->customer_for_current_user();
		if ( '' === $customer_id ) {
			return;
		}
		$this->page_cache->disable();

		if ( ! $this->settings->listing_prices() ) {
			return;
		}
		$this->customer_id = $customer_id;

		global $wp_query;
		if ( is_object( $wp_query ) && method_exists( $wp_query, 'is_singular' ) ) {
			if ( ! $wp_query->is_singular() && is_array( $wp_query->posts ?? null ) ) {
				$this->price_listing( $wp_query->posts );
			} elseif ( $wp_query->is_singular() && method_exists( $wp_query, 'get_queried_object_id' ) ) {
				// A single product page's own product is ProductPriceFilter's (variations included).
				$this->seen[ (int) $wp_query->get_queried_object_id() ] = true;
			}
		}
	}

	/**
	 * Filter for the_posts: a product query run while the page renders (a block, a widget).
	 *
	 * Every product post counts, whichever query found it; posts of other types are ignored.
	 *
	 * @param mixed $posts Posts.
	 * @return mixed
	 */
	public function on_posts( $posts ) {
		if ( '' === $this->customer_id || ! is_array( $posts ) || ! $posts ) {
			return $posts;
		}
		$products = array();
		foreach ( $posts as $post ) {
			if ( is_object( $post ) && 'product' === ( $post->post_type ?? '' ) ) {
				$products[] = $post;
			}
		}
		if ( $products ) {
			$this->price_listing( $products );
		}
		return $posts;
	}

	/**
	 * Filter for woocommerce_shortcode_products_query_results: the [products] shortcode's IDs.
	 *
	 * @param mixed $results Results object (ids, total, …).
	 * @return mixed
	 */
	public function on_shortcode_results( $results ) {
		if ( '' !== $this->customer_id && is_object( $results ) && is_array( $results->ids ?? null ) ) {
			$this->price_listing( $results->ids );
		}
		return $results;
	}

	/**
	 * On woocommerce_before_template_part: related products, upsells and cross-sells.
	 *
	 * @param mixed $template_name Template name.
	 * @param mixed $template_path Template path.
	 * @param mixed $located       Located file.
	 * @param mixed $args          Template arguments.
	 */
	public function on_template_part( $template_name, $template_path = '', $located = '', $args = array() ): void {
		if ( '' === $this->customer_id || ! is_string( $template_name ) || ! isset( self::TEMPLATES[ $template_name ] ) || ! is_array( $args ) ) {
			return;
		}
		$products = $args[ self::TEMPLATES[ $template_name ] ] ?? null;
		if ( is_array( $products ) && $products ) {
			$this->price_listing( $products );
		}
	}

	/**
	 * Price a listing's products in one request (those not seen yet, within the cap).
	 *
	 * @param array<int, mixed> $items Products, posts or IDs.
	 */
	public function price_listing( array $items ): void {
		if ( '' === $this->customer_id ) {
			return;
		}

		$limit    = min( $this->settings->listing_limit(), Settings::MAX_LISTING_LIMIT );
		$skus     = array();
		$products = array();
		foreach ( $items as $item ) {
			$product_id = self::id_of( $item );
			if ( $product_id <= 0 || isset( $this->seen[ $product_id ] ) ) {
				continue;
			}
			$this->seen[ $product_id ] = true;
			if ( $this->priced_count >= $limit ) {
				// Over the cap: WooCommerce's price.
				continue;
			}

			$product = is_object( $item ) && method_exists( $item, 'get_sku' ) ? $item : wc_get_product( $product_id );
			if ( ! is_object( $product ) || $product->is_type( self::SKIPPED_TYPES ) ) {
				continue;
			}
			$sku = trim( (string) $product->get_sku() );
			if ( '' === $sku ) {
				continue;
			}

			$skus[ $product_id ]     = $sku;
			$products[ $product_id ] = $product;
			++$this->priced_count;
		}

		if ( ! $skus ) {
			return;
		}

		++$this->batches;
		$applied = false;
		foreach ( $this->provider->quotes( $this->customer_id, $skus, self::QUANTITY, ApiLog::KIND_LISTING ) as $product_id => $quote ) {
			$product = $products[ $product_id ] ?? null;
			if ( null === $product ) {
				continue;
			}
			$this->base_prices?->observe( $product, $quote );
			if ( ! $quote->has_price() ) {
				continue;
			}
			if ( null !== $this->sale && $this->sale->sale_is_lower( $product, (string) $quote->price ) ) {
				continue;
			}
			$this->prices[ $product_id ] = (string) $quote->price;
			$applied                     = true;
		}

		if ( ! $applied ) {
			return;
		}

		// This page now shows one customer's prices.
		$this->page_cache->disable();
		$this->page_cache->mark_applied();
		$this->install_filters();
	}

	/**
	 * Add the price filter, once.
	 */
	private function install_filters(): void {
		if ( $this->filtering ) {
			return;
		}
		$this->filtering = true;
		add_filter( 'woocommerce_product_get_price', array( $this, 'filter_price' ), 98, 2 );

		// The cart is priced by CartPricing, at cart quantities: never change a price while it is totalled.
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'start_totals' ), 0 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'end_totals' ), PHP_INT_MAX );
	}

	/**
	 * Filter for woocommerce_product_get_price.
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

	/**
	 * Products sent for pricing in this request.
	 */
	public function priced_count(): int {
		return $this->priced_count;
	}

	/**
	 * Listings priced (API or cache) in this request.
	 */
	public function batches(): int {
		return $this->batches;
	}

	/**
	 * The product ID of a product, post or ID.
	 *
	 * @param mixed $item Item.
	 */
	private static function id_of( $item ): int {
		if ( is_object( $item ) && method_exists( $item, 'get_id' ) ) {
			return (int) $item->get_id();
		}
		if ( is_object( $item ) && isset( $item->ID ) ) {
			return (int) $item->ID;
		}
		return is_numeric( $item ) ? (int) $item : 0;
	}
}
