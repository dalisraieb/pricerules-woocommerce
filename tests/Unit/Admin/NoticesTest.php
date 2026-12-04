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
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class NoticesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( fn( $path ) => 'https://shop.test/wp-admin/' . $path );
	}

	private function notices(): Notices {
		$settings = new Settings();
		$detector = new ConflictDetector();
		return new Notices( $settings, new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) ) );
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
