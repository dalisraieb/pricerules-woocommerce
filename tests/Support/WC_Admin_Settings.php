<?php
/**
 * WooCommerce's settings screen messages, recorded instead of shown.
 *
 * @package PriceRules\WooCommerce\Tests
 */

// phpcs:ignoreFile -- a stand-in for a WooCommerce class, global name required.

/**
 * Records add_error() calls.
 */
class WC_Admin_Settings {

	/**
	 * Messages passed to add_error().
	 *
	 * @var string[]
	 */
	public static array $errors = array();

	/**
	 * Record an error message.
	 *
	 * @param string $text Message.
	 */
	public static function add_error( $text ): void {
		self::$errors[] = $text;
	}
}
