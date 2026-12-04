<?php
/**
 * Cache keys always include the customer.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Pricing;

use InvalidArgumentException;
use PriceRules\WooCommerce\Api\PriceQuote;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Tests\TestCase;

class PriceCacheTest extends TestCase {

	private PriceCache $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->cache = new PriceCache( 'scope', 300 );
	}

	public function test_different_customers_get_different_keys(): void {
		$this->assertNotSame(
			$this->cache->key( 'ACME', 10, 'BOLT-10', 1 ),
			$this->cache->key( 'OTHER', 10, 'BOLT-10', 1 )
		);
	}

	public function test_product_sku_and_quantity_are_part_of_the_key(): void {
		$base = $this->cache->key( 'ACME', 10, 'BOLT-10', 1 );

		$this->assertNotSame( $base, $this->cache->key( 'ACME', 11, 'BOLT-10', 1 ) );
		$this->assertNotSame( $base, $this->cache->key( 'ACME', 10, 'BOLT-11', 1 ) );
		$this->assertNotSame( $base, $this->cache->key( 'ACME', 10, 'BOLT-10', 12 ) );
		$this->assertNotSame( $base, ( new PriceCache( 'other-key', 300 ) )->key( 'ACME', 10, 'BOLT-10', 1 ) );
	}

	public function test_parts_cannot_run_into_each_other(): void {
		// "1" + "23" must not equal "12" + "3".
		$this->assertNotSame( $this->cache->key( '1', 23, 'X', 1 ), $this->cache->key( '12', 3, 'X', 1 ) );
	}

	public function test_a_key_without_a_customer_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->cache->key( '', 10, 'BOLT-10', 1 );
	}

	public function test_a_blank_customer_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->cache->key( '   ', 10, 'BOLT-10', 1 );
	}

	public function test_keys_fit_wordpress_transient_names(): void {
		$key = $this->cache->key( str_repeat( 'C', 500 ), 10, str_repeat( 'S', 500 ), 1 );

		$this->assertLessThanOrEqual( 172, strlen( $key ) );
		$this->assertStringStartsWith( PriceCache::PREFIX, $key );
	}

	public function test_one_customers_price_is_not_served_to_another(): void {
		$this->cache->set( 'ACME', 10, 'BOLT-10', 1, new PriceQuote( '8', 'MOST_SPECIFIC_RULE' ) );

		$this->assertSame( '8', $this->cache->get( 'ACME', 10, 'BOLT-10', 1 )?->price );
		$this->assertNull( $this->cache->get( 'OTHER', 10, 'BOLT-10', 1 ) );
	}

	public function test_entries_use_the_configured_ttl(): void {
		$this->cache->set( 'ACME', 10, 'BOLT-10', 1, new PriceQuote( '8', 'MOST_SPECIFIC_RULE' ) );

		$this->assertSame( 300, array_values( $this->transients )[0][1] );
	}

	public function test_garbage_in_the_cache_is_ignored(): void {
		$this->transients[ $this->cache->key( 'ACME', 10, 'BOLT-10', 1 ) ] = array( array( 'p' => 'not a number', 'm' => 'X' ), 300 );

		$this->assertNull( $this->cache->get( 'ACME', 10, 'BOLT-10', 1 ) );
	}
}
