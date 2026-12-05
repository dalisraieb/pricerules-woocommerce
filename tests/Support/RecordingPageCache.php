<?php
/**
 * A PageCache that records headers and buffering instead of sending them.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Support;

use PriceRules\WooCommerce\Http\PageCache;

/**
 * Headers "sent" are kept in $headers; $sent simulates output having started.
 */
class RecordingPageCache extends PageCache {

	/**
	 * Header lines sent.
	 *
	 * @var string[]
	 */
	public array $headers = array();

	/**
	 * Output buffers started.
	 *
	 * @var int
	 */
	public int $buffers = 0;

	/**
	 * Whether output has started.
	 *
	 * @var bool
	 */
	public bool $sent = false;

	protected function headers_already_sent(): bool {
		return $this->sent;
	}

	protected function send_header( string $header ): void {
		$this->headers[] = $header;
	}

	protected function start_buffer(): void {
		++$this->buffers;
	}
}
