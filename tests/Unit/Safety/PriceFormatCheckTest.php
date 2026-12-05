<?php
/**
 * Decimal and separator settings that make prices look wrong.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Safety;

use PriceRules\WooCommerce\Safety\PriceFormatCheck;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class PriceFormatCheckTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// "," and a space: a correct European format ("," with "." has its own warning, below).
		$this->configure(
			array(
				'woocommerce_price_num_decimals' => '2',
				'woocommerce_price_decimal_sep'  => ',',
				'woocommerce_price_thousand_sep' => ' ',
			)
		);
	}

	private function messages(): array {
		return ( new PriceFormatCheck( new Settings() ) )->messages();
	}

	public function test_eur_with_two_decimals_is_fine(): void {
		$this->assertSame( array(), $this->messages() );
	}

	public function test_eur_with_three_decimals_warns_with_the_example_that_was_hit(): void {
		$this->options['woocommerce_price_num_decimals'] = '3';

		$messages = $this->messages();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'shown with 3 decimals, but EUR uses 2', $messages[0] );
		$this->assertStringContainsString( 'A price of 16.65 shows as "16,650"', $messages[0] );
	}

	public function test_fewer_decimals_than_the_currency_warns_about_rounding(): void {
		$this->options['woocommerce_price_num_decimals'] = '0';

		$messages = $this->messages();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'shown rounded: 16.65 shows as "17"', $messages[0] );
	}

	public function test_three_decimal_currencies_are_fine_with_three(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ]   = 'KWD';
		$this->options['woocommerce_currency']           = 'KWD';
		$this->options['woocommerce_price_num_decimals'] = '3';

		$this->assertSame( array(), $this->messages() );
	}

	public function test_zero_decimal_currencies_warn_with_two(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ] = 'JPY';

		$this->assertStringContainsString( 'JPY uses 0', implode( ' ', $this->messages() ) );
	}

	public function test_the_same_decimal_and_thousand_separator_warns(): void {
		$this->options['woocommerce_price_thousand_sep'] = ',';

		$messages = $this->messages();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'both ","', $messages[0] );
		$this->assertStringContainsString( '"1,234,50"', $messages[0] );
	}

	public function test_comma_decimal_with_dot_thousands_warns_that_9_90_saves_990(): void {
		$this->options['woocommerce_price_thousand_sep'] = '.';

		$messages = $this->messages();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'The decimal separator is "," and the thousand separator is "."', $messages[0] );
		$this->assertStringContainsString( 'Typing 9.90 in a product price saves 990', $messages[0] );
		$this->assertStringNotContainsString( '<', $messages[0] );
	}

	public function test_comma_decimal_with_dot_thousands_is_warned_next_to_the_decimals_warning(): void {
		$this->options['woocommerce_price_thousand_sep'] = '.';
		$this->options['woocommerce_price_num_decimals'] = '3';

		$messages = $this->messages();

		$this->assertCount( 2, $messages );
		$this->assertStringContainsString( '"16,650"', $messages[0] );
		$this->assertStringContainsString( 'saves 990', $messages[1] );
	}

	public function test_dot_decimal_with_comma_thousands_is_fine(): void {
		$this->options['woocommerce_price_decimal_sep']  = '.';
		$this->options['woocommerce_price_thousand_sep'] = ',';

		$this->assertSame( array(), $this->messages() );
	}

	public function test_the_store_currency_is_used_until_the_workspace_currency_is_set(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ]   = '';
		$this->options['woocommerce_currency']           = 'EUR';
		$this->options['woocommerce_price_num_decimals'] = '3';

		$this->assertStringContainsString( 'EUR uses 2', implode( ' ', $this->messages() ) );
	}

	public function test_minor_units(): void {
		$this->assertSame( 2, PriceFormatCheck::minor_units( 'eur' ) );
		$this->assertSame( 0, PriceFormatCheck::minor_units( 'JPY' ) );
		$this->assertSame( 3, PriceFormatCheck::minor_units( 'BHD' ) );
		$this->assertSame( 2, PriceFormatCheck::minor_units( 'ZZZ' ) );
	}
}
