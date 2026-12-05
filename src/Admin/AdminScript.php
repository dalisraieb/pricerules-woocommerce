<?php
/**
 * The settings tab's script.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues assets/js/admin.js (Test connection, export check) on WooCommerce → Settings →
 * PriceRules only, with the element IDs and export kinds it needs printed before it.
 */
final class AdminScript {

	public const HANDLE = 'pricerules-wc-admin';

	/** The script, relative to the plugin folder. */
	public const FILE = 'assets/js/admin.js';

	/** The global the script reads its settings from. */
	public const CONFIG_VAR = 'pricerulesWcAdmin';

	/** WooCommerce → Settings' screen hook suffix. */
	public const SETTINGS_HOOK = 'woocommerce_page_wc-settings';

	/**
	 * Constructor.
	 *
	 * @param string       $plugin_file The plugin's main file (for the script URL).
	 * @param ExportScreen $export      The export box, for its kinds.
	 */
	public function __construct( private string $plugin_file, private ExportScreen $export ) {}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue the script on the PriceRules settings tab, for users who can see it.
	 *
	 * @param string $hook_suffix The admin screen.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( self::SETTINGS_HOOK !== $hook_suffix || ! self::on_tab() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( self::FILE, $this->plugin_file ),
			array(),
			defined( 'PRICERULES_WC_VERSION' ) ? PRICERULES_WC_VERSION : false,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.' . self::CONFIG_VAR . ' = ' . wp_json_encode( $this->config() ) . ';',
			'before'
		);
	}

	/**
	 * What the script needs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function config(): array {
		return array(
			'testConnection' => SettingsPage::script_config(),
			'exportCheck'    => $this->export->script_config(),
		);
	}

	/**
	 * Whether the PriceRules tab is the one shown.
	 */
	private static function on_tab(): bool {
		// Only picks which screen gets the script; nothing is changed.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return SettingsPage::TAB === $tab;
	}
}
