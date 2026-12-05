<?php
/**
 * Admin warnings.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Safety\PriceFormatCheck;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Tells shop managers why PriceRules prices are not shown, when the store's number format makes
 * them look wrong, and which products have a different base price in PriceRules.
 */
class Notices {

	/** Products listed in the base price notice; the rest are counted. */
	public const MAX_LISTED = 20;

	/**
	 * Constructor.
	 *
	 * @param Settings              $settings    Settings.
	 * @param Gate                  $gate        Conditions.
	 * @param PriceFormatCheck|null $format      Decimal and separator check.
	 * @param BasePriceMonitor|null $base_prices Base price differences.
	 */
	public function __construct(
		private Settings $settings,
		private Gate $gate,
		private ?PriceFormatCheck $format = null,
		private ?BasePriceMonitor $base_prices = null
	) {}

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
			$messages[] = __( 'PriceRules rejected the API key (401). Customers see normal prices until a valid key is saved.', 'pricerules-for-woocommerce' );
		}

		return $messages;
	}

	/**
	 * Number format warnings: while the plugin is on, and always on its settings tab.
	 *
	 * @return string[]
	 */
	public function format_messages(): array {
		if ( null === $this->format || ( ! $this->settings->is_enabled() && ! self::on_settings_tab() ) ) {
			return array();
		}
		return $this->format->messages();
	}

	/**
	 * Products whose PriceRules base price differs, on the settings tab and the products list.
	 *
	 * @return array<int, array{product_id: int, edit_id: int, name: string, sku: string, base_price: string, regular_price: string, time: int}>
	 */
	public function base_price_mismatches(): array {
		if ( null === $this->base_prices || ! ( self::on_settings_tab() || self::on_products_screen() ) ) {
			return array();
		}
		return $this->base_prices->mismatches();
	}

	/**
	 * Print the notices.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=pricerules' );

		$messages = $this->messages();
		if ( $messages ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'PriceRules prices are not being applied.', 'pricerules-for-woocommerce' ) . '</strong></p><ul>';
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'PriceRules settings', 'pricerules-for-woocommerce' ) . '</a></p></div>';
		}

		$format = $this->format_messages();
		if ( $format ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'PriceRules prices may look wrong in this store.', 'pricerules-for-woocommerce' ) . '</strong></p><ul>';
			foreach ( $format as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}

		$mismatches = $this->base_price_mismatches();
		if ( $mismatches ) {
			$this->render_mismatches( $mismatches );
		}
	}

	/**
	 * The base price notice.
	 *
	 * @param array<int, array{product_id: int, edit_id: int, name: string, sku: string, base_price: string, regular_price: string, time: int}> $mismatches Entries.
	 */
	private function render_mismatches( array $mismatches ): void {
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Base prices in PriceRules differ from WooCommerce regular prices.', 'pricerules-for-woocommerce' ) . '</strong> ';
		echo esc_html__( 'Percent and amount-off rules are computed from the PriceRules base price, and products without a rule keep the WooCommerce price. Products seen in recent price lookups:', 'pricerules-for-woocommerce' ) . '</p><ul>';
		foreach ( array_slice( $mismatches, 0, self::MAX_LISTED ) as $entry ) {
			$label = sprintf(
				/* translators: 1: product name, 2: SKU, 3: PriceRules base price, 4: WooCommerce regular price */
				__( '%1$s (SKU %2$s): PriceRules base price %3$s, WooCommerce regular price %4$s', 'pricerules-for-woocommerce' ),
				'' !== $entry['name'] ? $entry['name'] : '#' . $entry['product_id'],
				$entry['sku'],
				$entry['base_price'],
				$entry['regular_price']
			);
			$edit = admin_url( 'post.php?post=' . $entry['edit_id'] . '&action=edit' );
			echo '<li><a href="' . esc_url( $edit ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul>';
		$more = count( $mismatches ) - self::MAX_LISTED;
		if ( $more > 0 ) {
			/* translators: %d: number of products not listed */
			echo '<p>' . esc_html( sprintf( _n( 'And %d more product.', 'And %d more products.', $more, 'pricerules-for-woocommerce' ), $more ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Whether the current screen is WooCommerce → Settings → PriceRules.
	 */
	public static function on_settings_tab(): bool {
		// Read-only: decides which notices to show.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return 'wc-settings' === $page && 'pricerules' === $tab;
	}

	/**
	 * Whether the current screen is the products list.
	 */
	private static function on_products_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return is_object( $screen ) && 'edit-product' === ( $screen->id ?? '' );
	}
}
