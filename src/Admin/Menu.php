<?php
/**
 * Ways into the settings tab.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * A "Settings" link under the plugin's name on the Plugins page, and a "PriceRules" entry in the
 * WooCommerce menu. Both open WooCommerce → Settings → PriceRules; there is no page of our own and
 * no top-level menu item.
 */
class Menu {

	/** The submenu entry's slug: a link to the settings tab, relative to wp-admin/. */
	public const SUBMENU_SLUG = 'admin.php?page=wc-settings&tab=' . SettingsPage::TAB;

	/**
	 * Constructor.
	 *
	 * @param string $plugin_basename The plugin's basename (pricerules-for-woocommerce/pricerules-for-woocommerce.php).
	 */
	public function __construct( private string $plugin_basename ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'plugin_action_links_' . $this->plugin_basename, array( $this, 'action_links' ) );
		add_action( 'admin_menu', array( $this, 'add_submenu' ), 60 );
		add_filter( 'submenu_file', array( $this, 'highlight' ), 10, 2 );
	}

	/**
	 * The settings tab's URL.
	 */
	public static function settings_url(): string {
		return admin_url( self::SUBMENU_SLUG );
	}

	/**
	 * Filter for plugin_action_links_{basename}: "Settings" first.
	 *
	 * @param array<string|int, string> $links Links.
	 * @return array<string|int, string>
	 */
	public function action_links( $links ) {
		$links = is_array( $links ) ? $links : array();
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $links;
		}
		$settings = '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'pricerules-for-woocommerce' ) . '</a>';
		return array_merge( array( 'settings' => $settings ), $links );
	}

	/**
	 * On admin_menu: WooCommerce → PriceRules.
	 */
	public function add_submenu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'PriceRules', 'pricerules-for-woocommerce' ),
			__( 'PriceRules', 'pricerules-for-woocommerce' ),
			'manage_woocommerce',
			self::SUBMENU_SLUG
		);
	}

	/**
	 * Filter for submenu_file: on the PriceRules tab, highlight "PriceRules" rather than "Settings".
	 *
	 * @param string|null $submenu_file Current submenu file.
	 * @param string      $parent_file  Current parent file.
	 * @return string|null
	 */
	public function highlight( $submenu_file, $parent_file = '' ) {
		unset( $parent_file );
		return Notices::on_settings_tab() ? self::SUBMENU_SLUG : $submenu_file;
	}
}
