<?php
/**
 * Removes the plugin's options and cached prices when it is deleted.
 *
 * @package PriceRules\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Options all start with pricerules_wc_; cached prices are transients starting with _transient_pricerules_wc_.
$pricerules_like = $wpdb->esc_like( 'pricerules_wc_' ) . '%';
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$pricerules_like,
		'_transient_' . $pricerules_like,
		'_transient_timeout_' . $pricerules_like
	)
);
