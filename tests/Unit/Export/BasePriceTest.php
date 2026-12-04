<?php
/**
 * Stored regular price → base_price.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use PHPUnit\Framework\TestCase;
use PriceRules\WooCommerce\Export\BasePrice;

class BasePriceTest extends TestCase {

	public static function prices(): array {
		return array(
			'integer'                        => array( '1750', BasePrice::OK, '1750' ),
			'two decimals kept as stored'    => array( '1750.00', BasePrice::OK, '1750.00' ),
			'one decimal'                    => array( '16.5', BasePrice::OK, '16.5' ),
			'three decimals'                 => array( '12.345', BasePrice::OK, '12.345' ),
			'four decimals'                  => array( '0.0001', BasePrice::OK, '0.0001' ),
			'five decimals round down'       => array( '2.12344', BasePrice::OK, '2.1234' ),
			'five decimals round up'         => array( '2.12345', BasePrice::OK, '2.1235' ),
			'rounding carries'               => array( '9.99999', BasePrice::OK, '10.0000' ),
			'zero'                           => array( '0', BasePrice::OK, '0' ),
			'leading zeros dropped'          => array( '007.50', BasePrice::OK, '7.50' ),
			'no integer part'                => array( '.5', BasePrice::OK, '0.5' ),
			'trailing point'                 => array( '5.', BasePrice::OK, '5' ),
			'spaces trimmed'                 => array( ' 12.5 ', BasePrice::OK, '12.5' ),
			'eight digits'                   => array( '99999999.9999', BasePrice::OK, '99999999.9999' ),
			'int value'                      => array( 42, BasePrice::OK, '42' ),
			'nine digits'                    => array( '123456789', BasePrice::TOO_LARGE, '' ),
			'rounds up to nine digits'       => array( '99999999.99995', BasePrice::TOO_LARGE, '' ),
			'empty'                          => array( '', BasePrice::MISSING, '' ),
			'null'                           => array( null, BasePrice::MISSING, '' ),
			'float is not a stored value'    => array( 1.5, BasePrice::MISSING, '' ),
			'negative'                       => array( '-3', BasePrice::NEGATIVE, '' ),
			'negative decimal'               => array( '-0.5', BasePrice::NEGATIVE, '' ),
			'comma decimal'                  => array( '12,50', BasePrice::NOT_PLAIN, '' ),
			'thousand separator'             => array( '1,750.00', BasePrice::NOT_PLAIN, '' ),
			'european format'                => array( '1.750,00', BasePrice::NOT_PLAIN, '' ),
			'currency symbol'                => array( '€12', BasePrice::NOT_PLAIN, '' ),
			'exponent'                       => array( '1e3', BasePrice::NOT_PLAIN, '' ),
			'plus sign'                      => array( '+5', BasePrice::NOT_PLAIN, '' ),
			'just a point'                   => array( '.', BasePrice::NOT_PLAIN, '' ),
			'two points'                     => array( '1.2.3', BasePrice::NOT_PLAIN, '' ),
			'text'                           => array( 'free', BasePrice::NOT_PLAIN, '' ),
		);
	}

	/**
	 * @dataProvider prices
	 *
	 * @param mixed $raw Stored value.
	 */
	public function test_from_stored( $raw, string $status, string $value ): void {
		$this->assertSame( array( $status, $value ), BasePrice::from_stored( $raw ) );
	}

	public function test_every_ok_value_is_a_plain_number_the_import_accepts(): void {
		foreach ( self::prices() as $case ) {
			list( $status, $value ) = BasePrice::from_stored( $case[0] );
			if ( BasePrice::OK === $status ) {
				$this->assertMatchesRegularExpression( '/^\d{1,8}(\.\d{1,4})?$/', $value );
			}
		}
	}
}
