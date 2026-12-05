<?php
/**
 * Confirms prices when an order is placed.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Cart;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * When the customer places an order, ask PriceRules once more (bypassing the cache, one request,
 * no retry) and compare three prices per line: what the customer last saw, what the order is
 * about to charge, and what PriceRules says now. If any differs, the order is stopped with a
 * notice; it is never placed at a price the customer didn't see.
 *
 * If PriceRules can't answer at that moment, the "If PriceRules is unavailable at checkout"
 * setting decides: block the order (default), or use WooCommerce prices (which still stops the
 * order once if the customer was shown PriceRules prices, so the change is never silent).
 *
 * Classic checkout: woocommerce_checkout_process marks the request, the check runs on
 * woocommerce_after_checkout_validation. Block checkout (Store API): the POST /checkout request is
 * marked before its callback and the check runs while the Store API validates the cart
 * (woocommerce_store_api_cart_errors), right after the cart is totalled. That is before WooCommerce
 * compares the total the customer confirmed with the recalculated one (recent WooCommerce, e.g. 11.3), which
 * would otherwise stop the order first with "The order total changed from X to Y" when an outage
 * made the cart fall back to WooCommerce prices. woocommerce_store_api_checkout_update_order_meta
 * (before payment) stays as a second check point; the result is computed once per request.
 */
class CheckoutGuard {

	public const ERROR_UNAVAILABLE   = 'pricerules_wc_unavailable';
	public const ERROR_PRICE_CHANGED = 'pricerules_wc_price_changed';

	/**
	 * Problems found for this request: code => messages. Null until checked (checked once).
	 *
	 * @var array<string, string[]>|null
	 */
	private ?array $problems = null;

	/**
	 * Constructor.
	 *
	 * @param CartPricing $cart     Cart pricing.
	 * @param Settings    $settings Settings.
	 * @param Logger      $logger   Logger.
	 */
	public function __construct( private CartPricing $cart, private Settings $settings, private Logger $logger ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_process', array( $this->cart, 'start_placing_order' ), 0 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 20, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'mark_store_api_checkout' ), 10, 3 );
		add_action( 'woocommerce_store_api_cart_errors', array( $this, 'validate_store_api_cart' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'validate_store_api' ), 20 );
	}

	/**
	 * Block checkout, while the Store API validates the cart: add the problems to its cart errors
	 * (it then answers 409 and no order is created). Only when this request places an order.
	 *
	 * @param \WP_Error $errors Cart errors.
	 * @param \WC_Cart  $cart   The cart (unused).
	 */
	public function validate_store_api_cart( $errors, $cart = null ): void {
		unset( $cart );
		if ( ! $this->cart->is_placing_order() || ! is_object( $errors ) ) {
			return;
		}
		foreach ( $this->problems() as $code => $messages ) {
			foreach ( $messages as $message ) {
				$errors->add( $code, $message );
			}
		}
	}

