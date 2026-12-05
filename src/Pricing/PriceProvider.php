<?php
/**
 * Prices for one customer, from the cache or the API.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Api\PriceQuote;
use PriceRules\WooCommerce\Diagnostics\ApiLog;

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
	 * @param string             $kind        How the call is shown in the call log (ApiLog::KIND_*).
	 * @return array<int, PriceQuote> Product ID => quote.
	 */
	public function quotes( string $customer_id, array $skus, int $quantity = 1, string $kind = ApiLog::KIND_RESOLVE ): array {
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

		$resolved = $this->client->resolve( $customer_id, $request, $kind );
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

	/**
	 * Quotes for cart lines, each at its own quantity, in at most one API request.
	 *
	 * Unlike quotes(), a failure is reported: null means the API was needed and gave no usable
	 * answer (error, timeout, pause after an error, more than Client::MAX_PRODUCTS SKUs).
	 *
	 * @param string                                        $customer_id PriceRules customer_id (never empty).
	 * @param array<int, array{sku: string, quantity: int}> $lines   Product ID => SKU and quantity (SKU never empty).
	 * @param bool                                          $fresh       Ask the API even for cached lines (the answer is cached).
	 * @return array<int, PriceQuote>|null Product ID => quote (lines the API didn't answer are absent), or null on failure.
	 */
	public function line_quotes( string $customer_id, array $lines, bool $fresh = false ): ?array {
		if ( '' === $customer_id || ! $lines ) {
			return array();
		}

		$quotes  = array();
		$missing = array();
		foreach ( $lines as $product_id => $line ) {
			$cached = $fresh ? null : $this->cache->get( $customer_id, $product_id, $line['sku'], $line['quantity'] );
			if ( null !== $cached ) {
				$quotes[ $product_id ] = $cached;
			} else {
				$missing[ $product_id ] = $line;
			}
		}

		if ( ! $missing ) {
			return $quotes;
		}

		$request = array();
		foreach ( $missing as $line ) {
			$request[ $line['sku'] ] = $line['quantity'];
		}

		$resolved = $this->client->resolve( $customer_id, $request );
		if ( null === $resolved ) {
			return null;
		}

		foreach ( $missing as $product_id => $line ) {
			if ( ! isset( $resolved[ $line['sku'] ] ) ) {
				continue;
			}
			$quotes[ $product_id ] = $resolved[ $line['sku'] ];
			$this->cache->set( $customer_id, $product_id, $line['sku'], $line['quantity'], $resolved[ $line['sku'] ] );
		}

		return $quotes;
	}

	/**
	 * Forget cached quotes for lines (so the next page view asks again).
	 *
	 * @param string                                        $customer_id Customer.
	 * @param array<int, array{sku: string, quantity: int}> $lines   Product ID => SKU and quantity.
	 */
	public function forget( string $customer_id, array $lines ): void {
		if ( '' === $customer_id ) {
			return;
		}
		foreach ( $lines as $product_id => $line ) {
			$this->cache->delete( $customer_id, $product_id, $line['sku'], $line['quantity'] );
		}
	}
}
