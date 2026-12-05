<?php
/**
 * Keeps customer-specific pages out of page caches, and marks responses that carry PriceRules prices.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Http;

defined( 'ABSPATH' ) || exit;

/**
 * A page showing one customer's price must never be cached and served to someone else.
 *
 * Headers are sent as soon as a price applies. A listing can be priced after output has started
 * (a [products] shortcode, a product block, related products): then the page is held in an output
 * buffer (hold_output(), started before the template for customers who may get listing prices) and
 * the headers still pending are sent on shutdown, before WordPress flushes the buffers. If output
 * reached the browser anyway (a theme or plugin flushed early), headers can't be sent:
 * DONOTCACHEPAGE is still defined, which page-cache plugins read when the page ends.
 */
class PageCache {

	/** Response header on pages where a PriceRules price was applied (no customer data). */
	public const APPLIED_HEADER = 'X-PriceRules: applied';

	/**
	 * Whether the page must not be cached.
	 *
	 * @var bool
	 */
	private bool $nocache = false;

	/**
	 * Whether no-cache headers were sent.
	 *
	 * @var bool
	 */
	private bool $nocache_sent = false;

	/**
	 * Whether a PriceRules price was applied in this request.
	 *
	 * @var bool
	 */
	private bool $applied = false;

	/**
	 * Whether the X-PriceRules header was sent.
	 *
	 * @var bool
	 */
	private bool $applied_sent = false;

	/**
	 * Whether hold_output() started a buffer.
	 *
	 * @var bool
	 */
	private bool $holding = false;

	/**
	 * Mark the current response as uncacheable: DONOTCACHEPAGE for page-cache plugins, and
	 * no-cache headers for proxies and CDNs (now, or on shutdown if output has started).
	 */
	public function disable(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- read by page-cache plugins.
		}
		$this->nocache = true;
		$this->send();
	}

	/**
	 * A PriceRules price was applied in this request: send "X-PriceRules: applied".
	 */
	public function mark_applied(): void {
		$this->applied = true;
		$this->send();
	}

	/**
	 * Whether a PriceRules price was applied in this request.
	 */
	public function is_applied(): bool {
		return $this->applied;
	}

	/**
	 * Hold the page in an output buffer, so headers can still be sent if a price applies later in
	 * the page. Once per request; WordPress flushes the buffer on shutdown.
	 */
	public function hold_output(): void {
		if ( $this->holding || $this->headers_already_sent() ) {
			return;
		}
		$this->holding = true;
		$this->start_buffer();
	}

	/**
	 * On shutdown, before WordPress flushes output buffers: send the headers still pending.
	 */
	public function send_pending(): void {
		$this->send();
	}

	/**
	 * Send what is due and not sent yet, if headers can still be sent.
	 */
	private function send(): void {
		if ( ( ! $this->nocache || $this->nocache_sent ) && ( ! $this->applied || $this->applied_sent ) ) {
			return;
		}
		if ( $this->headers_already_sent() ) {
			return;
		}
		if ( $this->nocache && ! $this->nocache_sent ) {
			nocache_headers();
			$this->nocache_sent = true;
		}
		if ( $this->applied && ! $this->applied_sent ) {
			$this->send_header( self::APPLIED_HEADER );
			$this->applied_sent = true;
		}
	}

	/**
	 * Whether output has started (headers can no longer be set).
	 */
	protected function headers_already_sent(): bool {
		return headers_sent();
	}

	/**
	 * Send one header.
	 *
	 * @param string $header Header line.
	 */
	protected function send_header( string $header ): void {
		header( $header );
	}

	/**
	 * Start an output buffer.
	 */
	protected function start_buffer(): void {
		ob_start();
	}
}
