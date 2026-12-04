<?php
/**
 * PriceRules base prices compared with WooCommerce regular prices.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Diagnostics;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Api\PriceQuote;
use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\CartTestCase;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;

class BasePriceMonitorTest extends CartTestCase {

	private BasePriceMonitor $monitor;

	/**
	 * What wc_get_product() finds, by ID.
	 *
	 * @var array<int, FakeProduct>
	 */
	private array $catalog = array();

	protected function setUp(): void {
		parent::setUp();
		$this->monitor = new BasePriceMonitor();
		$this->catalog = $this->products;
		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $this->catalog[ (int) $id ] ?? false );
	}

	private static function quote( ?string $base ): PriceQuote {
		return new PriceQuote( '8', 'MOST_SPECIFIC_RULE', 'Contract', $base );
	}

	public function test_the_client_reads_base_price_for_every_kind_of_answer(): void {
		$this->responses[] = self::http(
			200,
			self::resolve_body(
				array(
					self::item( 'A', 8.0 ),
					self::item( 'B', 10.0, 'NO_RULE' ),
					self::item( 'C', null, 'PRODUCT_NOT_FOUND' ),
				)
			)
		);

		$quotes = ( new Client( self::API_KEY, new Logger(), 'https://api.test/v1' ) )->resolve( '42', array( 'A' => 1, 'B' => 1, 'C' => 1 ) );

		$this->assertSame( '10', $quotes['A']->base_price );
		$this->assertSame( '10', $quotes['B']->base_price );
		$this->assertNull( $quotes['C']->base_price );
	}

	public function test_base_price_survives_the_cache_and_old_entries_still_load(): void {
		$quote = PriceQuote::from_array( self::quote( '12.5' )->to_array() );
		$this->assertSame( '12.5', $quote->base_price );

		$old = PriceQuote::from_array( array( 'p' => '8', 'm' => 'MOST_SPECIFIC_RULE', 'r' => null ) );
		$this->assertNotNull( $old );
		$this->assertNull( $old->base_price );
	}

	public function test_a_different_base_price_is_listed(): void {
		$product                = $this->products[10];
		$product->regular_price = '12';

		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();

		$list = $this->monitor->mismatches();
		$this->assertCount( 1, $list );
		$this->assertSame( 'BOLT-10', $list[0]['sku'] );
		$this->assertSame( '10', $list[0]['base_price'] );
		$this->assertSame( '12', $list[0]['regular_price'] );
		$this->assertSame( 'Product BOLT-10', $list[0]['name'] );
	}

	public function test_equal_prices_are_not_listed_and_clear_an_old_entry(): void {
		$product                = $this->products[10];
		$product->regular_price = '12';
		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();

		$product->regular_price = '10.00';
		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();

		$this->assertSame( array(), $this->monitor->mismatches() );
	}

	public function test_unknown_base_prices_and_products_without_a_regular_price_are_skipped(): void {
		$variable                = new FakeProduct( 20, 'PARENT', '' );
		$variable->regular_price = '';

		$this->monitor->observe( $this->products[10], self::quote( null ) );
		$this->monitor->observe( $variable, self::quote( '10' ) );
		$this->monitor->flush();

		$this->assertArrayNotHasKey( BasePriceMonitor::TRANSIENT, $this->transients );
	}

	public function test_nothing_is_written_when_nothing_changed(): void {
		$product                = $this->products[10];
		$product->regular_price = '12';
		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();
		$this->transients[ BasePriceMonitor::TRANSIENT ][1] = -1; // Marker: rewritten if set_transient runs again.

		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();

		$this->assertSame( -1, $this->transients[ BasePriceMonitor::TRANSIENT ][1] );
	}

	public function test_variations_link_to_their_parent(): void {
		$variation                = new FakeProduct( 31, 'VAR-RED', '5' );
		$variation->parent_id     = 30;
		$variation->regular_price = '5';
		$this->catalog[31]        = $variation;

		$this->monitor->observe( $variation, self::quote( '6' ) );
		$this->monitor->flush();

		$this->assertSame( 30, $this->monitor->mismatches()[0]['edit_id'] );
	}

	public function test_the_list_is_checked_against_the_current_regular_price_when_shown(): void {
		$product                = $this->products[10];
		$product->regular_price = '12';
		$this->monitor->observe( $product, self::quote( '10' ) );
		$this->monitor->flush();

		// The shop manager fixed the regular price; the list no longer shows it.
		$fixed                = new FakeProduct( 10, 'BOLT-10', '10' );
		$fixed->regular_price = '10';
		$this->catalog[10]    = $fixed;

		$this->assertSame( array(), $this->monitor->mismatches() );
	}

	public function test_the_list_is_capped(): void {
		for ( $i = 1; $i <= BasePriceMonitor::MAX_ENTRIES + 5; $i++ ) {
			$product                = new FakeProduct( 100 + $i, 'SKU-' . $i, '5' );
			$product->regular_price = '5';
			$this->catalog[ 100 + $i ] = $product;
			$this->monitor->observe( $product, self::quote( '6' ) );
		}
		$this->monitor->flush();

		$this->assertCount( BasePriceMonitor::MAX_ENTRIES, $this->monitor->mismatches() );
	}

	public function test_the_cart_reports_what_it_priced(): void {
		$this->products[10]->regular_price = '12';
		$settings                          = new Settings();
		$detector                          = new ConflictDetector();
		$logger                            = new Logger();
		$pricing                           = new CartPricing(
			new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) ),
			new PriceProvider( new Client( self::API_KEY, $logger, 'https://api.test/v1' ), new PriceCache( 'scope', 300 ) ),
			new SalePriceGuard( $logger ),
			$settings,
			$this->monitor
		);
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );

		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ), 'b' => array( 11, 1 ) ) ) );
		$this->monitor->flush();

		// BOLT-10: base 10 in PriceRules, regular 12 in WooCommerce. NUT-5: base 10, regular 3.
		$this->assertSame( array( 'BOLT-10', 'NUT-5' ), array_column( $this->monitor->mismatches(), 'sku' ) );
		$this->assertCount( 1, $this->requests, 'No extra API call.' );
	}
}
