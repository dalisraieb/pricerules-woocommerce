<?php
/**
 * Admin warnings.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Tells shop managers why PriceRules prices are not shown.
 */
class Notices {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Gate     $gate     Conditions.
	 */
	public function __construct( private Settings $settings, private Gate $gate ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Messages to show, if any. Nothing while the plugin is switched off.
	 *
	 * @return string[]
	 */
	public function messages(): array {
		if ( ! $this->settings->is_enabled() ) {
			return array();
		}

		$messages = array_values( array_diff_key( $this->gate->site_blockers(), array( Gate::DISABLED => true ) ) );

		if ( false !== get_transient( Client::AUTH_ERROR_TRANSIENT ) ) {
			$messages[] = __( 'PriceRules rejected the API key (401). Customers see normal prices until a valid key is saved.', 'pricerules-woocommerce' );
		}

		return $messages;
	}

	/**
	 * Print the notice.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$messages = $this->messages();
		if ( ! $messages ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=pricerules' );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'PriceRules prices are not being applied.', 'pricerules-woocommerce' ) . '</strong></p><ul>';
		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'PriceRules settings', 'pricerules-woocommerce' ) . '</a></p></div>';
	}
}
