<?php
/**
 * Wires the plugin together.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce;

use PriceRules\WooCommerce\Admin\AdminScript;
use PriceRules\WooCommerce\Admin\ConnectionTest;
use PriceRules\WooCommerce\Admin\DiagnosticsPanel;
use PriceRules\WooCommerce\Admin\ExportScreen;
use PriceRules\WooCommerce\Admin\Menu;
use PriceRules\WooCommerce\Admin\Notices;
use PriceRules\WooCommerce\Admin\PrivacyPolicy;
use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Cart\CheckoutGuard;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Export\CustomerExport;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\ProductExport;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Order\OrderLineMeta;
use PriceRules\WooCommerce\Pricing\ListingPriceFilter;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\ProductPriceFilter;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Safety\PriceFormatCheck;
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

		$settings    = new Settings();
		$detector    = new ConflictDetector();
		$currency    = new CurrencyGuard( $settings, $detector );
		$stats       = new CustomerStats();
		$resolver    = new CustomerResolver( $settings );
		$gate        = new Gate( $settings, $detector, $currency, $resolver, $stats );
		$api_log     = new ApiLog();
		$base_prices = new BasePriceMonitor();
		$api_key     = $settings->api_key();
		$logger      = new Logger();

		/**
		 * Filters the PriceRules API base URL (for staging).
		 *
		 * @param string $url Base URL without a trailing slash.
		 */
		$base_url = untrailingslashit( (string) apply_filters( 'pricerules_wc_api_base_url', Client::DEFAULT_BASE_URL ) );
		$client   = new Client( $api_key, $logger, $base_url, $api_log, $stats );

		if ( is_admin() ) {
			( new SettingsPage( $settings ) )->register();
			( new Notices( $settings, $gate, new PriceFormatCheck( $settings ), $base_prices ) )->register();
			( new OrderLineMeta() )->register();
			( new Menu( plugin_basename( PRICERULES_WC_FILE ) ) )->register();
			( new ConnectionTest(
				$settings,
				$currency,
				// A client per tested key; each Client registers its key with the logger for redaction.
				static fn( string $key ): Client => new Client( $key, $logger, $base_url, $api_log )
			) )->register();
			( new DiagnosticsPanel( $api_log, $stats ) )->register();
			$export = new ExportScreen(
				$settings,
				new Exporter(),
				array( new ProductExport(), new CustomerExport( $settings, $resolver ) )
			);
			$export->register();
			( new AdminScript( PRICERULES_WC_FILE, $export ) )->register();
			( new PrivacyPolicy() )->register();
			return;
		}

		$cache = new PriceCache(
			ApiKey::fingerprint( $api_key ) . '|' . $settings->workspace_currency() . '|business',
			$settings->cache_ttl()
		);

		$provider   = new PriceProvider( $client, $cache );
		$sale       = new SalePriceGuard( $logger );
		$page_cache = new PageCache();
		$cart       = new CartPricing( $gate, $provider, $sale, $settings, $base_prices, $page_cache );

		$cart->register();
		( new CheckoutGuard( $cart, $settings, $logger ) )->register();
		( new OrderLineMeta( $cart ) )->register();
		( new ProductPriceFilter( $gate, $provider, $page_cache, $cart, $sale, $base_prices ) )->register();
		( new ListingPriceFilter( $gate, $provider, $settings, $page_cache, $cart, $sale, $base_prices ) )->register();

		// Headers for prices applied after output started (listings further down a page): before
		// WordPress flushes the output buffers (shutdown, priority 1).
		add_action( 'shutdown', array( $page_cache, 'send_pending' ), 0 );

		// Base price comparisons are written once, after the page is sent.
		add_action( 'shutdown', array( $base_prices, 'flush' ) );
	}
}
