<?php
/**
 * CSV lines as PriceRules imports them.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * UTF-8, comma delimiter, CRLF line ends. A value is wrapped in double quotes only when it contains
 * a comma, a double quote or a line break; a quote inside is doubled.
 */
final class Csv {

	/** UTF-8 byte-order mark (PriceRules accepts it; Excel needs it to read UTF-8). */
	public const BOM = "\xEF\xBB\xBF";

	public const EOL = "\r\n";

	/**
	 * Characters that make a spreadsheet read a cell as a formula when they come first.
	 */
	private const FORMULA_START = array( '=', '+', '-', '@', "\t", "\r", "\n" );

	/**
	 * One CSV line, with its line end.
	 *
	 * @param array<int, string> $values Values.
	 */
	public static function line( array $values ): string {
		return implode( ',', array_map( array( self::class, 'field' ), $values ) ) . self::EOL;
	}

	/**
	 * One value, quoted when needed.
	 *
	 * @param string $value Value.
	 */
	public static function field( string $value ): string {
		if ( strpbrk( $value, ",\"\r\n" ) === false ) {
			return $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * Whether a value starts with a character that makes a spreadsheet run it as a formula
	 * (= + - @ tab or a line break).
	 *
	 * @param string $value Value.
	 */
	public static function starts_like_formula( string $value ): bool {
		return '' !== $value && in_array( $value[0], self::FORMULA_START, true );
	}

	/**
	 * Whether a SKU or customer code must be skipped: it starts with = + @, a tab or a line break.
	 * Those rows are left out and reported. A leading "-" is allowed (SKUs such as "-10-BLUE"
	 * exist): protect() writes it with one space in front, which PriceRules' import removes from
	 * SKU and customer code values, so the imported value is unchanged.
	 *
	 * @param string $value SKU or customer code.
	 */
	public static function is_unsafe_identifier( string $value ): bool {
		return '' !== $value && in_array( $value[0], array( '=', '+', '@', "\t", "\r", "\n" ), true );
	}

	/**
	 * A value made safe to open in a spreadsheet: when it starts with = + - @, a tab or a line
	 * break, one space is put in front. Spreadsheets then read the cell as text, and PriceRules
	 * trims spaces around values before saving, so the imported value is unchanged. Any other
	 * value is returned as it is. Every value of a file or report goes through it: names,
	 * categories and groups, and SKUs and customer codes (which can only start with "-" here:
	 * is_unsafe_identifier() skipped the rest).
	 *
	 * @param string $value Value.
	 */
	public static function protect( string $value ): string {
		return self::starts_like_formula( $value ) ? ' ' . $value : $value;
	}
}
