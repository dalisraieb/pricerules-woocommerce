<?php
/**
 * Currency check.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Safety;

use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * PriceRules returns plain numbers in the workspace's one currency, with no currency code. A price
 * is only safe to show when the store sells in that same currency and nothing converts it.
 */
class CurrencyGuard {

	public const NOT_CONFIGURED = 'currency_not_configured';
	public const MISMATCH       = 'currency_mismatch';
	public const SWITCHER       = 'currency_switcher';

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Settings.
	 * @param ConflictDetector $detector Plugin detector.
	 */
	public function __construct( private Settings $settings, private ConflictDetector $detector ) {}

	/**
	 * Problems found: code => message. Empty when prices may be applied.
	 *
	 * @return array<string, string>
	 */
	public function problems(): array {
		$expected = $this->settings->workspace_currency();
		if ( '' === $expected ) {
			return array(
				self::NOT_CONFIGURED => __( 'Set the PriceRules workspace currency (WooCommerce → Settings → PriceRules). Until then no PriceRules prices are shown.', 'pricerules-for-woocommerce' ),
			);
		}

		$problems = array();

		$store   = strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
		$current = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : $store;
		if ( $store !== $expected || $current !== $expected ) {
			$problems[ self::MISMATCH ] = sprintf(
				/* translators: 1: store currency, 2: PriceRules workspace currency */
				__( 'The store currency (%1$s) is not the PriceRules workspace currency (%2$s). No PriceRules prices are shown.', 'pricerules-for-woocommerce' ),
				$current !== $expected ? $current : $store,
				$expected
			);
		}

		$switchers = $this->detector->active_currency_switchers();
		if ( $switchers ) {
			$problems[ self::SWITCHER ] = sprintf(
				/* translators: %s: plugin names */
				__( 'A currency switcher is active (%s). PriceRules prices have no currency, so none are shown.', 'pricerules-for-woocommerce' ),
				implode( ', ', $switchers )
			);
		}

		return $problems;
	}
}
