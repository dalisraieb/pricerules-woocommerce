<?php
/**
 * Listing prices: one request per listing, a cap, the same safety rules as product pages.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Pricing;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\ListingPriceFilter;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\Support\RecordingPageCache;
use PriceRules\WooCommerce\Tests\TestCase;

class ListingPriceFilterTest extends TestCase {

	/**
	 * Products by ID.
	 *
	 * @var array<int, FakeProduct>
	 */
	private array $products = array();

	/**
	 * Records headers and buffering instead of sending them.
	 *
	 * @var RecordingPageCache
	 */
	private RecordingPageCache $page_cache;

	/**
	 * Calls to nocache_headers().
	 *
	 * @var int
	 */
	private int $nocache_calls = 0;

	/**
	 * The call log the client writes to.
	 *
	 * @var ApiLog
	 */
	private ApiLog $api_log;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();

		for ( $id = 1; $id <= 100; $id++ ) {
			$this->products[ $id ] = new FakeProduct( $id, sprintf( 'SKU-%03d', $id ), '10' );
		}
		$this->products[200]       = new FakeProduct( 200, 'SHIRT', '20', array( 201, 202 ) );
		$this->products[200]->type = 'variable';
		$this->products[201]       = new FakeProduct( 201, 'SHIRT-S', '20' );
		$this->products[201]->type = 'variation';
		$this->products[300]       = new FakeProduct( 300, '', '5' );
		$this->products[400]       = new FakeProduct( 400, 'SET', '0', array( 1, 2 ) );
		$this->products[400]->type = 'grouped';

		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $this->products[ (int) $id ] ?? false );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'nocache_headers' )->alias(
			function () {
				++$this->nocache_calls;
			}
		);
		$this->login( 42 );

		foreach ( array( 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'wp_update_post', 'wp_insert_post', 'update_option', 'add_option', 'update_user_meta', 'wc_update_product_stock' ) as $write ) {
			Functions\expect( $write )->never();
		}

		$this->page_cache = new RecordingPageCache();
		$this->api_log    = new ApiLog();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_query'] );
		$this->assertSame( array(), FakeProduct::$writes, 'A product setter or save() was called.' );
		foreach ( array_keys( $this->transients ) as $name ) {
			$this->assertStringStartsWith( 'pricerules_wc_', $name, 'Only the plugin\'s own transients may be written.' );
		}
		parent::tearDown();
	}

	private function login( int $user_id, bool $admin = false ): void {
		Functions\when( 'is_user_logged_in' )->justReturn( $user_id > 0 );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'current_user_can' )->justReturn( $admin );
	}

	private function filter( bool $sale_guard = false ): ListingPriceFilter {
		$settings = new Settings();
		$detector = new ConflictDetector();
		$gate     = new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );
		$provider = new PriceProvider( new Client( self::API_KEY, new Logger(), 'https://api.test/v1', $this->api_log ), new PriceCache( 'scope', 300 ) );
		return new ListingPriceFilter( $gate, $provider, $settings, $this->page_cache, null, $sale_guard ? new SalePriceGuard( new Logger() ) : null );
	}

	/**
	 * The main query of a listing page (shop, category, …) or of a single page.
	 *
	 * @param int[] $ids       Product IDs.
	 * @param bool  $singular  Whether it is a single page.
	 * @param int   $queried   Queried object ID.
	 */
	private function main_query( array $ids, bool $singular = false, int $queried = 0 ): void {
		$GLOBALS['wp_query'] = new class( array_map( array( self::class, 'post' ), $ids ), $singular, $queried ) {
			public function __construct( public array $posts, private bool $singular, private int $queried ) {}

			public function is_singular(): bool {
				return $this->singular;
			}

			public function get_queried_object_id(): int {
				return $this->queried;
			}
		};
	}

	/**
	 * A WP_Post stand-in.
	 *
	 * @param int    $id        ID.
	 * @param string $post_type Post type.
	 */
	public static function post( int $id, string $post_type = 'product' ): object {
		return (object) array(
			'ID'        => $id,
			'post_type' => $post_type,
		);
	}

	/**
	 * An API answer pricing every SKU asked at $price (or as in $prices), whatever was sent.
	 *
	 * @param float                $price  Default price.
	 * @param array<string, float> $prices SKU => price.
	 */
	private static function answer_all( float $price, array $prices = array() ): callable {
		return static function ( $url, $args ) use ( $price, $prices ) {
			$items = array();
			foreach ( json_decode( $args['body'], true )['products'] as $line ) {
				$items[] = self::item( $line['sku'], $prices[ $line['sku'] ] ?? $price );
			}
			return self::http( 200, self::resolve_body( $items ) );
		};
	}

	/**
	 * SKUs sent in a request.
	 *
	 * @param int $index Request.
	 * @return string[]
	 */
	private function sent_skus( int $index = 0 ): array {
		return array_column( json_decode( $this->requests[ $index ][1]['body'], true )['products'], 'sku' );
	}

	public function test_a_shop_page_is_priced_in_one_request_before_output(): void {
		$this->main_query( range( 1, 16 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertCount( 1, $this->requests, 'One request per page, not one per product.' );
		$this->assertCount( 16, $this->sent_skus() );
		$this->assertSame( array_fill( 0, 16, 1 ), array_column( json_decode( $this->requests[0][1]['body'], true )['products'], 'quantity' ) );
		$this->assertSame( Client::TIMEOUT, $this->requests[0][1]['timeout'] );
		$this->assertSame( '8', $filter->filter_price( '10', $this->products[1] ) );
		$this->assertSame( '8', $filter->filter_price( '10', $this->products[16] ) );
		$this->assertNotFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
	}

	public function test_rendering_the_listing_makes_no_further_request(): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();
		$filter->prepare();

		// A block theme's Product Collection with "inherit" runs the same products again.
		$filter->on_posts( array_map( array( self::class, 'post' ), range( 1, 4 ) ) );
		foreach ( range( 1, 4 ) as $id ) {
			$this->products[ $id ]->get_price();
		}

		$this->assertCount( 1, $this->requests );
	}

	public function test_a_secondary_product_loop_is_priced_in_one_request(): void {
		$this->main_query( array(), true, 77 );
		$this->responses[] = self::answer_all( 7.5 );
		$filter            = $this->filter();
		$filter->prepare();

		$posts = array_map( array( self::class, 'post' ), range( 1, 8 ) );
		$this->assertSame( $posts, $filter->on_posts( $posts ) );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 8, $this->sent_skus() );
		$this->assertSame( '7.5', $filter->filter_price( '10', $this->products[5] ) );
	}

	public function test_non_product_queries_are_ignored(): void {
		$this->main_query( array(), true, 77 );
		$filter = $this->filter();
		$filter->prepare();

		$filter->on_posts( array( self::post( 1, 'page' ), self::post( 2, 'nav_menu_item' ) ) );

		$this->assertSame( array(), $this->requests );
	}

	public function test_the_products_shortcode_is_priced_in_one_request(): void {
		$this->main_query( array(), true, 77 );
		$this->responses[] = self::answer_all( 9.0 );
		$filter            = $this->filter();
		$filter->prepare();

		$results = (object) array(
			'ids'   => range( 1, 12 ),
			'total' => 12,
		);
		$this->assertSame( $results, $filter->on_shortcode_results( $results ) );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 12, $this->sent_skus() );
		$this->assertSame( '9', $filter->filter_price( '10', $this->products[12] ) );
	}

	public function test_related_products_and_upsells_are_priced_per_template(): void {
		$this->main_query( array( 50 ), true, 50 );
		$this->responses[] = self::answer_all( 6.0 );
		$this->responses[] = self::answer_all( 5.0 );
		$filter            = $this->filter();
		$filter->prepare();

		$filter->on_template_part( 'single-product/related.php', '', '', array( 'related_products' => array( $this->products[1], $this->products[2], $this->products[3], $this->products[4] ) ) );
		$filter->on_template_part( 'single-product/up-sells.php', '', '', array( 'upsells' => array( $this->products[5], $this->products[6] ) ) );
		$filter->on_template_part( 'single-product/meta.php', '', '', array( 'related_products' => array( $this->products[7] ) ) );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( array( 'SKU-001', 'SKU-002', 'SKU-003', 'SKU-004' ), $this->sent_skus( 0 ) );
		$this->assertSame( array( 'SKU-005', 'SKU-006' ), $this->sent_skus( 1 ) );
		$this->assertSame( '6', $filter->filter_price( '10', $this->products[1] ) );
		$this->assertSame( '5', $filter->filter_price( '10', $this->products[6] ) );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[7] ) );
	}

	public function test_the_product_of_a_single_product_page_is_left_to_the_product_page(): void {
		$this->main_query( array( 3 ), true, 3 );
		$this->responses[] = self::answer_all( 6.0 );
		$filter            = $this->filter();
		$filter->prepare();

		$filter->on_template_part( 'single-product/related.php', '', '', array( 'related_products' => array( $this->products[3], $this->products[4] ) ) );

		$this->assertSame( array( 'SKU-004' ), $this->sent_skus() );
	}

	public function test_a_page_with_100_products_stays_within_the_cap(): void {
		$this->main_query( range( 1, 100 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();
		// The rest of the page asks for the same products again: nothing more is spent.
		$filter->on_posts( array_map( array( self::class, 'post' ), range( 1, 100 ) ) );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( Settings::DEFAULT_LISTING_LIMIT, $this->sent_skus() );
		$this->assertSame( Settings::DEFAULT_LISTING_LIMIT, $filter->priced_count() );
		$this->assertSame( '8', $filter->filter_price( '10', $this->products[48] ) );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[49] ), 'Beyond the cap: the store price.' );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[100] ) );
	}

	public function test_the_cap_holds_across_listings_of_one_page_view(): void {
		$this->options[ Settings::LISTING_LIMIT ] = '5';
		$this->main_query( range( 1, 3 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();
		$filter->on_shortcode_results( (object) array( 'ids' => range( 10, 20 ) ) );
		$filter->on_shortcode_results( (object) array( 'ids' => range( 30, 40 ) ) );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( array( 'SKU-001', 'SKU-002', 'SKU-003' ), $this->sent_skus( 0 ) );
		$this->assertSame( array( 'SKU-010', 'SKU-011' ), $this->sent_skus( 1 ) );
		$this->assertSame( 5, $filter->priced_count() );
	}

	public function test_variable_and_grouped_products_keep_the_store_price(): void {
		$this->main_query( array( 1, 200, 201, 400 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertSame( array( 'SKU-001' ), $this->sent_skus() );
		$this->assertSame( array( 1 => '8' ), $filter->applied_prices() );
		$this->assertSame( '20', $filter->filter_price( '20', $this->products[200] ) );
		$this->assertSame( '20', $filter->filter_price( '20', $this->products[201] ) );
		$this->assertSame( 1, $filter->priced_count(), 'Skipped products cost nothing.' );
	}

	public function test_products_without_a_sku_keep_the_store_price(): void {
		$this->main_query( array( 300, 2 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertSame( array( 'SKU-002' ), $this->sent_skus() );
		$this->assertSame( '5', $filter->filter_price( '5', $this->products[300] ) );
	}

	public function test_a_listing_of_only_skipped_products_makes_no_request(): void {
		$this->main_query( array( 200, 300, 400 ) );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->page_cache->headers );
	}

	public function test_guests_make_no_request_and_get_nothing(): void {
		$this->login( 0 );
		$this->main_query( range( 1, 16 ) );
		$filter = $this->filter();

		$filter->prepare();
		$filter->on_posts( array( self::post( 1 ) ) );
		$filter->on_shortcode_results( (object) array( 'ids' => array( 2 ) ) );
		$filter->on_template_part( 'single-product/related.php', '', '', array( 'related_products' => array( $this->products[3] ) ) );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->page_cache->headers );
		$this->assertSame( 0, $this->nocache_calls, 'Guest pages stay cacheable.' );
		$this->assertFalse( $this->page_cache->is_applied() );
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
	}

	public function test_nothing_happens_before_template_redirect(): void {
		// the_posts runs for the main query (and in REST, admin, AJAX) before prepare(): ignored.
		$filter = $this->filter();

		$filter->on_posts( array( self::post( 1 ) ) );
		$filter->on_shortcode_results( (object) array( 'ids' => array( 2 ) ) );

		$this->assertSame( array(), $this->requests );
	}

	public function test_test_mode_keeps_store_prices_for_customers(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$this->main_query( range( 1, 4 ) );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $filter->applied_prices() );
	}

	public function test_test_mode_prices_listings_for_administrators(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$this->login( 1, true );
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 4, $filter->applied_prices() );
	}

	public function test_the_listing_setting_switches_listings_off(): void {
		$this->options[ Settings::LISTING_PRICES ] = 'no';
		$this->main_query( range( 1, 4 ) );
		$filter = $this->filter();

		$filter->prepare();
		$filter->on_shortcode_results( (object) array( 'ids' => array( 5 ) ) );

		$this->assertSame( array(), $this->requests );
	}

	public function test_the_plugin_switched_off_makes_no_request(): void {
		$this->options[ Settings::ENABLED ] = 'no';
		$this->main_query( range( 1, 4 ) );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
	}

	public function test_a_conflicting_pricing_plugin_keeps_store_prices(): void {
		$this->options['active_plugins'][] = 'b2bking/b2bking.php';
		$this->main_query( range( 1, 4 ) );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
	}

	public function test_a_currency_mismatch_keeps_store_prices(): void {
		$this->options['woocommerce_currency'] = 'USD';
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		$this->main_query( range( 1, 4 ) );
		$filter = $this->filter();

		$filter->prepare();

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @dataProvider failures
	 *
	 * @param mixed $response What the API answered.
	 */
	public function test_on_failure_the_listing_keeps_store_prices_and_claims_no_price( $response ): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = $response;
		$filter            = $this->filter();

		$filter->prepare();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( array(), $filter->applied_prices() );
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[1] ) );
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ) );
		$this->assertSame( array(), $this->page_cache->headers );
		// The customer's page was made uncacheable before pricing (a later listing could be priced).
		$this->assertSame( 1, $this->nocache_calls );
		$this->assertFalse( $this->page_cache->is_applied() );
	}

	public static function failures(): array {
		return array(
			'timeout'      => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2500 milliseconds' ) ),
			'500'          => array( self::http( 500, array( 'success' => false ) ) ),
			'429'          => array( self::http( 429, array( 'error' => array( 'code' => 'RATE_LIMITED' ) ), array( 'Retry-After' => '5' ) ) ),
			'invalid JSON' => array( self::http( 200, '{not json' ) ),
			'no rule'      => array( self::http( 200, self::resolve_body( array( self::item( 'SKU-001', 10.0, 'NO_RULE' ), self::item( 'SKU-002', 10.0, 'NO_RULE' ), self::item( 'SKU-003', 10.0, 'NO_RULE' ), self::item( 'SKU-004', 10.0, 'NO_RULE' ) ) ) ) ),
		);
	}

	public function test_after_a_failure_the_rest_of_the_page_makes_no_request(): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		$filter            = $this->filter();

		$filter->prepare();
		$filter->on_shortcode_results( (object) array( 'ids' => range( 5, 8 ) ) );

		// The client pauses after a timeout: the second listing keeps store prices without waiting.
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_lower_active_sale_price_is_kept(): void {
		$this->products[1]->sale_price = '7';
		$this->main_query( array( 1, 2 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter( true );

		$filter->prepare();

		$this->assertSame( array( 2 => '8' ), $filter->applied_prices() );
		$this->assertSame( '7', $filter->filter_price( '7', $this->products[1] ) );
	}

	public function test_a_repeat_view_is_served_from_the_cache(): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$this->filter()->prepare();

		$again = $this->filter();
		$again->prepare();

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 4, $again->applied_prices() );
	}

	public function test_the_cache_is_per_customer(): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$this->responses[] = self::answer_all( 6.0 );
		$this->filter()->prepare();
		$keys_after_first = array_keys( $this->transients );

		$this->login( 43 );
		$other = $this->filter();
		$other->prepare();

		$this->assertCount( 2, $this->requests, 'Another customer is never served the first customer\'s cached prices.' );
		$this->assertSame( '43', json_decode( $this->requests[1][1]['body'], true )['customer_id'] );
		$this->assertSame( '6', $other->filter_price( '10', $this->products[1] ) );
		$cache = new PriceCache( 'scope', 300 );
		$this->assertNotSame( $cache->key( '42', 1, 'SKU-001', 1 ), $cache->key( '43', 1, 'SKU-001', 1 ) );
		$this->assertContains( $cache->key( '42', 1, 'SKU-001', 1 ), $keys_after_first );
		$this->assertArrayHasKey( $cache->key( '43', 1, 'SKU-001', 1 ), $this->transients );
	}

	public function test_a_priced_listing_sends_no_cache_and_the_applied_header(): void {
		$this->main_query( range( 1, 4 ) );
		$this->responses[] = self::answer_all( 8.0 );

		$this->filter()->prepare();

		$this->assertSame( 1, $this->nocache_calls );
		$this->assertSame( array( 'X-PriceRules: applied' ), $this->page_cache->headers );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_a_customer_page_is_uncacheable_before_output_even_if_a_listing_is_priced_later(): void {
		$this->main_query( array(), true, 77 );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();
		$filter->prepare();

		// Before any output: no-cache headers are sent although nothing is priced yet.
		$this->assertSame( 1, $this->nocache_calls );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( array(), $this->page_cache->headers );

		// Output has started; a shortcode lists products and they are priced.
		$this->page_cache->sent = true;
		$filter->on_shortcode_results( (object) array( 'ids' => array( 1, 2 ) ) );

		$this->assertCount( 2, $filter->applied_prices() );
		$this->assertTrue( $this->page_cache->is_applied() );
		$this->assertSame( array(), $this->page_cache->headers, 'X-PriceRules can no longer be sent.' );
		$this->assertSame( 1, $this->nocache_calls );
	}

	public function test_a_customer_page_is_uncacheable_with_listing_prices_switched_off(): void {
		$this->options[ Settings::LISTING_PRICES ] = 'no';
		$this->main_query( range( 1, 4 ) );

		$this->filter()->prepare();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 1, $this->nocache_calls );
		$this->assertSame( array(), $this->page_cache->headers );
	}

	public function test_the_call_is_logged_as_listing_prices_without_skus_or_prices(): void {
		$this->main_query( range( 1, 3 ) );
		$this->responses[] = self::answer_all( 8.0 );

		$this->filter()->prepare();

		$entry = $this->api_log->entries()[0];
		$this->assertSame( ApiLog::KIND_LISTING, $entry['kind'] );
		$this->assertSame( 3, $entry['lines'] );
		$this->assertSame( ApiLog::RESULT_OK, $entry['result'] );
		$this->assertArrayHasKey( 'duration_ms', $entry );
		$stored = json_encode( $this->transients[ ApiLog::TRANSIENT ][0] );
		$this->assertStringNotContainsString( 'SKU-', $stored );
		$this->assertStringNotContainsString( '"8"', $stored );
	}

	public function test_a_failed_listing_call_is_logged_too(): void {
		$this->main_query( range( 1, 2 ) );
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

		$this->filter()->prepare();

		$entry = $this->api_log->entries()[0];
		$this->assertSame( ApiLog::KIND_LISTING, $entry['kind'] );
		$this->assertSame( 'timeout', $entry['result'] );
		$this->assertSame( 2, $entry['lines'] );
	}

	public function test_prices_are_left_alone_while_the_cart_is_totalled(): void {
		$this->main_query( array( 1 ) );
		$this->responses[] = self::answer_all( 8.0 );
		$filter            = $this->filter();
		$filter->prepare();

		$filter->start_totals();
		$this->assertSame( '10', $filter->filter_price( '10', $this->products[1] ) );
		$filter->end_totals();
		$this->assertSame( '8', $filter->filter_price( '10', $this->products[1] ) );
	}

	public function test_it_hooks_where_listings_become_known(): void {
		$filter = $this->filter();

		$filter->register();

		$this->assertSame( 30, has_action( 'template_redirect', array( $filter, 'prepare' ) ) );
		$this->assertNotFalse( has_filter( 'the_posts', array( $filter, 'on_posts' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_shortcode_products_query_results', array( $filter, 'on_shortcode_results' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_before_template_part', array( $filter, 'on_template_part' ) ) );
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', array( $filter, 'filter_price' ) ), 'The price filter is only added once a price applies.' );
	}
}
