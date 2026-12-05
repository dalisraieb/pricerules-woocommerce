<?php
/**
 * Removes the plugin's own data when it is deleted: its options, its transients (cached prices,
 * the API call log, diagnostics, the pause after errors) and its WooCommerce log entries (source
 * "pricerules"). Orders keep their PriceRules line item meta: it is part of the order record.
 *
 * Does nothing while another copy of the plugin is installed: the copies share their settings.
 *
 * Runs with the plugin inactive, so it uses no plugin class.
 *
 * @package PriceRules\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( static function (): void {
	global $wpdb;

	// Another copy of this plugin still installed (0.1.0 used pricerules-woocommerce/
	// pricerules-woocommerce.php, a GitHub download pricerules-woocommerce-main/) shares these
	// options: keep everything, or deleting one copy would wipe the other's settings.
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		$plugins_dir = rtrim( str_replace( '\\', '/', (string) WP_PLUGIN_DIR ), '/' );
		$this_copy   = $plugins_dir . '/' . str_replace( '\\', '/', (string) WP_UNINSTALL_PLUGIN );
		foreach ( array( 'pricerules-for-woocommerce.php', 'pricerules-woocommerce.php' ) as $main_file ) {
			foreach ( (array) glob( $plugins_dir . '/*/' . $main_file ) as $file ) {
				if ( is_string( $file ) && str_replace( '\\', '/', $file ) !== $this_copy ) {
					return;
				}
			}
		}
	}

	$prefix = 'pricerules_wc_';
	$source = 'pricerules';

	$site_cleanup = static function () use ( $wpdb, $prefix ): void {
		// Transients with a fixed name: deleted through the API too, so a persistent object cache
		// (where transients don't reach the options table) forgets them as well.
		$api_key = (string) get_option( $prefix . 'api_key', '' );
		$names   = array( 'api_log', 'customer_stats', 'base_price_mismatches', 'auth_error' );
		if ( '' !== trim( $api_key ) ) {
			// Same as ApiKey::fingerprint().
			$names[] = 'backoff_' . substr( hash( 'sha256', 'pricerules-wc|' . trim( $api_key ) ), 0, 12 );
		}
		foreach ( $names as $name ) {
			delete_transient( $prefix . $name );
		}

		// Every option, and every transient left in the options table (cached prices, export
		// checks): all named pricerules_wc_*.
		$like = $wpdb->esc_like( $prefix ) . '%';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$like,
				$wpdb->esc_like( '_transient_' ) . $like,
				$wpdb->esc_like( '_transient_timeout_' ) . $like
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
	};

	if ( is_multisite() && function_exists( 'get_sites' ) ) {
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$site_cleanup();
			restore_current_blog();
		}
	} else {
		$site_cleanup();
	}

	// WooCommerce logs, database handler: rows with our source.
	$log_table = $wpdb->prefix . 'woocommerce_log';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $log_table ) ) ) === $log_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $log_table, array( 'source' => $source ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// WooCommerce logs, file handler: pricerules-YYYY-MM-DD-<hash>.log (and rotated .N.log files).
	// Only files whose source is exactly "pricerules" match.
	$log_dir = '';
	if ( defined( 'WC_LOG_DIR' ) ) {
		$log_dir = (string) WC_LOG_DIR;
	} elseif ( function_exists( 'wp_upload_dir' ) ) {
		$uploads = wp_upload_dir( null, false );
		$log_dir = empty( $uploads['basedir'] ) ? '' : $uploads['basedir'] . '/wc-logs/';
	}
	if ( '' !== $log_dir && is_dir( $log_dir ) ) {
		foreach ( (array) glob( trailingslashit( $log_dir ) . $source . '-*.log' ) as $file ) {
			if ( is_string( $file ) && preg_match( '/^' . preg_quote( $source, '/' ) . '-\d{4}-\d{2}-\d{2}-[a-z0-9]+(\.\d+)?\.log$/i', basename( $file ) ) ) {
				wp_delete_file( $file );
			}
		}
	}
} )();
