<?php
/**
 * Plugin Name:          PriceRules for WooCommerce
 * Plugin URI:           https://github.com/dalisraieb/pricerules-woocommerce
 * Description:          Shows logged-in B2B customers their own prices from the PriceRules API, on product pages, in the cart and at checkout. Guests keep WooCommerce's normal prices.
 * Version:              0.1.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * WC tested up to:      9.4
 * Author:               PriceRules
 * License:              MIT
 * License URI:          https://opensource.org/licenses/MIT
 * Text Domain:          pricerules-woocommerce
 * Domain Path:          /languages
 *
 * @package PriceRules\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'PRICERULES_WC_VERSION', '0.1.0' );
define( 'PRICERULES_WC_FILE', __FILE__ );

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	// No runtime dependencies: a plain PSR-4 loader for checkouts without Composer.
	spl_autoload_register(
		static function ( string $class_name ): void {
			$prefix = 'PriceRules\\WooCommerce\\';
			if ( 0 !== strpos( $class_name, $prefix ) ) {
				return;
			}
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
}

// HPOS: the plugin only adds order line item meta, through the WooCommerce CRUD API.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		\PriceRules\WooCommerce\Plugin::instance()->boot();
	},
	20
);
