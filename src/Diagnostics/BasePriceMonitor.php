<?php
/**
 * Notices PriceRules base prices that differ from WooCommerce regular prices.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Diagnostics;

use PriceRules\WooCommerce\Api\PriceQuote;

defined( 'ABSPATH' ) || exit;

/**
 * Every resolve answer carries the SKU's base_price in PriceRules. When it differs from the
 * product's WooCommerce regular price, the two catalogues disagree: a percent or amount-off rule is
 * then computed from a price the store doesn't show, and a product without a rule keeps a price
 * PriceRules doesn't know.
 *
 * Only products the storefront priced are compared (no extra API call, nothing counted). Comparisons
 * are collected during the request and written once at shutdown, and only when the list changes.
 * A product drops off the list once it is seen matching, or when the list is shown and the
 * WooCommerce regular price now matches.
 */
class BasePriceMonitor {

	public const TRANSIENT   = 'pricerules_wc_base_price_mismatches';
	public const MAX_ENTRIES = 50;
	public const TTL         = 30 * 86400;

	/**
	 * Comparisons made in this request: product ID => mismatch entry, or null when the prices match.
	 *
	 * @var array<int, array{product_id: int, edit_id: int, name: string, sku: string, base_price: string, regular_price: string, time: int}|null>
	 */
	private array $pending = array();

	/**
	 * Compare a product's regular price with the base price PriceRules returned for its SKU.
	 *
	 * @param \WC_Product $product Product (read with the 'edit' context: no filter runs).
	 * @param PriceQuote  $quote   PriceRules' answer for its SKU.
	 */
	public function observe( $product, PriceQuote $quote ): void {
		if ( null === $quote->base_price || ! is_object( $product ) || ! method_exists( $product, 'get_regular_price' ) ) {
			return;
		}
		$regular = $product->get_regular_price( 'edit' );
		if ( ! is_numeric( $regular ) ) {
			// Variable parents and products without a regular price: nothing to compare.
			return;
		}

		$product_id = (int) $product->get_id();
		if ( self::same( (string) $regular, $quote->base_price ) ) {
			$this->pending[ $product_id ] = null;
			return;
		}

		$parent_id                    = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
		$this->pending[ $product_id ] = array(
			'product_id'    => $product_id,
			'edit_id'       => $parent_id > 0 ? $parent_id : $product_id,
			'name'          => wp_strip_all_tags( (string) $product->get_name() ),
			'sku'           => (string) $product->get_sku(),
			'base_price'    => $quote->base_price,
			'regular_price' => (string) $regular,
			'time'          => time(),
		);
	}

	/**
	 * Write this request's comparisons (on shutdown). Nothing is written when nothing changed.
	 */
	public function flush(): void {
		if ( ! $this->pending ) {
			return;
		}
		$stored  = $this->stored();
		$changed = false;
		foreach ( $this->pending as $product_id => $entry ) {
			if ( null === $entry ) {
				if ( isset( $stored[ $product_id ] ) ) {
					unset( $stored[ $product_id ] );
					$changed = true;
				}
				continue;
			}
			$previous = $stored[ $product_id ] ?? null;
			if ( null !== $previous && $previous['base_price'] === $entry['base_price'] && $previous['regular_price'] === $entry['regular_price'] ) {
				continue;
			}
			$stored[ $product_id ] = $entry;
			$changed               = true;
		}
		$this->pending = array();

		if ( ! $changed ) {
			return;
		}
		// Newest first, at most MAX_ENTRIES.
		uasort( $stored, static fn( $a, $b ) => $b['time'] <=> $a['time'] );
		$stored = array_slice( $stored, 0, self::MAX_ENTRIES, true );
		if ( $stored ) {
			set_transient( self::TRANSIENT, $stored, self::TTL );
		} else {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Products whose base prices differ, newest first. Entries whose WooCommerce regular price now
	 * matches (or whose product is gone) are left out.
	 *
	 * @return array<int, array{product_id: int, edit_id: int, name: string, sku: string, base_price: string, regular_price: string, time: int}>
	 */
	public function mismatches(): array {
		$result = array();
		foreach ( $this->stored() as $product_id => $entry ) {
			if ( function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $product_id );
				if ( ! $product ) {
					continue;
				}
				$regular = $product->get_regular_price( 'edit' );
				if ( ! is_numeric( $regular ) || self::same( (string) $regular, $entry['base_price'] ) ) {
					continue;
				}
				$entry['regular_price'] = (string) $regular;
			}
			$result[] = $entry;
		}
		return $result;
	}

	/**
	 * Whether two prices are equal to 4 decimals (the API's precision).
	 *
	 * @param string $a Price.
	 * @param string $b Price.
	 */
	private static function same( string $a, string $b ): bool {
		return round( (float) $a, 4 ) === round( (float) $b, 4 );
	}

	/**
	 * The stored list: product ID => entry.
	 *
	 * @return array<int, array{product_id: int, edit_id: int, name: string, sku: string, base_price: string, regular_price: string, time: int}>
	 */
	private function stored(): array {
		$stored = get_transient( self::TRANSIENT );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$result = array();
		foreach ( $stored as $product_id => $entry ) {
			if ( is_array( $entry ) && isset( $entry['base_price'], $entry['regular_price'], $entry['sku'] ) ) {
				$result[ (int) $product_id ] = array(
					'product_id'    => (int) $product_id,
					'edit_id'       => (int) ( $entry['edit_id'] ?? $product_id ),
					'name'          => (string) ( $entry['name'] ?? '' ),
					'sku'           => (string) $entry['sku'],
					'base_price'    => (string) $entry['base_price'],
					'regular_price' => (string) $entry['regular_price'],
					'time'          => (int) ( $entry['time'] ?? 0 ),
				);
			}
		}
		return $result;
	}
}
