<?php
/**
 * Product page prices: guests untouched, nothing written, uncacheable when priced.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Pricing;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\ProductPriceFilter;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\Support\RecordingPageCache;
use PriceRules\WooCommerce\Tests\TestCase;

class ProductPriceFilterTest extends TestCase {

	/**
	 * Products by ID.
	 *
	 * @var array<int, FakeProduct>
	 */
	private array $products = array();

	private object $page_cache;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();

		$this->products = array(
			10 => new FakeProduct( 10, 'BOLT-10', '10' ),
			11 => new FakeProduct( 11, 'NUT-5', '3' ),
			20 => new FakeProduct( 20, 'SHIRT', '20', array( 21, 22, 23 ) ),
			21 => new FakeProduct( 21, 'SHIRT-S', '20' ),
			22 => new FakeProduct( 22, 'SHIRT-M', '20' ),
			23 => new FakeProduct( 23, '', '20' ),
		);

		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $this->products[ (int) $id ] ?? false );
		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 10 );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		$this->login( 42 );

		// Nothing may write product data or options during a page view.
		foreach ( array( 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'wp_update_post', 'wp_insert_post', 'update_option', 'add_option', 'update_user_meta', 'wc_update_product_stock' ) as $write ) {
			Functions\expect( $write )->never();
		}

		$this->page_cache = new class() extends PageCache {
			public int $calls = 0;

			public function disable(): void {
				++$this->calls;
			}
		};
	}

	protected function tearDown(): void {
		$this->assertSame( array(), FakeProduct::$writes, 'A product setter or save() was called.' );
		foreach ( array_keys( $this->transients ) as $name ) {
			$this->assertStringStartsWith( 'pricerules_wc_', $name, 'Only the plugin\'s own transients may be written.' );
		}
		parent::tearDown();
	}

	private function login( int $user_id ): void {
		Functions\when( 'is_user_logged_in' )->justReturn( $user_id > 0 );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	private function filter( bool $sale_guard = false ): ProductPriceFilter {
		$settings = new Settings();
		$detector = new ConflictDetector();
		$gate     = new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );
		$provider = new PriceProvider( new Client( self::API_KEY, new Logger(), 'https://api.test/v1' ), new PriceCache( 'scope', 300 ) );
		return new ProductPriceFilter( $gate, $provider, $this->page_cache, null, $sale_guard ? new SalePriceGuard( new Logger() ) : null );
	}

	public function test_a_customer_sees_their_price_on_the_product_page(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertSame( '8', $filter->filter_price( '10', $this->products[10] ) );
		$this->assertNotFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
		$this->assertSame( 1, $this->page_cache->calls );
	}

	public function test_other_products_on_the_page_keep_their_price(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertSame( '3', $filter->filter_price( '3', $this->products[11] ) );
	}

	public function test_guests_make_no_request_and_get_no_filter(): void {
		$this->login( 0 );
		Functions\expect( 'wc_get_product' )->never();
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
		$this->assertSame( 0, $this->page_cache->calls );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[10] ) );
	}

	public function test_other_pages_are_untouched(): void {
		Functions\when( 'is_product' )->justReturn( false );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 0, $this->page_cache->calls );
	}

	public function test_the_off_switch_makes_no_request(): void {
		$this->options[ Settings::ENABLED ] = 'no';
		$filter                             = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $filter->applied_prices() );
	}

	public function test_test_mode_makes_no_request_for_customers(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$filter                               = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $filter->applied_prices() );
	}

	/**
	 * @dataProvider failures
	 *
	 * @param mixed $response What the API answered.
	 */
	public function test_on_failure_the_page_keeps_woocommerce_prices_and_stays_cacheable( $response ): void {
		$this->responses[] = $response;
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $filter->applied_prices() );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[10] ) );
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
		$this->assertSame( 0, $this->page_cache->calls );
	}

	public static function failures(): array {
		return array(
			'timeout'      => array( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) ),
			'500'          => array( self::http( 500, array( 'success' => false ) ) ),
			'503'          => array( self::http( 503, array( 'success' => false ), array( 'Retry-After' => '10' ) ) ),
			'401'          => array( self::http( 401, array( 'success' => false ) ) ),
			'invalid JSON' => array( self::http( 200, '{not json' ) ),
			'no rule'      => array( self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 10.0, 'NO_RULE' ) ) ) ) ),
		);
	}

	public function test_variable_products_are_priced_in_one_request(): void {
		Functions\when( 'get_queried_object_id' )->justReturn( 20 );
		$this->responses[] = self::http(
			200,
			self::resolve_body(
				array(
					self::item( 'SHIRT', 15.0 ),
					self::item( 'SHIRT-S', 14.0 ),
					self::item( 'SHIRT-M', 13.5 ),
				)
			)
		);
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertCount( 1, $this->requests );
		$this->assertSame(
			array(
				20 => '15',
				21 => '14',
				22 => '13.5',
			),
			$filter->applied_prices()
		);
		// The variation without a SKU keeps WooCommerce's price.
		$this->assertSame( '20', $filter->filter_variation_price( '20', $this->products[23] ) );
	}

	public function test_variation_price_cache_is_per_customer(): void {
		Functions\when( 'get_queried_object_id' )->justReturn( 20 );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'SHIRT', 15.0 ), self::item( 'SHIRT-S', 14.0 ), self::item( 'SHIRT-M', 13.5 ) ) ) );
		$filter            = $this->filter();
		$filter->prepare();

		$hash = $filter->filter_variation_prices_hash( array( 'base' ), $this->products[20] );

		$this->assertCount( 2, $hash );
		$this->assertStringStartsWith( 'pricerules:', $hash[1] );
		$this->assertSame( array( 'base' ), $filter->filter_variation_prices_hash( array( 'base' ), $this->products[10] ) );
	}

	public function test_prices_are_left_alone_while_the_cart_is_totalled(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );
		$filter            = $this->filter();
		$filter->prepare();

		$filter->start_totals();
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[10] ) );
		$filter->end_totals();
		$this->assertSame( '8', $filter->filter_price( '10', $this->products[10] ) );
	}

	public function test_page_cache_disable_defines_donotcachepage_and_sends_no_cache_headers(): void {
		$page_cache = new class() extends PageCache {
			protected function headers_already_sent(): bool {
				return false;
			}
		};
		Functions\expect( 'nocache_headers' )->once();

		$page_cache->disable();

		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_a_priced_product_page_sends_the_applied_header(): void {
		Functions\when( 'nocache_headers' )->justReturn( null );
		$this->page_cache  = new RecordingPageCache();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );

		$this->filter()->prepare();

		$this->assertSame( array( 'X-PriceRules: applied' ), $this->page_cache->headers );
	}

	public function test_an_unpriced_product_page_has_no_applied_header(): void {
		$this->page_cache  = new RecordingPageCache();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 10.0, 'NO_RULE' ) ) ) );

		$this->filter()->prepare();

		$this->assertSame( array(), $this->page_cache->headers );
	}

	public function test_a_lower_active_sale_price_is_kept_on_the_product_page(): void {
		$this->products[10]             = new FakeProduct( 10, 'BOLT-10', '7' );
		$this->products[10]->sale_price = '7';
		$this->responses[]              = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );
		$filter                         = $this->filter( true );

		$filter->prepare();

		$this->assertSame( array(), $filter->applied_prices() );
		$this->assertSame( 0, $this->page_cache->calls );
		$this->assertSame( 'info', $this->log[0][0] );
	}
}
