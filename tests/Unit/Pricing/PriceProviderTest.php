<?php
/**
 * Price provider: cache first, one call for the rest, failures never cached.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Pricing;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Api\PriceQuote;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Tests\TestCase;

class PriceProviderTest extends TestCase {

	private PriceCache $cache;
	private PriceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->cache    = new PriceCache( 'scope', 300 );
		$this->provider = new PriceProvider( new Client( self::API_KEY, new Logger(), 'https://api.test/v1' ), $this->cache );
	}

	public function test_cached_prices_make_no_request(): void {
		$this->cache->set( '42', 10, 'A', 1, new PriceQuote( '8', 'MOST_SPECIFIC_RULE' ) );

		$quotes = $this->provider->quotes( '42', array( 10 => 'A' ) );

		$this->assertSame( '8', $quotes[10]->price );
		$this->assertSame( array(), $this->requests );
	}

	public function test_only_missing_products_are_requested_in_one_call(): void {
		$this->cache->set( '42', 10, 'A', 1, new PriceQuote( '8', 'MOST_SPECIFIC_RULE' ) );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'B', 7.0 ), self::item( 'C', 10.0, 'NO_RULE' ) ) ) );

		$quotes = $this->provider->quotes(
			'42',
			array(
				10 => 'A',
				11 => 'B',
				12 => 'C',
			)
		);

		$this->assertCount( 1, $this->requests );
		$sent = array_column( json_decode( $this->requests[0][1]['body'], true )['products'], 'sku' );
		$this->assertSame( array( 'B', 'C' ), $sent );
		$this->assertSame( '7', $quotes[11]->price );
		$this->assertFalse( $quotes[12]->has_price() );
	}

	public function test_no_price_answers_are_cached_too(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'C', 10.0, 'NO_RULE' ) ) ) );

		$this->provider->quotes( '42', array( 12 => 'C' ) );
		$this->provider->quotes( '42', array( 12 => 'C' ) );

		$this->assertCount( 1, $this->requests );
	}

	public function test_failures_are_not_cached(): void {
		$this->responses[] = self::http( 500, array( 'success' => false ) );

		$this->assertSame( array(), $this->provider->quotes( '42', array( 10 => 'A' ) ) );
		$this->assertNull( $this->cache->get( '42', 10, 'A', 1 ) );
	}

	public function test_variations_sharing_a_sku_are_sent_once(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'SHIRT', 15.0 ) ) ) );

		$quotes = $this->provider->quotes(
			'42',
			array(
				20 => 'SHIRT',
				21 => 'SHIRT',
			)
		);

		$this->assertCount( 1, json_decode( $this->requests[0][1]['body'], true )['products'] );
		$this->assertSame( '15', $quotes[20]->price );
		$this->assertSame( '15', $quotes[21]->price );
	}
}
