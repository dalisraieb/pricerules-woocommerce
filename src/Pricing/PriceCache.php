<?php
/**
 * Short-lived cache of resolved prices.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use InvalidArgumentException;
use PriceRules\WooCommerce\Api\PriceQuote;

defined( 'ABSPATH' ) || exit;

/**
 * One entry per customer + product + quantity, stored as a transient. The key always includes the
 * customer: building a key without one throws, so one customer's price can never be served to another.
 */
class PriceCache {

	public const PREFIX = 'pricerules_wc_p_';

	/**
	 * Constructor.
	 *
	 * @param string $scope Separates caches of different API keys and currencies.
	 * @param int    $ttl   Seconds an entry lives.
	 */
	public function __construct( private string $scope, private int $ttl ) {}

	/**
	 * The cache key.
	 *
	 * @param string $customer_id PriceRules customer_id (required).
	 * @param int    $product_id  Product or variation ID.
	 * @param string $sku         The SKU sent to PriceRules.
	 * @param int    $quantity    Quantity priced.
	 * @throws InvalidArgumentException When the customer is empty.
	 */
	public function key( string $customer_id, int $product_id, string $sku, int $quantity ): string {
		if ( '' === trim( $customer_id ) ) {
			throw new InvalidArgumentException( 'A price cache key needs a customer.' );
		}
		// Transient names are limited to 172 characters: hash the parts.
		$parts = wp_json_encode( array( $this->scope, $customer_id, $product_id, $sku, $quantity ) );
		return self::PREFIX . hash( 'sha256', (string) $parts );
	}

	/**
	 * A cached quote, or null.
	 *
	 * @param string $customer_id Customer.
	 * @param int    $product_id  Product ID.
	 * @param string $sku         SKU.
	 * @param int    $quantity    Quantity.
	 */
	public function get( string $customer_id, int $product_id, string $sku, int $quantity ): ?PriceQuote {
		$value = get_transient( $this->key( $customer_id, $product_id, $sku, $quantity ) );
		return false === $value ? null : PriceQuote::from_array( $value );
	}

	/**
	 * Store a quote (including "no price" answers, so they aren't asked again).
	 *
	 * @param string     $customer_id Customer.
	 * @param int        $product_id  Product ID.
	 * @param string     $sku         SKU.
	 * @param int        $quantity    Quantity.
	 * @param PriceQuote $quote       Quote.
	 */
	public function set( string $customer_id, int $product_id, string $sku, int $quantity, PriceQuote $quote ): void {
		set_transient( $this->key( $customer_id, $product_id, $sku, $quantity ), $quote->to_array(), $this->ttl );
	}

	/**
	 * Forget a quote.
	 *
	 * @param string $customer_id Customer.
	 * @param int    $product_id  Product ID.
	 * @param string $sku         SKU.
	 * @param int    $quantity    Quantity.
	 */
	public function delete( string $customer_id, int $product_id, string $sku, int $quantity ): void {
		delete_transient( $this->key( $customer_id, $product_id, $sku, $quantity ) );
	}
}
