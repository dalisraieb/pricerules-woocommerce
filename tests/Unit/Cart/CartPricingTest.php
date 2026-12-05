<?php
/**
 * Cart prices: one request, same safety rules as product pages, nothing written.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Cart;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\ProductPriceFilter;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\CartTestCase;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\Support\RecordingPageCache;
use Brain\Monkey\Functions;

class CartPricingTest extends CartTestCase {

	private function price_of( CartPricing $pricing, object $cart, string $key ) {
		$product = $cart->get_cart()[ $key ]['data'];
		return $pricing->filter_price( $product->get_price( 'edit' ), $product );
	}

	public function test_all_lines_are_priced_in_one_request_at_their_cart_quantity(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 12 ), self::qitem( 'NUT-5', 2.5, 3 ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart(
			array(
				'a' => array( 10, 12 ),
				'b' => array( 11, 3 ),
			)
		);

		$pricing->apply( $cart );

		$this->assertCount( 1, $this->requests );
		$this->assertSame(
			array(
				array(
					'sku'      => 'BOLT-10',
					'quantity' => 12,
				),
				array(
					'sku'      => 'NUT-5',
					'quantity' => 3,
				),
			),
			$this->sent_products()
		);
		$this->assertSame( Client::TIMEOUT, $this->requests[0][1]['timeout'] );
		$this->assertSame( '8', $this->price_of( $pricing, $cart, 'a' ) );
		$this->assertSame( '2.5', $this->price_of( $pricing, $cart, 'b' ) );
	}

	public function test_a_priced_cart_sends_the_applied_header(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$page_cache        = new RecordingPageCache();

		$this->cart_pricing( $page_cache )->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array( 'X-PriceRules: applied' ), $page_cache->headers );
	}

	public function test_a_cart_without_a_pricerules_price_has_no_applied_header(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 10.0, 1, 'NO_RULE' ) ) ) );
		$page_cache        = new RecordingPageCache();

		$this->cart_pricing( $page_cache )->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array(), $page_cache->headers );
	}

	public function test_a_guest_cart_has_no_applied_header(): void {
		$this->login( 0 );
		$page_cache = new RecordingPageCache();

		$this->cart_pricing( $page_cache )->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $page_cache->headers );
	}

	public function test_lines_without_a_sku_are_skipped_and_keep_their_price(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart(
			array(
				'a' => array( 10, 1 ),
				'c' => array( 12, 1 ),
			)
		);

		$pricing->apply( $cart );

		$this->assertSame( array( 'BOLT-10' ), array_column( $this->sent_products(), 'sku' ) );
		$this->assertSame( '7', $this->price_of( $pricing, $cart, 'c' ) );
		$this->assertNull( $pricing->line( 'c' )['quote'] );
	}

	public function test_a_cart_of_only_sku_less_lines_makes_no_request(): void {
		$pricing = $this->cart_pricing();

		$pricing->apply( $this->cart( array( 'c' => array( 12, 2 ) ) ) );

		$this->assertSame( array(), $this->requests );
		$this->assertFalse( $pricing->was_unavailable() );
	}

	public function test_one_sku_in_two_lines_is_asked_once_at_the_total_quantity(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 7.0, 15 ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart(
			array(
				'a' => array( 10, 10 ),
				'b' => array( 10, 5 ),
			)
		);

		$pricing->apply( $cart );

		$this->assertSame(
			array(
				array(
					'sku'      => 'BOLT-10',
					'quantity' => 15,
				),
			),
			$this->sent_products()
		);
		$this->assertSame( '7', $this->price_of( $pricing, $cart, 'a' ) );
		$this->assertSame( '7', $this->price_of( $pricing, $cart, 'b' ) );
	}

	public function test_only_the_carts_own_product_objects_are_priced(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing           = $this->cart_pricing();
		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		// The same product, loaded elsewhere in the request (product page, related products…).
		$this->assertSame( '10', $pricing->filter_price( '10', $this->products[10] ) );
		$this->assertFalse( $pricing->owns( $this->products[10] ) );
	}

	public function test_totalling_again_in_the_same_request_makes_no_second_request(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart( array( 'a' => array( 10, 2 ) ) );

		$pricing->apply( $cart );
		$pricing->apply( $cart );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '8', $this->price_of( $pricing, $cart, 'a' ) );
	}

	public function test_guests_make_no_request_and_keep_woocommerce_prices(): void {
		$this->login( 0 );
		$pricing = $this->cart_pricing();
		$cart    = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( '10', $this->price_of( $pricing, $cart, 'a' ) );
		$this->assertSame( '', $pricing->customer_id() );
	}

	public function test_switched_off_makes_no_request(): void {
		$this->options[ Settings::ENABLED ] = 'no';
		$pricing                            = $this->cart_pricing();

		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array(), $this->requests );
	}

	public function test_test_mode_keeps_woocommerce_prices_for_customers(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$pricing                              = $this->cart_pricing();
		$cart                                 = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( '10', $this->price_of( $pricing, $cart, 'a' ) );
	}

	public function test_test_mode_prices_the_cart_for_administrators(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';
		$this->login( 42, true );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertSame( '8', $this->price_of( $pricing, $cart, 'a' ) );
	}

	/**
	 * @dataProvider failures
	 *
	 * @param mixed $response What the API answered.
	 */
	public function test_on_failure_the_cart_keeps_woocommerce_prices( $response ): void {
		$this->responses[] = $response;
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart(
			array(
				'a' => array( 10, 1 ),
				'b' => array( 11, 1 ),
			)
		);

		$pricing->apply( $cart );

		$this->assertCount( 1, $this->requests, 'No retry.' );
		$this->assertTrue( $pricing->was_unavailable() );
		$this->assertSame( '10', $this->price_of( $pricing, $cart, 'a' ) );
		$this->assertSame( '3', $this->price_of( $pricing, $cart, 'b' ) );
	}

	public static function failures(): array {
		return array(
			'timeout'      => array( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) ),
			'500'          => array( self::http( 500, array( 'success' => false ) ) ),
			'503'          => array( self::http( 503, array( 'success' => false ), array( 'Retry-After' => '10' ) ) ),
			'invalid JSON' => array( self::http( 200, '{not json' ) ),
		);
	}

	public function test_no_rule_keeps_the_woocommerce_price_without_counting_as_unavailable(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 10.0, 1, 'NO_RULE' ) ) ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertFalse( $pricing->was_unavailable() );
		$this->assertSame( '10', $this->price_of( $pricing, $cart, 'a' ) );
	}

	public function test_more_than_500_skus_make_no_request_and_keep_woocommerce_prices(): void {
		$lines = array();
		for ( $i = 1000; $i < 1501; $i++ ) {
			$this->products[ $i ] = new FakeProduct( $i, 'SKU-' . $i, '5' );
			$lines[ 'k' . $i ]    = array( $i, 1 );
		}
		$pricing = $this->cart_pricing();
		$cart    = $this->cart( $lines );

		$pricing->apply( $cart );

		$this->assertSame( array(), $this->requests );
		$this->assertTrue( $pricing->was_unavailable() );
		$this->assertSame( '5', $this->price_of( $pricing, $cart, 'k1000' ) );
	}

	public function test_500_skus_go_in_one_request(): void {
		$lines = array();
		$items = array();
		for ( $i = 1000; $i < 1500; $i++ ) {
			$this->products[ $i ] = new FakeProduct( $i, 'SKU-' . $i, '5' );
			$lines[ 'k' . $i ]    = array( $i, 1 );
			$items[]              = self::qitem( 'SKU-' . $i, 4.0, 1 );
		}
		$this->responses[] = self::http( 200, self::resolve_body( $items ) );
		$pricing           = $this->cart_pricing();
		$cart              = $this->cart( $lines );

		$pricing->apply( $cart );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 500, $this->sent_products() );
		$this->assertSame( '4', $this->price_of( $pricing, $cart, 'k1499' ) );
	}

	public function test_a_lower_active_sale_price_is_kept_and_logged(): void {
		// On sale in WooCommerce: regular 10, active price = sale price 7.5.
		$this->products[10]             = new FakeProduct( 10, 'BOLT-10', '7.5' );
		$this->products[10]->sale_price = '7.5';
		$this->responses[]              = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing                        = $this->cart_pricing();
		$cart                           = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertSame( '7.5', $this->price_of( $pricing, $cart, 'a' ) );
		$this->assertNull( $pricing->line( 'a' )['quote'], 'No PriceRules price was applied.' );
		$this->assertContains( array( 'info', 'WooCommerce sale price is lower than the PriceRules price; the sale price is kept. {"product_id":10,"sale_price":"7.5","pricerules_price":"8"}' ), $this->log );
	}

	public function test_a_higher_sale_price_loses_to_the_pricerules_price(): void {
		$this->products[10]->sale_price = '9';
		$this->responses[]              = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing                        = $this->cart_pricing();
		$cart                           = $this->cart( array( 'a' => array( 10, 1 ) ) );

		$pricing->apply( $cart );

		$this->assertSame( '8', $this->price_of( $pricing, $cart, 'a' ) );
	}

	public function test_the_reason_is_shown_under_the_line_when_enabled(): void {
		$this->options[ Settings::SHOW_REASON ] = 'yes';
		$this->responses[]                      = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ), self::qitem( 'NUT-5', 3.0, 1, 'NO_RULE' ) ) ) );
		$pricing                                = $this->cart_pricing();
		$pricing->apply(
			$this->cart(
				array(
					'a' => array( 10, 1 ),
					'b' => array( 11, 1 ),
				)
			)
		);

		$data = $pricing->reason_note( array(), array( 'key' => 'a' ) );

		$this->assertSame(
			array(
				array(
					'key'     => 'Price',
					'value'   => 'Your contract price',
					'display' => 'Your contract price',
				),
			),
			$data
		);
		$this->assertSame( array(), $pricing->reason_note( array(), array( 'key' => 'b' ) ), 'No note without a PriceRules price.' );
	}

	public function test_the_reason_is_hidden_when_the_setting_is_off(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing           = $this->cart_pricing();
		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array(), $pricing->reason_note( array(), array( 'key' => 'a' ) ) );
	}

	public function test_reason_labels_never_show_rule_names(): void {
		$this->assertSame( 'Your customer group price', CartPricing::reason_label( 'CUSTOMER_GROUP_SKU_RULE' ) );
		$this->assertSame( 'Business price', CartPricing::reason_label( 'DEFAULT_RULE' ) );
		$this->assertSame( 'Your best available price', CartPricing::reason_label( 'LOWEST_PRICE_WINS' ) );
	}

	public function test_the_prices_shown_are_remembered_in_the_session(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing           = $this->cart_pricing();

		$pricing->apply(
			$this->cart(
				array(
					'a' => array( 10, 1 ),
					'c' => array( 12, 1 ),
				)
			)
		);

		$this->assertSame(
			array(
				'a' => '8',
				'c' => '7',
			),
			$this->session->data[ CartPricing::SEEN_SESSION_KEY ]
		);
	}

	public function test_placing_an_order_does_not_overwrite_what_the_customer_saw(): void {
		$this->session->data[ CartPricing::SEEN_SESSION_KEY ] = array( 'a' => '9' );
		$this->responses[]                                    = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$pricing                                              = $this->cart_pricing();
		$pricing->start_placing_order();

		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );

		$this->assertSame( array( 'a' => '9' ), $pricing->seen() );
	}

	public function test_product_page_prices_never_touch_cart_objects(): void {
		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 10 );
		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $this->products[ (int) $id ] ?? false );
		Functions\when( 'nocache_headers' )->justReturn( null );

		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 1 ) ) ) );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 6.0, 50 ) ) ) );

		$settings     = new Settings();
		$detector     = new ConflictDetector();
		$gate         = new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );
		$provider     = new PriceProvider( new Client( self::API_KEY, new Logger(), 'https://api.test/v1' ), new PriceCache( 'scope', 300 ) );
		$pricing      = new CartPricing( $gate, $provider, new \PriceRules\WooCommerce\Pricing\SalePriceGuard( new Logger() ), $settings );
		$page_cache   = new class() extends PageCache {
			public function disable(): void {}
		};
		$product_page = new ProductPriceFilter( $gate, $provider, $page_cache, $pricing );

		$product_page->prepare();
		$cart = $this->cart( array( 'a' => array( 10, 50 ) ) );
		$pricing->apply( $cart );
		$cart_object = $cart->get_cart()['a']['data'];

		// The page's product shows the quantity-1 price; the cart line keeps its own (quantity 50).
		$this->assertSame( '8', $product_page->filter_price( '10', $this->products[10] ) );
		$this->assertSame( '10', $product_page->filter_price( '10', $cart_object ) );
		$this->assertSame( '6', $pricing->filter_price( '10', $cart_object ) );
	}
}
