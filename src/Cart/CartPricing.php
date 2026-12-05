<?php
/**
 * PriceRules prices in the cart.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Cart;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Api\PriceQuote;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use WeakMap;

defined( 'ABSPATH' ) || exit;

/**
 * Before WooCommerce totals the cart, resolve every line for the logged-in customer in one API
 * request and use the PriceRules price for that line.
 *
 * Nothing is written to a product, not even in memory: the price is applied by filtering
 * get_price() for the exact product objects held by the cart (WeakMap, by object identity), so
 * product pages, other carts and stored data are untouched. Every condition of the product pages
 * applies (Gate), and any failure keeps WooCommerce's price for the line.
 *
 * What the customer last saw (each line's unit price) is kept in the WooCommerce session, so the
 * checkout can tell when a price changed before the order was placed (see CheckoutGuard).
 */
class CartPricing {

	/** Session key: cart item key => unit price the customer last saw. */
	public const SEEN_SESSION_KEY = 'pricerules_wc_seen_prices';

	/**
	 * Cart product objects => array{price: string|null}; price null = keep WooCommerce's.
	 *
	 * @var WeakMap<object, array{price: string|null}>
	 */
	private WeakMap $objects;

	/**
	 * The last totalled cart: cart item key => line.
	 *
	 * @var array<string, array{product: object, product_id: int, sku: string, quantity: int, wc_price: string, price: string, quote: PriceQuote|null}>
	 */
	private array $lines = array();

	/**
	 * The customer of the last totalled cart ('' when PriceRules doesn't apply).
	 *
	 * @var string
	 */
	private string $customer_id = '';

	/**
	 * Whether the last resolution failed (WooCommerce prices used for every line).
	 *
	 * @var bool
	 */
	private bool $unavailable = false;

	/**
	 * In-request memo of the last API answer: [signature, quotes|null].
	 *
	 * @var array{0: string, 1: array<int, PriceQuote>|null}|null
	 */
	private ?array $memo = null;

	/**
	 * Whether this request places an order (then the customer's last-seen prices are not overwritten).
	 *
	 * @var bool
	 */
	private bool $placing_order = false;

