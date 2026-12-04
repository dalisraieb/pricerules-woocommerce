<?php
/**
 * Keeps customer-specific pages out of page caches.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Http;

defined( 'ABSPATH' ) || exit;

/**
 * A page showing one customer's price must never be cached and served to someone else.
 */
class PageCache {

	/**
	 * Mark the current response as uncacheable: DONOTCACHEPAGE for page-cache plugins, and
	 * no-cache headers for proxies and CDNs. Call before any output.
	 */
	public function disable(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- read by page-cache plugins.
		}
		if ( ! $this->headers_already_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether output has started (headers can no longer be set).
	 */
	protected function headers_already_sent(): bool {
		return headers_sent();
	}
}
