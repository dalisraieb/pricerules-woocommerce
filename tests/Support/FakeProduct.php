<?php
/**
 * A stand-in for WC_Product that records any attempt to change it.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Support;

use LogicException;

/**
 * Read-only product. Every setter or save() is recorded and throws: the plugin must never call one.
 */
class FakeProduct {

	/**
	 * Names of write methods that were called.
	 *
	 * @var string[]
	 */
	public static array $writes = array();

	/**
	 * Constructor.
	 *
	 * @param int    $id       ID.
	 * @param string $sku      SKU.
	 * @param string $price    WooCommerce price.
	 * @param int[]  $children Child IDs.
	 */
	public function __construct(
		private int $id,
		private string $sku,
		private string $price = '10',
		private array $children = array()
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_sku(): string {
		return $this->sku;
	}

	public function get_children(): array {
		return $this->children;
	}

	/**
	 * Like WC_Product::get_price(): the stored price passed through the price filter.
	 */
	public function get_price() {
		return apply_filters( 'woocommerce_product_get_price', $this->price, $this );
	}

	/**
	 * Any write fails loudly.
	 *
	 * @param string $name Method.
	 * @param array  $args Arguments.
	 */
	public function __call( string $name, array $args ) {
		if ( 'save' === $name || str_starts_with( $name, 'set_' ) || str_contains( $name, 'meta' ) ) {
			self::$writes[] = $name;
			throw new LogicException( "Product write attempted: {$name}" );
		}
		throw new LogicException( "Unexpected product method: {$name}" );
	}
}
