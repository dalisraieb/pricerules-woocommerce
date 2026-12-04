<?php
/**
 * Detecting other pricing plugins and currency switchers.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Safety;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Tests\TestCase;

class ConflictDetectorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
	}

	public function test_nothing_is_reported_on_a_plain_store(): void {
		$detector = new ConflictDetector();

		$this->assertSame( array(), $detector->active_pricing_plugins() );
		$this->assertSame( array(), $detector->active_currency_switchers() );
	}

	/**
	 * @dataProvider pricing_plugins
	 *
	 * @param string $basename Plugin basename.
	 * @param string $name     Expected name.
	 */
	public function test_pricing_plugins_are_detected( string $basename, string $name ): void {
		$this->options['active_plugins'][] = $basename;

		$this->assertSame( array( $name ), ( new ConflictDetector() )->active_pricing_plugins() );
	}

	public static function pricing_plugins(): array {
		return array(
			'B2BKing'               => array( 'b2bking/b2bking.php', 'B2BKing' ),
			'Wholesale Suite'       => array( 'woocommerce-wholesale-prices/woocommerce-wholesale-prices.bootstrap.php', 'Wholesale Suite (Wholesale Prices)' ),
			'Wholesale Premium'     => array( 'woocommerce-wholesale-prices-premium/woocommerce-wholesale-prices-premium.bootstrap.php', 'Wholesale Suite (Wholesale Prices)' ),
			'WC Dynamic Pricing'    => array( 'woocommerce-dynamic-pricing/woocommerce-dynamic-pricing.php', 'WooCommerce Dynamic Pricing' ),
			'YITH Dynamic Pricing'  => array( 'yith-woocommerce-dynamic-pricing-and-discounts-premium/init.php', 'YITH WooCommerce Dynamic Pricing and Discounts' ),
			'Discount Rules'        => array( 'woo-discount-rules/woo-discount-rules.php', 'Discount Rules for WooCommerce' ),
			'Advanced Dyn. Pricing' => array( 'advanced-dynamic-pricing-for-woocommerce/advanced-dynamic-pricing-for-woocommerce.php', 'Advanced Dynamic Pricing for WooCommerce' ),
			'WholesaleX'            => array( 'wholesalex/wholesalex.php', 'WholesaleX' ),
		);
	}

	public function test_a_network_activated_plugin_is_detected(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_site_option' )->justReturn( array( 'b2bking/b2bking.php' => time() ) );

		$this->assertSame( array( 'B2BKing' ), ( new ConflictDetector() )->active_pricing_plugins() );
	}

	public function test_a_plugin_is_detected_by_its_class_or_constant(): void {
		// A class and a constant that exist in the test run, without leaking fake plugin classes.
		Filters\expectApplied( 'pricerules_wc_conflicting_pricing_plugins' )->andReturn(
			array(
				'By class'    => array( 'classes' => array( self::class ) ),
				'By constant' => array( 'constants' => array( 'ABSPATH' ) ),
				'Absent'      => array(
					'classes'   => array( 'No_Such_Plugin_Class' ),
					'constants' => array( 'NO_SUCH_PLUGIN_CONSTANT' ),
				),
			)
		);

		$this->assertSame( array( 'By class', 'By constant' ), ( new ConflictDetector() )->active_pricing_plugins() );
	}

	public function test_the_list_can_be_extended(): void {
		$this->options['active_plugins'][] = 'my-prices/my-prices.php';
		Filters\expectApplied( 'pricerules_wc_conflicting_pricing_plugins' )->andReturnUsing(
			fn( $plugins ) => $plugins + array( 'My prices' => array( 'plugins' => array( 'my-prices/my-prices.php' ) ) )
		);

		$this->assertSame( array( 'My prices' ), ( new ConflictDetector() )->active_pricing_plugins() );
	}

	/**
	 * @dataProvider currency_switchers
	 *
	 * @param string $basename Plugin basename.
	 */
	public function test_currency_switchers_are_detected( string $basename ): void {
		$this->options['active_plugins'][] = $basename;

		$this->assertCount( 1, ( new ConflictDetector() )->active_currency_switchers() );
	}

	public static function currency_switchers(): array {
		return array(
			'WOOCS'                  => array( 'woocommerce-currency-switcher/index.php' ),
			'CURCY'                  => array( 'woo-multi-currency/woo-multi-currency.php' ),
			'Aelia'                  => array( 'woocommerce-aelia-currencyswitcher/woocommerce-aelia-currencyswitcher.php' ),
			'Price Based on Country' => array( 'woocommerce-product-price-based-on-countries/woocommerce-product-price-based-on-countries.php' ),
		);
	}

	public function test_woopayments_counts_only_with_several_currencies(): void {
		$this->options['active_plugins'][] = 'woocommerce-payments/woocommerce-payments.php';

		$this->options['wcpay_multi_currency_enabled_currencies'] = array( 'EUR' => array() );
		$this->assertSame( array(), ( new ConflictDetector() )->active_currency_switchers() );

		$this->options['wcpay_multi_currency_enabled_currencies'] = array(
			'EUR' => array(),
			'USD' => array(),
		);
		$this->assertSame( array( 'WooPayments Multi-Currency' ), ( new ConflictDetector() )->active_currency_switchers() );
	}

	public function test_currency_switchers_are_not_pricing_conflicts(): void {
		$this->options['active_plugins'][] = 'woocommerce-currency-switcher/index.php';

		$this->assertSame( array(), ( new ConflictDetector() )->active_pricing_plugins() );
	}
}
