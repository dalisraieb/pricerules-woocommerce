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

		$cache->send_pending();

		$this->assertSame( array(), $cache->headers );
		$this->assertSame( 0, $this->nocache_calls );
		$this->assertFalse( $cache->is_applied() );
	}

	public function test_the_applied_header_is_sent_once_and_carries_no_customer_data(): void {
		$cache = new RecordingPageCache();

		$cache->mark_applied();
		$cache->mark_applied();
		$cache->send_pending();

		$this->assertSame( array( 'X-PriceRules: applied' ), $cache->headers );
		$this->assertSame( 'X-PriceRules: applied', PageCache::APPLIED_HEADER );
		$this->assertTrue( $cache->is_applied() );
	}

	public function test_no_cache_headers_are_sent_once(): void {
		$cache = new RecordingPageCache();

		$cache->disable();
		$cache->disable();
		$cache->send_pending();

		$this->assertSame( 1, $this->nocache_calls );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( array(), $cache->headers, 'Uncacheable alone does not claim a price was applied.' );
	}

	public function test_headers_due_after_output_started_are_sent_on_shutdown(): void {
		$cache       = new RecordingPageCache();
		$cache->sent = true;

		$cache->disable();
		$cache->mark_applied();
		$this->assertSame( array(), $cache->headers );
		$this->assertSame( 0, $this->nocache_calls );

		// Shutdown, while the page is still in the output buffer.
		$cache->sent = false;
		$cache->send_pending();

		$this->assertSame( array( 'X-PriceRules: applied' ), $cache->headers );
		$this->assertSame( 1, $this->nocache_calls );
	}

	public function test_if_output_reached_the_browser_only_donotcachepage_remains(): void {
		$cache       = new RecordingPageCache();
		$cache->sent = true;

		$cache->disable();
		$cache->mark_applied();
		$cache->send_pending();

		$this->assertSame( array(), $cache->headers );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_output_is_held_once_and_only_while_headers_can_be_sent(): void {
		$cache = new RecordingPageCache();
		$cache->hold_output();
		$cache->hold_output();
		$this->assertSame( 1, $cache->buffers );

		$late       = new RecordingPageCache();
		$late->sent = true;
		$late->hold_output();
		$this->assertSame( 0, $late->buffers );
	}
}
