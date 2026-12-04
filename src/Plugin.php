<?php
/**
 * Wires the plugin together.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce;

use PriceRules\WooCommerce\Admin\Notices;
use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Cart\CheckoutGuard;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Order\OrderLineMeta;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\ProductPriceFilter;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin.
 */
final class Plugin {

	/**
	 * The instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * The instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks. Called on plugins_loaded once WooCommerce is present.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$settings = new Settings();
		$detector = new ConflictDetector();
		$gate     = new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );

		if ( is_admin() ) {
			( new SettingsPage( $settings ) )->register();
			( new Notices( $settings, $gate ) )->register();
			( new OrderLineMeta() )->register();
			return;
		}

		$api_key = $settings->api_key();
		$logger  = new Logger();

		/**
		 * Filters the PriceRules API base URL (for staging).
		 *
		 * @param string $url Base URL without a trailing slash.
		 */
		$base_url = untrailingslashit( (string) apply_filters( 'pricerules_wc_api_base_url', Client::DEFAULT_BASE_URL ) );

		$client = new Client( $api_key, $logger, $base_url );
		$cache  = new PriceCache(
			ApiKey::fingerprint( $api_key ) . '|' . $settings->workspace_currency() . '|business',
			$settings->cache_ttl()
		);

		$provider = new PriceProvider( $client, $cache );
		$sale     = new SalePriceGuard( $logger );
		$cart     = new CartPricing( $gate, $provider, $sale, $settings );

		$cart->register();
		( new CheckoutGuard( $cart, $settings, $logger ) )->register();
		( new OrderLineMeta( $cart ) )->register();
		( new ProductPriceFilter( $gate, $provider, new PageCache(), $cart, $sale ) )->register();
	}
}
