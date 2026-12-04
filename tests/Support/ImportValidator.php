<?php
/**
 * The PriceRules import rules (https://pricerules.app/docs/imports), applied to a whole file.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Support;

/**
 * Checks a generated file the way the import does: one problem anywhere rejects the whole file.
 * Stricter than the import where the export promises more (exact header, plain base_price).
 *
 * - UTF-8 (a BOM is fine), comma delimiter, double quotes around values with a comma, quote or
 *   line break, a quote inside doubled. Every line has as many values as the header.
 * - Values are trimmed before they are checked (as the import does); blank lines are skipped.
 * - products.csv: header sku,name,base_price,category,group. sku required, unique ignoring case;
 *   name not blank; base_price a plain number >= 0 with "." as decimal point, no thousand
 *   separator or currency, at most 8 digits before the point and 4 after.
 * - customers.csv: header code,name,country,group. code required, unique ignoring case; name not
 *   blank; country free text.
 * - group (both): at most 80 characters, no comma.
 */
final class ImportValidator {

	public const HEADERS = array(
		'products'  => array( 'sku', 'name', 'base_price', 'category', 'group' ),
		'customers' => array( 'code', 'name', 'country', 'group' ),
	);

	/**
	 * Every problem in a file ([] = the import accepts it).
	 *
	 * @param string $kind "products" or "customers".
	 * @param string $csv  File contents.
	 * @return string[]
	 */
	public static function errors( string $kind, string $csv ): array {
		if ( ! mb_check_encoding( $csv, 'UTF-8' ) ) {
			return array( 'not UTF-8' );
		}
		try {
			$rows = self::parse( $csv );
		} catch ( \UnexpectedValueException $e ) {
			return array( $e->getMessage() );
		}
		if ( array() === $rows ) {
			return array( 'empty file' );
		}

		$errors = array();
		$header = array_shift( $rows );
		if ( self::HEADERS[ $kind ] !== $header ) {
			$errors[] = 'header is "' . implode( ',', $header ) . '"';
			return $errors;
		}
		$key  = 'products' === $kind ? 'sku' : 'code';
		$seen = array();
		foreach ( $rows as $line => $values ) {
			$at = 'line ' . ( $line + 2 ) . ': ';
			if ( array( '' ) === array_map( 'trim', array_unique( $values ) ) ) {
				continue; // A blank line.
			}
			if ( count( $values ) !== count( $header ) ) {
				$errors[] = $at . count( $values ) . ' values for ' . count( $header ) . ' columns';
				continue;
			}
			$row = array_combine( $header, array_map( 'trim', $values ) );

			if ( '' === $row[ $key ] ) {
				$errors[] = $at . $key . ' is blank';
			} else {
				$folded = mb_strtolower( $row[ $key ], 'UTF-8' );
				if ( isset( $seen[ $folded ] ) ) {
					$errors[] = $at . $key . ' "' . $row[ $key ] . '" repeats line ' . $seen[ $folded ];
				}
				$seen[ $folded ] ??= $line + 2;
			}
			if ( '' === $row['name'] ) {
				$errors[] = $at . 'name is blank';
			}
			if ( 'products' === $kind && 1 !== preg_match( '/^\d{1,8}(\.\d{1,4})?$/', $row['base_price'] ) ) {
				$errors[] = $at . 'base_price "' . $row['base_price'] . '" is not a plain number';
			}
			if ( str_contains( $row['group'], ',' ) || mb_strlen( $row['group'], 'UTF-8' ) > 80 ) {
				$errors[] = $at . 'group "' . $row['group'] . '" has a comma or is over 80 characters';
			}
		}
		return $errors;
	}

	/**
	 * The file's values as the import reads them (trimmed), by line, without the header.
	 *
	 * @param string $csv File contents.
	 * @return array<int, array<string, string>>
	 */
	public static function records( string $csv ): array {
		$rows   = self::parse( $csv );
		$header = array_shift( $rows );
		return array_map( static fn( array $values ): array => array_combine( $header, array_map( 'trim', $values ) ), $rows );
	}

	/**
	 * Strict CSV parsing: BOM removed, comma delimiter, RFC 4180 quoting, CRLF or LF.
	 *
	 * @param string $csv File contents.
	 * @return array<int, string[]>
	 * @throws \UnexpectedValueException On malformed quoting.
	 */
	public static function parse( string $csv ): array {
		if ( str_starts_with( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		$rows   = array();
		$row    = array();
		$field  = '';
		$quoted = false;
		$was_q  = false;
		$length = strlen( $csv );
		for ( $i = 0; $i < $length; $i++ ) {
			$c = $csv[ $i ];
			if ( $quoted ) {
				if ( '"' === $c ) {
					if ( $i + 1 < $length && '"' === $csv[ $i + 1 ] ) {
						$field .= '"';
						++$i;
					} else {
						$quoted = false;
					}
				} else {
					$field .= $c;
				}
				continue;
			}
			if ( '"' === $c ) {
				if ( '' !== $field || $was_q ) {
					throw new \UnexpectedValueException( 'line ' . ( count( $rows ) + 1 ) . ': stray quote' );
				}
				$quoted = true;
				$was_q  = true;
			} elseif ( ',' === $c ) {
				$row[] = $field;
				$field = '';
				$was_q = false;
			} elseif ( "\r" === $c || "\n" === $c ) {
				if ( "\r" === $c && ( $i + 1 >= $length || "\n" !== $csv[ $i + 1 ] ) ) {
					throw new \UnexpectedValueException( 'line ' . ( count( $rows ) + 1 ) . ': bare CR' );
				}
				if ( "\r" === $c ) {
					++$i;
				}
				$row[]  = $field;
				$rows[] = $row;
				$row    = array();
				$field  = '';
				$was_q  = false;
			} else {
				if ( $was_q ) {
					throw new \UnexpectedValueException( 'line ' . ( count( $rows ) + 1 ) . ': text after a closing quote' );
				}
				$field .= $c;
			}
		}
		if ( $quoted ) {
			throw new \UnexpectedValueException( 'unclosed quote' );
		}
		if ( '' !== $field || array() !== $row ) {
			$row[]  = $field;
			$rows[] = $row;
		}
		return $rows;
	}
}
