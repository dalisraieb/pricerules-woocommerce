<?php
/**
 * Why a product or customer was left out of an export file.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Skip reasons. One bad row makes PriceRules reject the whole file, so rows that would break the
 * import are left out and listed instead.
 */
final class Skip {

	public const NO_SKU          = 'no_sku';
	public const UNSAFE_SKU      = 'unsafe_sku';
	public const NO_PRICE        = 'no_price';
	public const PRICE_NOT_PLAIN = 'price_not_plain';
	public const PRICE_NEGATIVE  = 'price_negative';
	public const PRICE_TOO_LARGE = 'price_too_large';
	public const DUPLICATE_SKU   = 'duplicate_sku';

	public const NO_CODE        = 'no_code';
	public const UNSAFE_CODE    = 'unsafe_code';
	public const NO_NAME        = 'no_name';
	public const BAD_GROUP      = 'bad_group';
	public const DUPLICATE_CODE = 'duplicate_code';

	/**
	 * A reason as plain text for the owner.
	 *
	 * @param string $reason Reason.
	 */
	public static function label( string $reason ): string {
		switch ( $reason ) {
			case self::NO_SKU:
				return __( 'No SKU', 'pricerules-for-woocommerce' );
			case self::UNSAFE_SKU:
				return __( 'SKU starts with =, +, @, a tab or a line break (spreadsheet formula risk; SKUs are never changed)', 'pricerules-for-woocommerce' );
			case self::NO_PRICE:
				return __( 'No regular price', 'pricerules-for-woocommerce' );
			case self::PRICE_NOT_PLAIN:
				return __( 'Regular price is not a plain number in the database', 'pricerules-for-woocommerce' );
			case self::PRICE_NEGATIVE:
				return __( 'Regular price is below 0', 'pricerules-for-woocommerce' );
			case self::PRICE_TOO_LARGE:
				return __( 'Regular price has more than 8 digits before the decimal point', 'pricerules-for-woocommerce' );
			case self::DUPLICATE_SKU:
				return __( 'Same SKU as an earlier product (ignoring case); the first one is exported', 'pricerules-for-woocommerce' );
			case self::NO_CODE:
				return __( 'No customer code (the Customer ID setting gives nothing for this user)', 'pricerules-for-woocommerce' );
			case self::UNSAFE_CODE:
				return __( 'Customer code starts with =, +, @, a tab or a line break (spreadsheet formula risk; codes are never changed)', 'pricerules-for-woocommerce' );
			case self::NO_NAME:
				return __( 'No company name and no display name', 'pricerules-for-woocommerce' );
			case self::BAD_GROUP:
				return __( 'Group contains a comma or is longer than 80 characters', 'pricerules-for-woocommerce' );
			case self::DUPLICATE_CODE:
				return __( 'Same customer code as an earlier customer (ignoring case); the first one is exported', 'pricerules-for-woocommerce' );
		}
		return $reason;
	}
}
