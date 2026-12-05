<?php
/**
 * Decides whether PriceRules prices may be applied.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Safety;

use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every condition in one place. Anything not clearly allowed keeps WooCommerce's prices.
 */
class Gate {

	public const DISABLED         = 'disabled';
	public const NO_API_KEY       = 'no_api_key';
	public const PRICING_CONFLICT = 'pricing_conflict';

	/**
	 * Site-wide blockers, computed once per request.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $site_blockers = null;

	/**
	 * Constructor.
	 *
	 * @param Settings           $settings  Settings.
	 * @param ConflictDetector   $detector  Plugin detector.
	 * @param CurrencyGuard      $currency  Currency check.
	 * @param CustomerResolver   $customers Customer mapping.
	 * @param CustomerStats|null $stats     Counts customers without a customer code.
	 */
	public function __construct(
		private Settings $settings,
		private ConflictDetector $detector,
		private CurrencyGuard $currency,
		private CustomerResolver $customers,
		private ?CustomerStats $stats = null
	) {}

	/**
	 * Reasons no one gets PriceRules prices right now: code => message. Empty when none.
	 *
	 * @return array<string, string>
	 */
	public function site_blockers(): array {
		if ( null !== $this->site_blockers ) {
			return $this->site_blockers;
		}

		$blockers = array();
		if ( ! $this->settings->is_enabled() ) {
			$blockers[ self::DISABLED ] = __( 'PriceRules pricing is switched off.', 'pricerules-for-woocommerce' );
		}
		if ( '' === $this->settings->api_key() ) {
			$blockers[ self::NO_API_KEY ] = __( 'No PriceRules API key is set.', 'pricerules-for-woocommerce' );
		}

		$conflicts = $this->detector->active_pricing_plugins();
		if ( $conflicts && ! $this->settings->pricerules_wins() ) {
			$blockers[ self::PRICING_CONFLICT ] = sprintf(
				/* translators: %s: plugin names */
				__( 'Another pricing plugin is active (%s). PriceRules applies no prices unless "PriceRules wins" is enabled.', 'pricerules-for-woocommerce' ),
				implode( ', ', $conflicts )
			);
		}

		$this->site_blockers = array_merge( $blockers, $this->currency->problems() );
		return $this->site_blockers;
	}

	/**
	 * The customer_id to price the current visitor as, or '' to keep WooCommerce's prices.
	 */
	public function customer_for_current_user(): string {
		if ( $this->site_blockers() ) {
			return '';
		}
		if ( ! is_user_logged_in() ) {
			return '';
		}
		if ( $this->settings->is_test_mode() && ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$user_id     = get_current_user_id();
		$customer_id = $this->customers->customer_id( $user_id );
		if ( '' === $customer_id ) {
			$this->stats?->no_mapping( $user_id );
		}
		return $customer_id;
	}

	/**
	 * Forget computed blockers (after settings change).
	 */
	public function reset(): void {
		$this->site_blockers = null;
	}
}