	/**
	 * Constructor.
	 *
	 * @param Gate                  $gate     All conditions.
	 * @param PriceProvider         $provider Prices.
	 * @param SalePriceGuard        $sale     Sale price guard.
	 * @param Settings              $settings Settings.
	 * @param BasePriceMonitor|null $base_prices Compares PriceRules base prices with regular prices.
	 * @param PageCache|null        $page_cache  Sends "X-PriceRules: applied" when a line gets a PriceRules price.
	 */
	public function __construct(
		private Gate $gate,
		private PriceProvider $provider,
		private SalePriceGuard $sale,
		private Settings $settings,
		private ?BasePriceMonitor $base_prices = null,
		private ?PageCache $page_cache = null
	) {
		$this->objects = new WeakMap();
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply' ), 20 );
		add_filter( 'woocommerce_product_get_price', array( $this, 'filter_price' ), 100, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( $this, 'filter_price' ), 100, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'reason_note' ), 10, 2 );
	}

	/**
	 * On woocommerce_before_calculate_totals: resolve and apply every line's price.
	 *
	 * @param \WC_Cart $cart The cart.
	 */
	public function apply( $cart ): void {
		$this->objects     = new WeakMap();
		$this->lines       = array();
		$this->unavailable = false;
		$this->customer_id = '';

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}

		$customer_id = $this->gate->customer_for_current_user();
		if ( '' === $customer_id ) {
			// Guests, switched off, test mode for non-admins, blockers: WooCommerce prices, nothing remembered.
			$this->forget_seen();
			return;
		}
		$this->customer_id = $customer_id;

		// Read every line first, with the object already claimed so no PriceRules filter changes its price.
		$entries     = array();
		$sku_totals  = array();
		$api_lines   = array();
		$sku_product = array();
		foreach ( (array) $cart->get_cart() as $key => $item ) {
			$product = is_array( $item ) ? ( $item['data'] ?? null ) : null;
			if ( ! is_object( $product ) ) {
				continue;
			}
			$this->objects[ $product ] = array( 'price' => null );

			$sku                      = trim( (string) $product->get_sku() );
			$quantity                 = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$entries[ (string) $key ] = array(
				'product'  => $product,
				'sku'      => $sku,
				'quantity' => $quantity,
				'wc_price' => (string) $product->get_price(),
			);
			if ( '' !== $sku ) {
				// One SKU in several lines (e.g. different options): its quantity breaks use the total.
				$sku_totals[ $sku ]  = ( $sku_totals[ $sku ] ?? 0 ) + $quantity;
				$sku_product[ $sku ] = (int) $product->get_id();
			}
		}

		foreach ( $sku_product as $sku => $product_id ) {
			$api_lines[ $product_id ] = array(
				'sku'      => $sku,
				'quantity' => $sku_totals[ $sku ],
			);
		}

		$quotes            = $this->quotes( $customer_id, $api_lines );
		$this->unavailable = null === $quotes;

		foreach ( $entries as $key => $entry ) {
			$product_id = (int) $entry['product']->get_id();
			$quote      = '' !== $entry['sku'] && is_array( $quotes ) ? ( $quotes[ $product_id ] ?? null ) : null;
			if ( null !== $quote && null !== $this->base_prices ) {
				$this->base_prices->observe( $entry['product'], $quote );
			}
			$price   = $this->effective_price( $entry['product'], $entry['wc_price'], $quote );
			$applied = null !== $quote && $quote->has_price() && $quote->price === $price;

			$this->lines[ $key ] = array(
				'product'    => $entry['product'],
				'product_id' => $product_id,
				'sku'        => $entry['sku'],
				'quantity'   => '' !== $entry['sku'] ? $sku_totals[ $entry['sku'] ] : $entry['quantity'],
				'wc_price'   => $entry['wc_price'],
				'price'      => $price,
				'quote'      => $applied ? $quote : null,
			);

			if ( $applied ) {
				$this->objects[ $entry['product'] ] = array( 'price' => $price );
				$this->page_cache?->mark_applied();
			}
		}

		if ( ! $this->placing_order ) {
			$this->remember_seen();
		}
	}

	/**
	 * The unit price a line is charged: the PriceRules price when there is one and no lower
	 * WooCommerce sale price is active, otherwise WooCommerce's.
	 *
	 * @param \WC_Product     $product  Product.
	 * @param string          $wc_price WooCommerce's price.
	 * @param PriceQuote|null $quote    PriceRules' answer, if any.
	 */
	public function effective_price( $product, string $wc_price, ?PriceQuote $quote ): string {
		if ( null === $quote || ! $quote->has_price() ) {
			return $wc_price;
		}
		if ( $this->sale->sale_is_lower( $product, (string) $quote->price ) ) {
			return $wc_price;
		}
		return (string) $quote->price;
	}

	/**
	 * Filter for woocommerce_product_get_price and woocommerce_product_variation_get_price.
	 *
	 * @param mixed       $price   Price so far.
	 * @param \WC_Product $product Product.
	 * @return mixed
	 */
	public function filter_price( $price, $product ) {
		if ( ! is_object( $product ) || ! isset( $this->objects[ $product ] ) ) {
			return $price;
		}
		return $this->objects[ $product ]['price'] ?? $price;
	}

	/**
	 * Whether a product object belongs to the cart (then only this class prices it).
	 *
	 * @param mixed $product Product.
	 */
	public function owns( $product ): bool {
		return is_object( $product ) && isset( $this->objects[ $product ] );
	}

	/**
	 * Filter for woocommerce_get_item_data: the pricing reason under the line, when enabled.
	 *
	 * @param array<int, array<string, mixed>> $item_data Item data.
	 * @param array<string, mixed>             $cart_item Cart item.
	 * @return array<int, array<string, mixed>>
	 */
	public function reason_note( $item_data, $cart_item ) {
		if ( ! is_array( $item_data ) || ! is_array( $cart_item ) || ! $this->settings->show_reason() ) {
			return $item_data;
		}
		$quote = $this->lines[ (string) ( $cart_item['key'] ?? '' ) ]['quote'] ?? null;
		if ( ! $quote instanceof PriceQuote ) {
			return $item_data;
		}

		$label = self::reason_label( $quote->match_reason );

		/**
		 * Filters the pricing reason shown under a cart line. Return '' to show nothing.
		 *
		 * @param string     $label     The text shown.
		 * @param PriceQuote $quote     PriceRules' answer (match_reason, rule_name).
		 * @param array      $cart_item The cart item.
		 */
		$label = apply_filters( 'pricerules_wc_cart_reason', $label, $quote, $cart_item );
		if ( ! is_string( $label ) || '' === $label ) {
			return $item_data;
		}

		$item_data[] = array(
			'key'     => __( 'Price', 'pricerules-for-woocommerce' ),
			'value'   => esc_html( $label ),
			'display' => esc_html( $label ),
		);
		return $item_data;
	}

	/**
	 * A customer-facing label for a match_reason. Rule names are internal, so they aren't shown.
	 *
	 * @param string $match_reason The API's match_reason.
	 */
	public static function reason_label( string $match_reason ): string {
		switch ( $match_reason ) {
			case 'MOST_SPECIFIC_RULE':
			case 'CUSTOMER_PRODUCT_GROUP_RULE':
			case 'CUSTOMER_LEVEL_RULE':
				return __( 'Your contract price', 'pricerules-for-woocommerce' );
			case 'CUSTOMER_GROUP_SKU_RULE':
			case 'CUSTOMER_GROUP_PRODUCT_GROUP_RULE':
			case 'CUSTOMER_GROUP_RULE':
				return __( 'Your customer group price', 'pricerules-for-woocommerce' );
			case 'LOWEST_PRICE_WINS':
				return __( 'Your best available price', 'pricerules-for-woocommerce' );
			default:
				return __( 'Business price', 'pricerules-for-woocommerce' );
		}
	}

	/**
	 * Mark this request as placing an order: the last-seen prices stay as they were.
	 */
	public function start_placing_order(): void {
		$this->placing_order = true;
	}

	/**
	 * Whether this request places an order.
	 */
	public function is_placing_order(): bool {
		return $this->placing_order;
	}

	/**
	 * The last totalled cart's lines.
	 *
	 * @return array<string, array{product: object, product_id: int, sku: string, quantity: int, wc_price: string, price: string, quote: PriceQuote|null}>
	 */
	public function lines(): array {
		return $this->lines;
	}

	/**
	 * One line of the last totalled cart, or null.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @return array{product: object, product_id: int, sku: string, quantity: int, wc_price: string, price: string, quote: PriceQuote|null}|null
	 */
	public function line( string $cart_item_key ): ?array {
		return $this->lines[ $cart_item_key ] ?? null;
	}

	/**
	 * The customer the cart was priced for ('' when PriceRules didn't apply).
	 */
	public function customer_id(): string {
		return $this->customer_id;
	}

	/**
	 * Whether PriceRules couldn't be reached for the last totalled cart.
	 */
	public function was_unavailable(): bool {
		return $this->unavailable;
	}

	/**
	 * Ask PriceRules again for every line, bypassing the cache (one request, no retry).
	 *
	 * @return array<int, PriceQuote>|null Product ID => quote, or null on failure.
	 */
	public function resolve_fresh(): ?array {
		return $this->provider->line_quotes( $this->customer_id, $this->api_lines(), true );
	}

	/**
	 * Forget the cached prices of the cart's lines, so the next view asks PriceRules again.
	 */
	public function forget_cached(): void {
		$this->provider->forget( $this->customer_id, $this->api_lines() );
	}

	/**
	 * Unit prices the customer last saw: cart item key => price.
	 *
	 * @return array<string, string>
	 */
	public function seen(): array {
		$session = $this->session();
		$seen    = $session ? $session->get( self::SEEN_SESSION_KEY ) : null;
		return is_array( $seen ) ? array_map( 'strval', $seen ) : array();
	}

	/**
	 * Product ID => SKU and quantity, for the API.
	 *
	 * @return array<int, array{sku: string, quantity: int}>
	 */
	private function api_lines(): array {
		$lines = array();
		foreach ( $this->lines as $line ) {
			if ( '' !== $line['sku'] ) {
				$lines[ $line['product_id'] ] = array(
					'sku'      => $line['sku'],
					'quantity' => $line['quantity'],
				);
			}
		}
		return $lines;
	}

	/**
	 * Quotes for the lines; the API is asked at most once per distinct cart in a request. More than
	 * Client::MAX_PRODUCTS SKUs: the client refuses (and logs), which counts as unavailable.
	 *
	 * @param string                                        $customer_id Customer.
	 * @param array<int, array{sku: string, quantity: int}> $lines       Lines.
	 * @return array<int, PriceQuote>|null
	 */
	private function quotes( string $customer_id, array $lines ): ?array {
		if ( ! $lines ) {
			return array();
		}
		$signature = (string) wp_json_encode( array( $customer_id, $lines ) );
		if ( null !== $this->memo && $this->memo[0] === $signature ) {
			return $this->memo[1];
		}
		$quotes     = $this->provider->line_quotes( $customer_id, $lines );
		$this->memo = array( $signature, $quotes );
		return $quotes;
	}

	/**
	 * Store the prices shown now as what the customer saw.
	 */
	private function remember_seen(): void {
		$session = $this->session();
		if ( ! $session ) {
			return;
		}
		$seen = array();
		foreach ( $this->lines as $key => $line ) {
			$seen[ $key ] = Client::format_price( (float) $line['price'] );
		}
		$session->set( self::SEEN_SESSION_KEY, $seen );
	}

	/**
	 * Drop the stored last-seen prices.
	 */
	private function forget_seen(): void {
		$session = $this->session();
		if ( $session && null !== $session->get( self::SEEN_SESSION_KEY ) ) {
			$session->set( self::SEEN_SESSION_KEY, null );
		}
	}

	/**
	 * WooCommerce's session, if there is one.
	 *
	 * @return \WC_Session|null
	 */
	private function session() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		return is_object( $wc ) && isset( $wc->session ) && is_object( $wc->session ) ? $wc->session : null;
	}
}
