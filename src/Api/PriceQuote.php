<?php
/**
 * One resolved line.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * What PriceRules answered for one SKU: a price to show, or none (keep WooCommerce's).
 */
final class PriceQuote {

	/**
	 * Constructor.
	 *
	 * @param string|null $price        The unit price to apply, as a decimal string, or null to keep WooCommerce's price.
	 * @param string      $match_reason The API's match_reason (or CUSTOMER_NOT_FOUND).
	 * @param string|null $rule_name    The applied rule's name, if any.
	 * @param string|null $base_price   PriceRules' base_price for the SKU, as a decimal string, or null when unknown.
	 */
	public function __construct(
		public readonly ?string $price,
		public readonly string $match_reason,
		public readonly ?string $rule_name = null,
		public readonly ?string $base_price = null
	) {}

	/**
	 * Whether a PriceRules price applies.
	 */
	public function has_price(): bool {
		return null !== $this->price;
	}

	/**
	 * For the cache.
	 *
	 * @return array{p: string|null, m: string, r: string|null, b: string|null}
	 */
	public function to_array(): array {
		return array(
			'p' => $this->price,
			'm' => $this->match_reason,
			'r' => $this->rule_name,
			'b' => $this->base_price,
		);
	}

	/**
	 * From the cache; null when the stored value isn't one of ours.
	 *
	 * @param mixed $value Stored value.
	 */
	public static function from_array( $value ): ?self {
		if ( ! is_array( $value ) || ! array_key_exists( 'p', $value ) || ! isset( $value['m'] ) || ! is_string( $value['m'] ) ) {
			return null;
		}
		$price = $value['p'];
		if ( null !== $price && ( ! is_string( $price ) || ! is_numeric( $price ) ) ) {
			return null;
		}
		$rule = isset( $value['r'] ) && is_string( $value['r'] ) ? $value['r'] : null;
		// Entries cached before base prices were kept have no 'b'.
		$base = isset( $value['b'] ) && is_string( $value['b'] ) && is_numeric( $value['b'] ) ? $value['b'] : null;
		return new self( $price, $value['m'], $rule, $base );
	}
}