	/**
	 * Classic checkout: add the problems to WooCommerce's checkout errors.
	 *
	 * @param array<string, mixed> $data   Posted data.
	 * @param \WP_Error            $errors Errors.
	 */
	public function validate_classic( $data, $errors ): void {
		unset( $data );
		$problems = $this->problems();
		if ( ! $problems || ! is_object( $errors ) ) {
			return;
		}
		foreach ( $problems as $code => $messages ) {
			foreach ( $messages as $message ) {
				$errors->add( $code, $message );
			}
		}
		// Ask the checkout page to recalculate, so the customer sees the current prices.
		if ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->session ) && is_object( WC()->session ) ) {
			WC()->session->set( 'refresh_totals', true );
		}
	}

	/**
	 * Filter for rest_request_before_callbacks: marks a Store API order placement (before the cart is totalled).
	 *
	 * @param mixed            $response Response so far (returned unchanged).
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function mark_store_api_checkout( $response, $handler, $request ) {
		unset( $handler );
		if ( is_object( $request ) && method_exists( $request, 'get_method' ) && 'POST' === strtoupper( (string) $request->get_method() )
			&& 1 === preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', (string) $request->get_route() ) ) {
			$this->cart->start_placing_order();
		}
		return $response;
	}

	/**
	 * Block checkout: stop the order with a Store API error.
	 *
	 * @param \WC_Order $order The draft order (unused).
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a price can't be confirmed.
	 * @throws \RuntimeException Same, if the Store API classes aren't loaded.
	 */
	public function validate_store_api( $order ): void {
		unset( $order );
		$problems = $this->problems();
		if ( ! $problems ) {
			return;
		}
		$code    = (string) array_key_first( $problems );
		$message = implode( ' ', array_merge( ...array_values( $problems ) ) );
		// Plain text returned as JSON by the Store API, not printed as HTML.
		if ( class_exists( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( $code, $message, 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * What stops this order: code => messages. Empty when the order may be placed. Checked once per request.
	 *
	 * @return array<string, string[]>
	 */
	public function problems(): array {
		if ( null !== $this->problems ) {
			return $this->problems;
		}
		$this->problems = array();

		$lines = $this->cart->lines();
		if ( '' === $this->cart->customer_id() || ! $lines ) {
			// PriceRules doesn't apply to this cart: WooCommerce's prices, nothing to confirm.
			return $this->problems;
		}

		$block = Settings::CHECKOUT_BLOCK === $this->settings->checkout_fallback();

		// Block mode: an outage is reported as such, never as a price change. If the cart couldn't be
		// priced for this order it now holds WooCommerce prices, and comparing them would only produce
		// "price changed" messages: say PriceRules is unavailable, without asking again.
		$fresh = $block && $this->cart->was_unavailable() ? null : $this->cart->resolve_fresh();
		if ( null === $fresh ) {
			if ( $block ) {
				$this->logger->warning( 'PriceRules unavailable while an order was placed; order stopped (setting: block checkout).' );
				$this->problems[ self::ERROR_UNAVAILABLE ][] = self::unavailable_message();
				return $this->problems;
			}
			$this->logger->warning( 'PriceRules unavailable while an order was placed; WooCommerce prices used (setting: use WooCommerce prices).' );
			// Show WooCommerce prices from now on, so the customer can confirm them.
			$this->cart->forget_cached();
		}

		$seen = $this->cart->seen();
		foreach ( $lines as $key => $line ) {
			$quote    = is_array( $fresh ) && '' !== $line['sku'] ? ( $fresh[ $line['product_id'] ] ?? null ) : null;
			$expected = self::normalize( $this->cart->effective_price( $line['product'], $line['wc_price'], $quote ) );
			$charged  = self::normalize( $line['price'] );
			$shown    = isset( $seen[ $key ] ) ? self::normalize( $seen[ $key ] ) : $charged;

			if ( $expected === $charged && $expected === $shown ) {
				continue;
			}

			$this->logger->info(
				'A price changed between the cart and the order; order stopped.',
				array(
					'product_id' => $line['product_id'],
					'shown'      => $shown,
					'charged'    => $charged,
					'current'    => $expected,
				)
			);
			$this->problems[ self::ERROR_PRICE_CHANGED ][] = sprintf(
				/* translators: 1: product name, 2: price shown before, 3: current price */
				__( 'The price of %1$s has changed from %2$s to %3$s. Your order has not been placed: please check your order and place it again.', 'pricerules-for-woocommerce' ),
				wp_strip_all_tags( (string) $line['product']->get_name() ),
				self::money( $shown ),
				self::money( $expected )
			);
		}

		return $this->problems;
	}

	/**
	 * The message when prices can't be confirmed (block mode).
	 */
	public static function unavailable_message(): string {
		return __( 'We couldn\'t confirm your prices right now, so your order has not been placed. Please try again in a few minutes.', 'pricerules-for-woocommerce' );
	}

	/**
	 * A price string compared as a number (up to 4 decimals).
	 *
	 * @param string $price Price.
	 */
	private static function normalize( string $price ): string {
		return Client::format_price( (float) $price );
	}

	/**
	 * A price as plain text in the store's format.
	 *
	 * @param string $price Price.
	 */
	private static function money( string $price ): string {
		if ( ! function_exists( 'wc_price' ) ) {
			return $price;
		}
		return html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $price ) ), ENT_QUOTES, 'UTF-8' );
	}
}
