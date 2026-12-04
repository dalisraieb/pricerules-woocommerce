<?php
/**
 * A WooCommerce regular price as a PriceRules base_price.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce stores prices as plain numbers with "." as the decimal point, whatever the store's
 * display settings ("," decimal, "." thousands, 3 decimals…). That stored value is what WooCommerce
 * charges, so it is exported as it is: never the formatted display price, never a currency symbol,
 * no thousand separator. Only more than 4 decimals are rounded (half up), as the import would.
 *
 * A stored value that is not a plain number (for example "12,50" written by another import) is
 * not guessed at: the product is skipped and reported, to be fixed in WooCommerce.
 */
final class BasePrice {

	public const MAX_INTEGER_DIGITS = 8;
	public const MAX_DECIMALS       = 4;

	public const OK        = 'ok';
	public const MISSING   = 'missing';
	public const NOT_PLAIN = 'not_plain';
	public const NEGATIVE  = 'negative';
	public const TOO_LARGE = 'too_large';

	/**
	 * The base_price for a stored regular price.
	 *
	 * @param mixed $raw Stored regular price (WC_Product::get_regular_price( 'edit' )).
	 * @return array{0: string, 1: string} [status, base_price ('' unless OK)].
	 */
	public static function from_stored( $raw ): array {
		if ( is_int( $raw ) ) {
			$raw = (string) $raw;
		}
		if ( ! is_string( $raw ) ) {
			return array( self::MISSING, '' );
		}
		$value = trim( $raw );
		if ( '' === $value ) {
			return array( self::MISSING, '' );
		}
		if ( 1 === preg_match( '/^-\s*(\d+(\.\d*)?|\.\d+)$/', $value ) ) {
			return array( self::NEGATIVE, '' );
		}
		if ( 1 !== preg_match( '/^(\d*)(?:\.(\d*))?$/', $value, $parts ) || '' === $parts[1] . ( $parts[2] ?? '' ) ) {
			return array( self::NOT_PLAIN, '' );
		}

		$integer  = ltrim( $parts[1], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$decimals = $parts[2] ?? '';

		if ( strlen( $decimals ) > self::MAX_DECIMALS ) {
			list( $integer, $decimals ) = self::round_half_up( $integer, $decimals );
		}
		if ( strlen( $integer ) > self::MAX_INTEGER_DIGITS ) {
			return array( self::TOO_LARGE, '' );
		}

		return array( self::OK, '' === $decimals ? $integer : $integer . '.' . $decimals );
	}

	/**
	 * Round to MAX_DECIMALS on the digits themselves (no float), half up.
	 *
	 * @param string $integer  Integer digits.
	 * @param string $decimals Decimal digits (more than MAX_DECIMALS).
	 * @return array{0: string, 1: string}
	 */
	private static function round_half_up( string $integer, string $decimals ): array {
		$round_up = (int) $decimals[ self::MAX_DECIMALS ] >= 5;
		$digits   = $integer . substr( $decimals, 0, self::MAX_DECIMALS );
		if ( $round_up ) {
			$i = strlen( $digits ) - 1;
			while ( $i >= 0 && '9' === $digits[ $i ] ) {
				$digits[ $i ] = '0';
				--$i;
			}
			$digits = $i < 0 ? '1' . $digits : substr_replace( $digits, (string) ( (int) $digits[ $i ] + 1 ), $i, 1 );
		}
		return array(
			substr( $digits, 0, -self::MAX_DECIMALS ),
			substr( $digits, -self::MAX_DECIMALS ),
		);
	}
}
