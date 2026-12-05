<?php
/**
 * Recent API calls and customer counts, under the settings.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Prints, below the PriceRules settings: how many customers had no customer code or an unknown one,
 * and the last API calls (time, status, duration, lines, result, request ID). Read-only.
 */
class DiagnosticsPanel {

	/**
	 * Constructor.
	 *
	 * @param ApiLog        $log   Recent calls.
	 * @param CustomerStats $stats Customer counts.
	 */
	public function __construct( private ApiLog $log, private CustomerStats $stats ) {}

	/**
	 * Hook in: after the settings fields.
	 */
	public function register(): void {
		add_action( 'woocommerce_settings_tabs_' . SettingsPage::TAB, array( $this, 'render' ), 20 );
	}

	/**
	 * Print the panel.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Diagnostics', 'pricerules-for-woocommerce' ) . '</h2>';
		$this->render_counts();
		$this->render_log();
	}

	/**
	 * The customer counts.
	 */
	private function render_counts(): void {
		$counts = $this->stats->counts();
		echo '<h3>' . esc_html__( 'Customers', 'pricerules-for-woocommerce' ) . '</h3><ul>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %d: number of customers */
				_n(
					'%d logged-in customer had no customer code (the "Customer ID" setting gave nothing), so WooCommerce prices were shown.',
					'%d logged-in customers had no customer code (the "Customer ID" setting gave nothing), so WooCommerce prices were shown.',
					$counts['no_mapping'],
					'pricerules-for-woocommerce'
				),
				$counts['no_mapping']
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %d: number of customers */
				_n(
					'%d customer code was not found in PriceRules, so WooCommerce prices were shown.',
					'%d customer codes were not found in PriceRules, so WooCommerce prices were shown.',
					$counts['not_found'],
					'pricerules-for-woocommerce'
				),
				$counts['not_found']
			)
		) . '</li></ul>';
		if ( null !== $counts['since'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Each customer is counted once, since %s. Only a one-way hash of each customer is kept.', 'pricerules-for-woocommerce' ),
					self::format_time( $counts['since'] )
				)
			) . '</p>';
		}
	}

	/**
	 * The call log.
	 */
	private function render_log(): void {
		$entries = $this->log->entries();
		echo '<h3>' . esc_html(
			sprintf(
				/* translators: %d: maximum number of calls kept */
				__( 'Last %d API calls', 'pricerules-for-woocommerce' ),
				ApiLog::MAX_ENTRIES
			)
		) . '</h3>';
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'No API calls yet.', 'pricerules-for-woocommerce' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:960px"><thead><tr>';
		foreach ( array( __( 'Time', 'pricerules-for-woocommerce' ), __( 'Call', 'pricerules-for-woocommerce' ), __( 'Status', 'pricerules-for-woocommerce' ), __( 'Duration', 'pricerules-for-woocommerce' ), __( 'Lines', 'pricerules-for-woocommerce' ), __( 'Result', 'pricerules-for-woocommerce' ), __( 'Request ID', 'pricerules-for-woocommerce' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			$cells = array(
				self::format_time( $entry['time'] ),
				self::kind_label( $entry['kind'] ),
				$entry['status'] > 0 ? (string) $entry['status'] : __( 'no response', 'pricerules-for-woocommerce' ),
				/* translators: %d: milliseconds */
				sprintf( __( '%d ms', 'pricerules-for-woocommerce' ), $entry['duration_ms'] ),
				(string) $entry['lines'],
				$entry['result'],
				$entry['request_id'],
			);
			echo '<tr>';
			foreach ( $cells as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'No keys, customer codes, emails, SKUs or prices are kept. Details of each error are in WooCommerce → Status → Logs, source "pricerules".', 'pricerules-for-woocommerce' ) . '</p>';
	}

	/**
	 * What a call was for.
	 *
	 * @param string $kind ApiLog::KIND_*.
	 */
	private static function kind_label( string $kind ): string {
		switch ( $kind ) {
			case ApiLog::KIND_TEST:
				return __( 'Connection test', 'pricerules-for-woocommerce' );
			case ApiLog::KIND_LISTING:
				return __( 'Listing prices', 'pricerules-for-woocommerce' );
			default:
				return __( 'Prices', 'pricerules-for-woocommerce' );
		}
	}

	/**
	 * A time in the site's format and time zone.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function format_time( int $timestamp ): string {
		$format = trim( (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' ) );
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $timestamp ) : gmdate( 'Y-m-d H:i', $timestamp );
	}
}
