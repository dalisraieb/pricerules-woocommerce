<?php
/**
 * CSV quoting and spreadsheet formula protection.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use PHPUnit\Framework\TestCase;
use PriceRules\WooCommerce\Export\Csv;
use PriceRules\WooCommerce\Tests\Support\ImportValidator;

class CsvTest extends TestCase {

	public function test_values_are_quoted_only_when_needed(): void {
		$this->assertSame( "a,b c,1.5\r\n", Csv::line( array( 'a', 'b c', '1.5' ) ) );
		$this->assertSame( "\"a,b\",\"say \"\"hi\"\"\",\"two\nlines\",\"cr\rlf\"\r\n", Csv::line( array( 'a,b', 'say "hi"', "two\nlines", "cr\rlf" ) ) );
		$this->assertSame( ",\r\n", Csv::line( array( '', '' ) ) );
	}

	public function test_lines_parse_back_to_the_same_values(): void {
		$values = array( 'x,y', '"', '""', "a\r\nb", ' padded ', 'Ü日本', ';', "\t" );
		$this->assertSame( array( $values ), ImportValidator::parse( Csv::line( $values ) ) );
	}

	public function test_free_text_that_looks_like_a_formula_gets_one_leading_space(): void {
		foreach ( array( '=1+1', '+33 1 23', '-5', '@SUM(A1)', "\tx", "\rx", "\nx" ) as $value ) {
			$this->assertSame( ' ' . $value, Csv::protect( $value ), $value );
			$this->assertFalse( Csv::starts_like_formula( Csv::protect( $value ) ) );
		}
		foreach ( array( '', 'Bolt', ' =already spaced', 'a=b', '50% off', "'quoted" ) as $value ) {
			$this->assertSame( $value, Csv::protect( $value ), $value );
		}
	}

	public function test_skus_and_codes_are_unsafe_when_they_start_with_equals_plus_or_at(): void {
		foreach ( array( '=A1', '+1', '@x', "\tA", "\rA", "\nA" ) as $value ) {
			$this->assertTrue( Csv::is_unsafe_identifier( $value ), $value );
		}
		foreach ( array( '', 'A=1', '-10-BLUE', '42', 'jane@example.test' ) as $value ) {
			$this->assertFalse( Csv::is_unsafe_identifier( $value ), $value );
		}
	}

	public function test_skus_and_codes_starting_with_a_dash_get_one_leading_space_others_are_unchanged(): void {
		$this->assertSame( ' -10-BLUE', Csv::protect( '-10-BLUE' ) );
		$this->assertSame( ' -5', Csv::protect( '-5' ) );
		foreach ( array( 'BOLT-M8', '10-BLUE', 'A-', '42', 'jane@example.test', 'acme', '' ) as $value ) {
			$this->assertSame( $value, Csv::protect( $value ), $value );
		}
	}

	public function test_protected_skus_and_codes_round_trip_through_the_parser(): void {
		$values = array( '-10-BLUE', '-5', 'BOLT-M8', '-a,b', '-say "hi"' );
		$line   = Csv::line( array_map( array( Csv::class, 'protect' ), $values ) );

		$this->assertSame( ' -10-BLUE, -5,BOLT-M8," -a,b"," -say ""hi"""' . Csv::EOL, $line );
		$parsed = ImportValidator::parse( $line )[0];
		foreach ( $parsed as $cell ) {
			$this->assertFalse( Csv::starts_like_formula( $cell ), $cell );
		}
		$this->assertSame( $values, array_map( 'trim', $parsed ) );
	}
}
