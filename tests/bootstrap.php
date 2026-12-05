<?php
/**
 * PHPUnit bootstrap: Brain Monkey replaces WordPress functions; no WordPress is loaded.
 *
 * @package PriceRules\WooCommerce\Tests
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'PRICERULES_WC_VERSION' ) ) {
	define( 'PRICERULES_WC_VERSION', '0.1.0-test' );
}

require_once __DIR__ . '/Support/WP_Error.php';
require_once __DIR__ . '/Support/WC_Admin_Settings.php';
