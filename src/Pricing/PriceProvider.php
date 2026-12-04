<?php
/**
 * Prices for one customer, from the cache or the API.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Api\PriceQuote;

defined( 'ABSPATH' ) || exit;

/**
 * Looks each product up in the cache, then asks the API once for the rest.
 */
class PriceProvider {

	/**
	 * Constructor.
	 *
	 * @param Client     $client API client.
	 * @param PriceCache $cache  Cache.
	 */
	public function __construct( private Client $client, private PriceCache $cache ) {}

	/**
	 * Quotes for products, for one customer, at one quantity.
	 *
	 * Products the API couldn't price (error, timeout, unknown SKU, no rule) get no entry, or an
	 * entry without a price: either way WooCommerce's price stays.
	 *
	 * @param string             $customer_id PriceRules customer_id (never empty).
	 * @param array<int, string> $skus        Product ID => SKU (SKU never empty).
	 * @param int                $quantity    Quantity to price.
	 * @return array<int, PriceQuote> Product ID => quote.
	 */
	public function quotes( string $customer_id, array $skus, int $quantity = 1 ): array {
		if ( '' === $customer_id || ! $skus ) {
			return array();
		}

		$quotes  = array();
		$missing = array();
		foreach ( $skus as $product_id => $sku ) {
			$cached = $this->cache->get( $customer_id, $product_id, $sku, $quantity );
			if ( null !== $cached ) {
				$quotes[ $product_id ] = $cached;
			} else {
				$missing[ $product_id ] = $sku;
			}
		}

		if ( ! $missing ) {
			return $quotes;
		}

		$request = array();
		foreach ( $missing as $sku ) {
			$request[ $sku ] = $quantity;
		}

		$resolved = $this->client->resolve( $customer_id, $request );
		if ( null === $resolved ) {
			// Failure: nothing is cached, WooCommerce's prices stay for the missing products.
			return $quotes;
		}

		foreach ( $missing as $product_id => $sku ) {
			if ( ! isset( $resolved[ $sku ] ) ) {
				continue;
			}
			$quotes[ $product_id ] = $resolved[ $sku ];
			$this->cache->set( $customer_id, $product_id, $sku, $quantity, $resolved[ $sku ] );
		}

		return $quotes;
	}
}
