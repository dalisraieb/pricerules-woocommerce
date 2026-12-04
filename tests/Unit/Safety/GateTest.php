<?php
/**
 * Gate: on/off switch, guests, test mode, conflicts, currency.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Safety;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class GateTest extends TestCase {

	private string $current_currency = 'EUR';

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_woocommerce_currency' )->alias( fn() => $this->current_currency );
		$this->login( 42, false );
	}

	private function login( int $user_id, bool $admin ): void {
		Functions\when( 'is_user_logged_in' )->justReturn( $user_id > 0 );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $admin && 'manage_options' === $cap );
	}

	private function gate(): Gate {
		$settings = new Settings();
		$detector = new ConflictDetector();
		return new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );
	}

	public function test_a_logged_in_customer_is_priced(): void {
		$this->assertSame( array(), $this->gate()->site_blockers() );
		$this->assertSame( '42', $this->gate()->customer_for_current_user() );
	}

	public function test_the_off_switch_stops_everything(): void {
		$this->options[ Settings::ENABLED ] = 'no';

		$this->assertArrayHasKey( Gate::DISABLED, $this->gate()->site_blockers() );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_no_api_key_stops_everything(): void {
		$this->options[ Settings::API_KEY ] = '';

		$this->assertArrayHasKey( Gate::NO_API_KEY, $this->gate()->site_blockers() );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_guests_are_never_priced(): void {
		$this->login( 0, false );
		Functions\expect( 'get_user_meta' )->never();
		Functions\expect( 'get_userdata' )->never();

		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_test_mode_hides_prices_from_customers(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';

		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_test_mode_shows_prices_to_administrators(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$this->login( 1, true );

		$this->assertSame( '1', $this->gate()->customer_for_current_user() );
	}

	public function test_another_pricing_plugin_blocks_prices(): void {
		$this->options['active_plugins'][] = 'b2bking/b2bking.php';

		$blockers = $this->gate()->site_blockers();

		$this->assertArrayHasKey( Gate::PRICING_CONFLICT, $blockers );
		$this->assertStringContainsString( 'B2BKing', $blockers[ Gate::PRICING_CONFLICT ] );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_pricerules_wins_overrides_the_conflict(): void {
		$this->options['active_plugins'][]           = 'woo-discount-rules/woo-discount-rules.php';
		$this->options[ Settings::PRICERULES_WINS ] = 'yes';

		$this->assertSame( '42', $this->gate()->customer_for_current_user() );
	}

	public function test_pricerules_wins_does_not_override_currency_problems(): void {
		$this->options[ Settings::PRICERULES_WINS ] = 'yes';
		$this->options['woocommerce_currency']      = 'USD';
		$this->current_currency                     = 'USD';

		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_a_store_currency_other_than_the_workspace_currency_blocks_prices(): void {
		$this->options['woocommerce_currency'] = 'USD';
		$this->current_currency                = 'USD';

		$this->assertArrayHasKey( CurrencyGuard::MISMATCH, $this->gate()->site_blockers() );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_a_converted_display_currency_blocks_prices(): void {
		// Store set to EUR, but something filters the shopper's currency to GBP.
		$this->current_currency = 'GBP';

		$this->assertArrayHasKey( CurrencyGuard::MISMATCH, $this->gate()->site_blockers() );
	}

	public function test_an_unset_workspace_currency_blocks_prices(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ] = '';

		$this->assertArrayHasKey( CurrencyGuard::NOT_CONFIGURED, $this->gate()->site_blockers() );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_a_currency_switcher_blocks_prices(): void {
		$this->options['active_plugins'][] = 'woocommerce-currency-switcher/index.php';

		$blockers = $this->gate()->site_blockers();

		$this->assertArrayHasKey( CurrencyGuard::SWITCHER, $blockers );
		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}

	public function test_an_unmapped_customer_is_not_priced(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		Functions\when( 'get_user_meta' )->justReturn( '' );

		$this->assertSame( '', $this->gate()->customer_for_current_user() );
	}
}
