<?php
/**
 * Page cache control and the X-PriceRules header.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Http;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Tests\Support\RecordingPageCache;
use PriceRules\WooCommerce\Tests\TestCase;

class PageCacheTest extends TestCase {

	private int $nocache_calls = 0;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'nocache_headers' )->alias(
			function () {
				++$this->nocache_calls;
			}
		);
	}

	public function test_nothing_is_sent_when_no_price_was_applied(): void {
		$cache = new RecordingPageCache();

		$this->assertSame( array(), $cache->headers );
		$this->assertSame( 0, $this->nocache_calls );
		$this->assertFalse( $cache->is_applied() );
	}

	public function test_the_applied_header_is_sent_once_and_carries_no_customer_data(): void {
		$cache = new RecordingPageCache();

		$cache->mark_applied();
		$cache->mark_applied();

		$this->assertSame( array( 'X-PriceRules: applied' ), $cache->headers );
		$this->assertSame( 'X-PriceRules: applied', PageCache::APPLIED_HEADER );
		$this->assertTrue( $cache->is_applied() );
	}

	public function test_no_cache_headers_are_sent_once(): void {
		$cache = new RecordingPageCache();

		$cache->disable();
		$cache->disable();

		$this->assertSame( 1, $this->nocache_calls );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( array(), $cache->headers, 'Uncacheable alone does not claim a price was applied.' );
	}

	public function test_after_output_started_only_donotcachepage_is_set_and_nothing_is_sent_later(): void {
		$cache       = new RecordingPageCache();
		$cache->sent = true;

		$cache->disable();
		$cache->mark_applied();

		$this->assertSame( array(), $cache->headers );
		$this->assertSame( 0, $this->nocache_calls );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertTrue( $cache->is_applied() );
	}

	public function test_page_cache_has_no_output_buffer_or_shutdown_step(): void {
		$this->assertFalse( method_exists( PageCache::class, 'hold_output' ) );
		$this->assertFalse( method_exists( PageCache::class, 'send_pending' ) );
	}
}
