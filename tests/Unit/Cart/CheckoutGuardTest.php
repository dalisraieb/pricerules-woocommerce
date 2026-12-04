<?php
/**
 * Placing an order: prices confirmed once more, outages handled by the setting, changes never silent.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Cart;

use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Cart\CheckoutGuard;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\CartTestCase;

class CheckoutGuardTest extends CartTestCase {

	private CartPricing $pricing;

	private object $cart;

	protected function setUp(): void {
		parent::setUp();
		$this->pricing = $this->cart_pricing();
		$this->cart    = $this->cart(
			array(
				'a' => array( 10, 2 ),
				'b' => array( 11, 1 ),
			)
		);
	}

	private function guard(): CheckoutGuard {
		return new CheckoutGuard( $this->pricing, new Settings(), new Logger() );
	}

	/**
	 * The customer views the cart (prices cached and remembered), then places the order.
	 *
	 * @param float $bolt Bolt price shown.
	 */
	private function view_then_place( float $bolt = 8.0 ): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', $bolt, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->pricing->apply( $this->cart );

		// The order request: a new request object, totals recalculated from the cache.
		$this->pricing = $this->cart_pricing();
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );
	}

	public function test_unchanged_prices_let_the_order_through_after_one_fresh_request(): void {
		$this->view_then_place();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$guard             = $this->guard();
		$errors            = new \WP_Error();

		$guard->validate_classic( array(), $errors );
		$guard->problems();

		$this->assertSame( array(), $errors->added );
		$this->assertCount( 2, $this->requests, 'One request for the view, one fresh request at placement (cache bypassed), none repeated.' );
	}

	public function test_a_changed_price_stops_the_order_with_a_notice(): void {
		$this->view_then_place();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$errors            = new \WP_Error();

		$this->guard()->validate_classic( array(), $errors );

		$this->assertSame(
			array(
				array( CheckoutGuard::ERROR_PRICE_CHANGED, 'The price of Product BOLT-10 has changed from €8.00 to €9.00. Your order has not been placed: please check your order and place it again.' ),
			),
			$errors->added
		);
		$this->assertTrue( $this->session->data['refresh_totals'] );
	}

	public function test_after_a_change_the_new_price_is_shown_and_the_next_attempt_goes_through(): void {
		$this->view_then_place();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->assertNotSame( array(), $this->guard()->problems() );

		// The checkout refreshes: the fresh answer was cached, so the customer now sees 9.
		$this->pricing = $this->cart_pricing();
		$this->pricing->apply( $this->cart );
		$this->assertSame( '9', $this->pricing->seen()['a'] );

		$this->pricing = $this->cart_pricing();
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );

		$this->assertSame( array(), $this->guard()->problems() );
	}

	public function test_a_price_charged_differently_from_what_was_shown_stops_the_order(): void {
		// Shown 8, but the cache entry expired and the order request priced it at 9.
		$this->session->data[ CartPricing::SEEN_SESSION_KEY ] = array(
			'a' => '8',
			'b' => '2.5',
		);
		$this->pricing->start_placing_order();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->pricing->apply( $this->cart );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );

		$problems = $this->guard()->problems();

		$this->assertCount( 1, $problems[ CheckoutGuard::ERROR_PRICE_CHANGED ] );
	}

	public function test_unavailable_blocks_the_order_by_default(): void {
		$this->view_then_place();
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		$errors            = new \WP_Error();

		$this->guard()->validate_classic( array(), $errors );

		$this->assertSame( array( CheckoutGuard::ERROR_UNAVAILABLE ), array_column( $errors->added, 0 ) );
		$this->assertStringContainsString( 'has not been placed', $errors->added[0][1] );
		$this->assertCount( 2, $this->requests, 'One fresh request at placement, no retry.' );
	}

	public function test_block_is_the_default_setting(): void {
		$this->assertSame( Settings::CHECKOUT_BLOCK, ( new Settings() )->checkout_fallback() );
		$this->options[ Settings::CHECKOUT_FALLBACK ] = 'something-else';
		$this->assertSame( Settings::CHECKOUT_BLOCK, ( new Settings() )->checkout_fallback() );
	}

	public function test_use_woocommerce_prices_stops_once_when_pricerules_prices_were_shown(): void {
		$this->options[ Settings::CHECKOUT_FALLBACK ] = Settings::CHECKOUT_USE_WOOCOMMERCE;
		$this->view_then_place();
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

		$problems = $this->guard()->problems();

		// The customer saw 8 and 2.5; WooCommerce prices are 10 and 3: never charged silently.
		$this->assertArrayNotHasKey( CheckoutGuard::ERROR_UNAVAILABLE, $problems );
		$this->assertCount( 2, $problems[ CheckoutGuard::ERROR_PRICE_CHANGED ] );
		$cache = new PriceCache( 'scope', 300 );
		$this->assertArrayNotHasKey( $cache->key( '42', 10, 'BOLT-10', 2 ), $this->transients, 'Cached prices are forgotten so WooCommerce prices are shown next.' );
	}

	public function test_use_woocommerce_prices_places_the_order_when_they_were_shown(): void {
		$this->options[ Settings::CHECKOUT_FALLBACK ] = Settings::CHECKOUT_USE_WOOCOMMERCE;
		// The cart view already fell back to WooCommerce prices.
		$this->responses[] = self::http( 503, array( 'success' => false ) );
		$this->pricing->apply( $this->cart );
		$this->assertSame(
			array(
				'a' => '10',
				'b' => '3',
			),
			$this->pricing->seen()
		);

		// Placement: the client is paused after the 503, so no request is made and nothing changes.
		$this->pricing = $this->cart_pricing();
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );

		$this->assertSame( array(), $this->guard()->problems() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_guests_are_never_checked(): void {
		$this->login( 0 );
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );

		$this->assertSame( array(), $this->guard()->problems() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_store_api_checkout_is_stopped_with_an_exception(): void {
		$this->view_then_place();
		$this->responses[] = new \WP_Error( 'http_request_failed', 'timed out' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'has not been placed' );

		$this->guard()->validate_store_api( null );
	}

	/**
	 * The customer saw PriceRules prices; by the time they place the order the cached prices have
	 * expired and PriceRules is down, so the order request's cart is totalled at WooCommerce prices.
	 */
	private function view_then_place_during_an_outage(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->pricing->apply( $this->cart );

		$this->transients  = array_filter( $this->transients, fn( $key ) => 0 !== strpos( $key, PriceCache::PREFIX ), ARRAY_FILTER_USE_KEY );
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		$this->pricing = $this->cart_pricing();
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );
	}

	public function test_block_checkout_reports_an_outage_on_the_first_attempt_not_a_price_change(): void {
		$this->view_then_place_during_an_outage();
		$this->assertTrue( $this->pricing->was_unavailable() );
		$errors = new \WP_Error();

		// The Store API validates the cart right after totalling it, before it compares order totals.
		$this->guard()->validate_store_api_cart( $errors, null );

		$this->assertSame(
			array( array( CheckoutGuard::ERROR_UNAVAILABLE, CheckoutGuard::unavailable_message() ) ),
			$errors->added
		);
		$this->assertCount( 2, $this->requests, 'The failed cart request only: PriceRules is not asked again.' );
	}

	public function test_block_mode_never_turns_a_fallen_back_cart_into_a_price_change(): void {
		// The order request's cart got no answer (a 400 starts no pause), then PriceRules would answer
		// again: the cart now charges WooCommerce prices the customer never saw. Comparing would say
		// "changed from €8.00 to €8.00"; the customer is told PriceRules is unavailable instead.
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->pricing->apply( $this->cart );
		$this->transients  = array_filter( $this->transients, fn( $key ) => 0 !== strpos( $key, PriceCache::PREFIX ), ARRAY_FILTER_USE_KEY );
		$this->responses[] = self::http( 400, array( 'success' => false, 'error' => array( 'code' => 'VALIDATION_ERROR' ) ) );
		$this->pricing     = $this->cart_pricing();
		$this->pricing->start_placing_order();
		$this->pricing->apply( $this->cart );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );

		$problems = $this->guard()->problems();

		$this->assertSame( array( CheckoutGuard::ERROR_UNAVAILABLE ), array_keys( $problems ) );
		$this->assertCount( 2, $this->requests );
	}

	public function test_classic_checkout_reports_an_outage_on_the_first_attempt_too(): void {
		$this->view_then_place_during_an_outage();
		$errors = new \WP_Error();

		$this->guard()->validate_classic( array(), $errors );

		$this->assertSame( array( CheckoutGuard::ERROR_UNAVAILABLE ), array_column( $errors->added, 0 ) );
	}

	public function test_use_woocommerce_prices_still_shows_the_changed_prices_after_an_outage(): void {
		$this->options[ Settings::CHECKOUT_FALLBACK ] = Settings::CHECKOUT_USE_WOOCOMMERCE;
		$this->view_then_place_during_an_outage();

		$problems = $this->guard()->problems();

		$this->assertArrayNotHasKey( CheckoutGuard::ERROR_UNAVAILABLE, $problems );
		$this->assertCount( 2, $problems[ CheckoutGuard::ERROR_PRICE_CHANGED ] );
	}

	public function test_block_checkout_keeps_the_price_changed_message_for_real_changes(): void {
		$this->view_then_place();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 9.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$errors            = new \WP_Error();

		$this->guard()->validate_store_api_cart( $errors, null );

		$this->assertSame( array( CheckoutGuard::ERROR_PRICE_CHANGED ), array_column( $errors->added, 0 ) );
		$this->assertStringContainsString( 'from €8.00 to €9.00', $errors->added[0][1] );
	}

	public function test_store_api_cart_validation_is_skipped_unless_an_order_is_placed(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$this->pricing->apply( $this->cart );
		$errors = new \WP_Error();

		// GET /cart, add-to-cart and other Store API requests validate the cart too.
		$this->guard()->validate_store_api_cart( $errors, null );

		$this->assertSame( array(), $errors->added );
		$this->assertCount( 1, $this->requests );
	}

	public function test_both_block_checkout_check_points_share_one_fresh_request(): void {
		$this->view_then_place();
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ), self::qitem( 'NUT-5', 2.5, 1 ) ) ) );
		$guard             = $this->guard();
		$errors            = new \WP_Error();

		$guard->validate_store_api_cart( $errors, null );
		$guard->validate_store_api( null );

		$this->assertSame( array(), $errors->added );
		$this->assertCount( 2, $this->requests );
	}

	public function test_the_cart_validation_hook_is_registered(): void {
		\Brain\Monkey\Actions\expectAdded( 'woocommerce_store_api_cart_errors' )->once()->with( \Mockery::type( 'array' ), 20, 2 );

		$this->guard()->register();
	}

	public function test_only_a_store_api_checkout_post_marks_an_order_placement(): void {
		$guard = $this->guard();

		$guard->mark_store_api_checkout( null, null, $this->rest_request( 'GET', '/wc/store/v1/checkout' ) );
		$guard->mark_store_api_checkout( null, null, $this->rest_request( 'POST', '/wc/store/v1/cart/add-item' ) );
		$this->assertFalse( $this->pricing->is_placing_order() );

		$this->assertSame( 'response', $guard->mark_store_api_checkout( 'response', null, $this->rest_request( 'POST', '/wc/store/v1/checkout' ) ) );
		$this->assertTrue( $this->pricing->is_placing_order() );
	}

	private function rest_request( string $method, string $route ): object {
		return new class( $method, $route ) {
			public function __construct( private string $method, private string $route ) {}

			public function get_method(): string {
				return $this->method;
			}

			public function get_route(): string {
				return $this->route;
			}
		};
	}
}
