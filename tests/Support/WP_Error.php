<?php
/**
 * Minimal WP_Error for tests.
 *
 * @package PriceRules\WooCommerce\Tests
 */

// phpcs:disable
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public array $added = array();

		public function add( $code, $message ): void {
			$this->added[] = array( $code, $message );
		}
	}
}
