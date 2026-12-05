<?php
/**
 * Admin warnings.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\Notices;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Safety\PriceFormatCheck;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\TestCase;

class NoticesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( fn( $path ) => 'https://shop.test/wp-admin/' . $path );
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	private function notices( ?BasePriceMonitor $base_prices = null ): Notices {
		$settings = new Settings();
		$detector = new ConflictDetector();
		return new Notices(
			$settings,
			new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) ),
			new PriceFormatCheck( $settings ),
			$base_prices
		);
	}

	private function render( ?BasePriceMonitor $base_prices = null ): string {
		ob_start();
		try {
			$this->notices( $base_prices )->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	private function on_settings_tab(): void {
		$_GET = array(
			'page' => 'wc-settings',
			'tab'  => 'pricerules',
		);
		Functions\when( 'sanitize_key' )->alias( fn( $key ) => strtolower( (string) $key ) );
		Functions\when( 'wp_unslash' )->returnArg();
	}

	private function base_prices_with_one_mismatch(): BasePriceMonitor {
		// Defined here, whatever other tests left behind: the monitor re-reads the regular price
		// through wc_get_product() whenever that function exists.
		$product                = new FakeProduct( 10, 'BOLT-10', '12' );
		$product->regular_price = '12';
		Functions\when( 'wc_get_product' )->alias( fn( $id ) => 10 === (int) $id ? $product : false );

		$this->transients[ BasePriceMonitor::TRANSIENT ] = array(
			array(
				10 => array(
					'product_id'    => 10,
					'edit_id'       => 10,
					'name'          => 'Bolt <b>10</b>',
					'sku'           => 'BOLT-10',
					'base_price'    => '10',
					'regular_price' => '12',
					'time'          => time(),
				),
			),
			60,
		);
		return new BasePriceMonitor();
	}

	public function test_three_decimals_for_eur_is_warned_about_in_plain_text(): void {
		$this->options['woocommerce_price_num_decimals'] = '3';
		$this->options['woocommerce_price_decimal_sep']  = ',';
		$this->options['woocommerce_price_thousand_sep'] = '.';

		$html = $this->render();

		$this->assertStringContainsString( 'PriceRules prices may look wrong in this store.', $html );
		$this->assertStringContainsString( '16,650', $html );
		$this->assertStringContainsString( 'Typing 9.90 in a product price saves 990', $html );
		$this->assertStringNotContainsString( 'PriceRules prices are not being applied', $html );
	}

	public function test_format_warnings_wait_until_the_plugin_is_on_except_on_its_tab(): void {
		$this->options[ Settings::ENABLED ]               = 'no';
		$this->options['woocommerce_price_num_decimals'] = '3';
		$this->assertSame( array(), $this->notices()->format_messages() );

		$this->on_settings_tab();
		$this->assertCount( 1, $this->notices()->format_messages() );
	}

	public function test_base_price_differences_are_listed_on_the_settings_tab(): void {
		$this->on_settings_tab();

		$html = $this->render( $this->base_prices_with_one_mismatch() );

		$this->assertStringContainsString( 'Base prices in PriceRules differ from WooCommerce regular prices.', $html );
		$this->assertStringContainsString( 'Bolt &lt;b&gt;10&lt;/b&gt; (SKU BOLT-10): PriceRules base price 10, WooCommerce regular price 12', $html );
		$this->assertStringContainsString( 'href="https://shop.test/wp-admin/post.php?post=10&action=edit"', $html );
	}

	public function test_base_price_differences_are_not_shown_on_other_screens(): void {
		$this->assertStringNotContainsString( 'Base prices', $this->render( $this->base_prices_with_one_mismatch() ) );
	}

	public function test_no_warning_when_all_is_well(): void {
		$this->assertSame( array(), $this->notices()->messages() );
	}

	public function test_a_conflicting_plugin_is_named(): void {
		$this->options['active_plugins'][] = 'woocommerce-wholesale-prices/woocommerce-wholesale-prices.bootstrap.php';

		$messages = $this->notices()->messages();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'Wholesale Suite', $messages[0] );
	}

	public function test_currency_problems_are_shown(): void {
		$this->options['woocommerce_currency'] = 'USD';

		$this->assertStringContainsString( 'USD', implode( ' ', $this->notices()->messages() ) );
	}

	public function test_a_rejected_key_is_shown_without_the_key(): void {
		$this->transients[ Client::AUTH_ERROR_TRANSIENT ] = array( time(), 60 );

		ob_start();
		$this->notices()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '401', $html );
		$this->assertStringNotContainsString( self::API_KEY, $html );
	}

	public function test_nothing_is_shown_while_switched_off(): void {
		$this->options[ Settings::ENABLED ]  = 'no';
		$this->options['active_plugins'][] = 'b2bking/b2bking.php';

		$this->assertSame( array(), $this->notices()->messages() );
	}
}
