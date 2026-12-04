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
	 * Active WooCommerce sale price ('' = not on sale). Set by tests.
	 *
	 * @var string
	 */
	public string $sale_price = '';

	/**
	 * Like WC_Product::get_price(): the stored price passed through the price filter ('view'),
	 * or the stored price ('edit').
	 *
	 * @param string $context Context.
	 */
	public function get_price( $context = 'view' ) {
		if ( 'edit' === $context ) {
			return $this->price;
		}
		return apply_filters( 'woocommerce_product_get_price', $this->price, $this );
	}

	/**
	 * Stored regular price (null = the price given to the constructor). Set by tests.
	 *
	 * @var string|null
	 */
	public ?string $regular_price = null;

	/**
	 * Parent ID (variations). Set by tests.
	 *
	 * @var int
	 */
	public int $parent_id = 0;

	public function get_regular_price( $context = 'view' ): string {
		return $this->regular_price ?? $this->price;
	}

	public function get_parent_id(): int {
		return $this->parent_id;
	}

	/**
	 * Name (null = "Product <sku>"). Set by tests.
	 *
	 * @var string|null
	 */
	public ?string $name = null;

	/**
	 * Product type. Set by tests.
	 *
	 * @var string
	 */
	public string $type = 'simple';

	/**
	 * Category term IDs. Set by tests.
	 *
	 * @var int[]
	 */
	public array $category_ids = array();

	public function get_name( $context = 'view' ): string {
		return $this->name ?? 'Product ' . $this->sku;
	}

	public function is_type( $type ): bool {
		return in_array( $this->type, (array) $type, true );
	}

	public function get_category_ids( $context = 'view' ): array {
		return $this->category_ids;
	}

	public function is_on_sale( $context = 'view' ): bool {
		return '' !== $this->sale_price;
	}

	public function get_sale_price( $context = 'view' ): string {
		return $this->sale_price;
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
