<?php
/**
 * Suggested privacy policy text.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a paragraph to Settings → Privacy → Policy Guide: what is sent to PriceRules, and why.
 */
final class PrivacyPolicy {

	public const PRIVACY_URL = 'https://pricerules.app/privacy';

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add' ) );
	}

	/**
	 * Register the text with WordPress.
	 */
	public function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( __( 'PriceRules for WooCommerce', 'pricerules-for-woocommerce' ), $this->content() );
	}

	/**
	 * The suggested text (HTML).
	 */
	public function content(): string {
		return '<p>'
			. esc_html__( 'We use PriceRules to show business customers their own prices. When you are logged in and view products or your cart, or place an order, we send PriceRules your customer ID (your user ID on this site by default, or your email address or a customer code if we chose that) and the SKU and quantity of each product, to get your prices. We do not send your name, address or payment details.', 'pricerules-for-woocommerce' )
			. '</p><p>'
			. sprintf(
				/* translators: %s: link to the PriceRules Privacy Policy */
				esc_html__( 'See the %s.', 'pricerules-for-woocommerce' ),
				'<a href="' . esc_url( self::PRIVACY_URL ) . '">' . esc_html__( 'PriceRules Privacy Policy', 'pricerules-for-woocommerce' ) . '</a>'
			)
			. '</p>';
	}
}
