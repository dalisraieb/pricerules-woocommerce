<?php
/**
 * API client: prices, fallbacks, time budget, circuit breaker.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Api;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Tests\TestCase;

class ClientTest extends TestCase {

	private function client( string $key = self::API_KEY ): Client {
		return new Client( $key, new Logger(), 'https://api.test/v1' );
	}

	public function test_a_matched_rule_gives_its_final_price(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'BOLT-10', 8.0 ) ) ) );

		$quotes = $this->client()->resolve( '42', array( 'BOLT-10' => 1 ) );

		$this->assertSame( '8', $quotes['BOLT-10']->price );
		$this->assertSame( 'MOST_SPECIFIC_RULE', $quotes['BOLT-10']->match_reason );
		$this->assertSame( 'Contract', $quotes['BOLT-10']->rule_name );
	}

	public function test_sub_cent_prices_keep_four_decimals(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'SCREW', 0.0115 ) ) ) );

		$this->assertSame( '0.0115', $this->client()->resolve( '42', array( 'SCREW' => 1 ) )['SCREW']->price );
	}

	public function test_request_shape_auth_header_and_time_budget(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'A', 5.0 ) ) ) );

		$this->client()->resolve( '42', array( 'A' => 3 ) );

		[ $url, $args ] = $this->requests[0];
		$this->assertSame( 'https://api.test/v1/pricing/resolve', $url );
		$this->assertSame( 'Bearer ' . self::API_KEY, $args['headers']['Authorization'] );
		$this->assertGreaterThanOrEqual( 2.0, $args['timeout'] );
		$this->assertLessThanOrEqual( 3.0, $args['timeout'] );
		$this->assertLessThanOrEqual( 3.0, $args['connect_timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame(
			array(
				'customer_id' => '42',
				'products'    => array(
					array(
						'sku'      => 'A',
						'quantity' => 3,
					),
				),
				'mode'        => 'business',
			),
			json_decode( $args['body'], true )
		);
	}

	public function test_only_one_attempt_is_made_on_failure(): void {
		$this->responses[] = self::http( 503, array( 'success' => false ), array( 'Retry-After' => '10' ) );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'A', 5.0 ) ) ) );

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_no_rule_and_unknown_product_keep_the_woocommerce_price(): void {
		$this->responses[] = self::http(
			200,
			self::resolve_body(
				array(
					self::item( 'A', 10.0, 'NO_RULE' ),
					self::item( 'B', 10.0, 'RULE_EXCEEDS_BASE_PRICE' ),
					self::item( 'C', null, 'PRODUCT_NOT_FOUND' ),
				)
			)
		);

		$quotes = $this->client()->resolve(
			'42',
			array(
				'A' => 1,
				'B' => 1,
				'C' => 1,
			)
		);

		$this->assertFalse( $quotes['A']->has_price() );
		$this->assertFalse( $quotes['B']->has_price() );
		$this->assertFalse( $quotes['C']->has_price() );
	}

	public function test_an_unknown_customer_keeps_the_woocommerce_price(): void {
		// The API prices unknown customers as anonymous (rules for everyone): not their price.
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'A', 9.0, 'DEFAULT_RULE' ) ), false ) );

		$quote = $this->client()->resolve( '42', array( 'A' => 1 ) )['A'];

		$this->assertFalse( $quote->has_price() );
		$this->assertSame( 'CUSTOMER_NOT_FOUND', $quote->match_reason );
	}

	public function test_timeout_returns_no_price_logs_and_pauses_calls(): void {
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2500 milliseconds' );

		$client = $this->client();
		$this->assertNull( $client->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertSame( 'error', $this->log[0][0] );
		$this->assertStringContainsString( 'timed out', $this->log[0][1] );

		// Paused: the next call doesn't reach the network.
		$this->assertTrue( $client->in_backoff() );
		$this->assertNull( $client->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_500_returns_no_price(): void {
		$this->responses[] = self::http(
			500,
			array(
				'success' => false,
				'error'   => array( 'code' => 'INTERNAL_ERROR' ),
			)
		);

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertStringContainsString( '"status":500', $this->log[0][1] );
		$this->assertStringContainsString( 'INTERNAL_ERROR', $this->log[0][1] );
	}

	public function test_503_never_waits_for_retry_after(): void {
		$this->responses[] = self::http(
			503,
			array(
				'success' => false,
				'error'   => array(
					'code'    => 'PRICING_ENGINE_UNAVAILABLE',
					'details' => array( 'reason' => 'cache_rebuilding' ),
				),
			),
			array( 'Retry-After' => '15' )
		);

		$started = microtime( true );
		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertLessThan( 1.0, microtime( true ) - $started );

		$backoff = $this->backoff();
		$this->assertSame( 15, $backoff[1] );
		$this->assertStringContainsString( 'PRICING_ENGINE_UNAVAILABLE', $this->log[0][1] );
	}

	public function test_429_pause_is_capped(): void {
		$this->responses[] = self::http(
			429,
			array(
				'success' => false,
				'error'   => array( 'code' => 'RATE_LIMIT_EXCEEDED' ),
			),
			array( 'Retry-After' => '3600' )
		);

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertSame( Client::MAX_BACKOFF, $this->backoff()[1] );
	}

	public function test_monthly_limit_pauses_longer(): void {
		$this->responses[] = self::http(
			429,
			array(
				'success' => false,
				'error'   => array( 'code' => 'MONTHLY_LIMIT_REACHED' ),
			)
		);

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertSame( Client::QUOTA_BACKOFF, $this->backoff()[1] );
	}

	public function test_401_returns_no_price_and_flags_the_key(): void {
		$this->responses[] = self::http(
			401,
			array(
				'success' => false,
				'error'   => array( 'code' => 'UNAUTHORIZED' ),
			),
			array( 'WWW-Authenticate' => 'Bearer' )
		);

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertArrayHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients );
		$this->assertSame( Client::AUTH_BACKOFF, $this->backoff()[1] );
	}

	/**
	 * @dataProvider invalid_bodies
	 *
	 * @param string $body Raw response body.
	 */
	public function test_unexpected_bodies_return_no_price( string $body ): void {
		$this->responses[] = self::http( 200, $body );

		$this->assertNull( $this->client()->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertSame( 'error', $this->log[0][0] );
	}

	public static function invalid_bodies(): array {
		$wrong_sku    = self::resolve_body( array( self::item( 'OTHER', 5.0 ) ) );
		$no_items     = self::resolve_body( array() );
		$not_success  = array_merge( self::resolve_body( array( self::item( 'A', 5.0 ) ) ), array( 'success' => false ) );
		$string_price = self::resolve_body( array( array_merge( self::item( 'A', 5.0 ), array( 'final_price' => '5' ) ) ) );
		$negative     = self::resolve_body( array( self::item( 'A', -1.0 ) ) );
		$null_price   = self::resolve_body( array( self::item( 'A', null ) ) );
		$keyed_items  = self::resolve_body( array( 1 => self::item( 'A', 5.0 ) ) );

		return array(
			'invalid JSON'           => array( '{"success": true, "data": ' ),
			'HTML error page'        => array( '<html>Bad gateway</html>' ),
			'empty body'             => array( '' ),
			'JSON scalar'            => array( 'true' ),
			'item for another SKU'   => array( json_encode( $wrong_sku ) ),
			'missing items'          => array( json_encode( $no_items ) ),
			'success false'          => array( json_encode( $not_success ) ),
			'price as a string'      => array( json_encode( $string_price ) ),
			'negative price'         => array( json_encode( $negative ) ),
			'rule without a price'   => array( json_encode( $null_price ) ),
			'items as an object'     => array( json_encode( $keyed_items ) ),
		);
	}

	public function test_more_than_500_skus_are_not_sent(): void {
		$products = array();
		for ( $i = 0; $i <= Client::MAX_PRODUCTS; $i++ ) {
			$products[ "SKU-$i" ] = 1;
		}

		$this->assertNull( $this->client()->resolve( '42', $products ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_no_key_or_no_customer_makes_no_request(): void {
		$this->assertNull( $this->client( '' )->resolve( '42', array( 'A' => 1 ) ) );
		$this->assertNull( $this->client()->resolve( '', array( 'A' => 1 ) ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_key_never_reaches_the_log(): void {
		$this->responses[] = new \WP_Error( 'http_request_failed', 'Failed with header Authorization: Bearer ' . self::API_KEY );

		$this->client()->resolve( '42', array( 'A' => 1 ) );

		$this->assertNotEmpty( $this->log );
		foreach ( $this->log as [ , $message ] ) {
			$this->assertStringNotContainsString( self::API_KEY, $message );
		}
	}

	/**
	 * The backoff transient: [until, ttl].
	 */
	private function backoff(): array {
		foreach ( $this->transients as $name => $value ) {
			if ( str_starts_with( $name, Client::BACKOFF_TRANSIENT ) ) {
				return $value;
			}
		}
		$this->fail( 'No backoff was set' );
	}
}
