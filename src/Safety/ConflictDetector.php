<?php
/**
 * Detects other plugins that change prices or currencies.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Two prices from two plugins on one page is worse than either: when another pricing plugin is
 * active, PriceRules applies no prices unless the admin chose "PriceRules wins".
 */
class ConflictDetector {

	/**
	 * Pricing plugins: name => plugin basenames, classes, constants or functions that prove it is active.
	 *
	 * @var array<string, array{plugins?: string[], classes?: string[], constants?: string[], functions?: string[]}>
	 */
	public const PRICING_PLUGINS = array(
		'B2BKing'                                        => array(
			'plugins'   => array( 'b2bking/b2bking.php', 'b2bking-wholesale-for-woocommerce/b2bking.php' ),
			'classes'   => array( 'B2bking', 'B2bkingcore' ),
			'constants' => array( 'B2BKING_DIR', 'B2BKINGCORE_DIR' ),
		),
		'Wholesale Suite (Wholesale Prices)'             => array(
			'plugins' => array(
				'woocommerce-wholesale-prices/woocommerce-wholesale-prices.bootstrap.php',
				'woocommerce-wholesale-prices-premium/woocommerce-wholesale-prices-premium.bootstrap.php',
			),
			'classes' => array( 'WooCommerceWholeSalePrices', 'WooCommerceWholeSalePricesPremium' ),
		),
		'WooCommerce Dynamic Pricing'                    => array(
			'plugins' => array( 'woocommerce-dynamic-pricing/woocommerce-dynamic-pricing.php' ),
			'classes' => array( 'WC_Dynamic_Pricing' ),
		),
		'YITH WooCommerce Dynamic Pricing and Discounts' => array(
			'plugins'   => array(
				'yith-woocommerce-dynamic-pricing-and-discounts-premium/init.php',
				'yith-woocommerce-dynamic-pricing-and-discounts/init.php',
			),
			'constants' => array( 'YITH_YWDPD_VERSION' ),
		),
		'Discount Rules for WooCommerce'                 => array(
			'plugins'   => array( 'woo-discount-rules/woo-discount-rules.php', 'woo-discount-rules-pro/woo-discount-rules-pro.php' ),
			'constants' => array( 'WDR_VERSION' ),
		),
		'Advanced Dynamic Pricing for WooCommerce'       => array(
			'plugins'   => array(
				'advanced-dynamic-pricing-for-woocommerce/advanced-dynamic-pricing-for-woocommerce.php',
				'advanced-dynamic-pricing-for-woocommerce-pro/advanced-dynamic-pricing-for-woocommerce-pro.php',
			),
			'constants' => array( 'WC_ADP_VERSION' ),
		),
		'WholesaleX'                                     => array(
			'plugins'   => array( 'wholesalex/wholesalex.php' ),
			'constants' => array( 'WHOLESALEX_VER' ),
		),
		'Wholesale Pro (Barn2)'                          => array(
			'plugins' => array( 'woocommerce-wholesale-pro/woocommerce-wholesale-pro.php' ),
		),
		'Customer Specific Pricing (WisdmLabs)'          => array(
			'plugins' => array( 'customer-specific-pricing-for-woocommerce/customer-specific-pricing-for-woocommerce.php' ),
		),
		'YITH WooCommerce Role Based Prices'             => array(
			'plugins'   => array( 'yith-woocommerce-role-based-prices-premium/init.php', 'yith-woocommerce-role-based-prices/init.php' ),
			'constants' => array( 'YWCRBP_VERSION' ),
		),
		'Role Based Pricing for WooCommerce'             => array(
			'plugins' => array( 'role-based-pricing-for-woocommerce/role-based-pricing-for-woocommerce.php' ),
		),
		'Tiered Price Table for WooCommerce'             => array(
			'plugins' => array( 'tier-pricing-table/tier-pricing-table.php', 'tier-pricing-table-premium/tier-pricing-table.php' ),
		),
		'Pricing Deals for WooCommerce'                  => array(
			'plugins' => array( 'pricing-deals-for-woocommerce/vt-pricing-deals.php' ),
		),
		'Dynamic Pricing With Discount Rules (Acowebs)'  => array(
			'plugins' => array( 'aco-woo-dynamic-pricing/start.php', 'aco-woo-dynamic-pricing-pro/start.php' ),
		),
	);

	/**
	 * Currency switchers: the price a shopper sees may be converted after PriceRules sets it.
	 *
	 * @var array<string, array{plugins?: string[], classes?: string[], constants?: string[], functions?: string[]}>
	 */
	public const CURRENCY_PLUGINS = array(
		'WOOCS – Currency Switcher (FOX)'             => array(
			'plugins' => array( 'woocommerce-currency-switcher/index.php' ),
			'classes' => array( 'WOOCS' ),
		),
		'CURCY – Multi Currency for WooCommerce'      => array(
			'plugins' => array( 'woo-multi-currency/woo-multi-currency.php', 'woocommerce-multi-currency/woocommerce-multi-currency.php' ),
		),
		'Aelia Currency Switcher'                     => array(
			'plugins' => array( 'woocommerce-aelia-currencyswitcher/woocommerce-aelia-currencyswitcher.php' ),
			'classes' => array( 'Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher' ),
		),
		'Price Based on Country for WooCommerce'      => array(
			'plugins' => array(
				'woocommerce-product-price-based-on-countries/woocommerce-product-price-based-on-countries.php',
				'woocommerce-price-based-country-pro-addon/woocommerce-price-based-country-pro-addon.php',
			),
			'classes' => array( 'WC_Product_Price_Based_Country' ),
		),
		'YITH Multi Currency Switcher'                => array(
			'plugins' => array( 'yith-multi-currency-switcher-for-woocommerce/init.php' ),
		),
		'Currency Switcher for WooCommerce (WPWhale)' => array(
			'plugins' => array( 'currency-switcher-woocommerce/currency-switcher-woocommerce.php' ),
		),
		'WPML Multi-currency'                         => array(
			'functions' => array( 'wcml_is_multi_currency_on' ),
		),
	);

	/**
	 * Names of the active pricing plugins.
	 *
	 * @return string[]
	 */
	public function active_pricing_plugins(): array {
		/**
		 * Filters the pricing plugins PriceRules checks for.
		 *
		 * @param array $plugins Name => detection signals.
		 */
		$plugins = apply_filters( 'pricerules_wc_conflicting_pricing_plugins', self::PRICING_PLUGINS );
		return $this->detect( is_array( $plugins ) ? $plugins : self::PRICING_PLUGINS );
	}

	/**
	 * Names of the active currency switchers.
	 *
	 * @return string[]
	 */
	public function active_currency_switchers(): array {
		/**
		 * Filters the currency switchers PriceRules checks for.
		 *
		 * @param array $plugins Name => detection signals.
		 */
		$plugins = apply_filters( 'pricerules_wc_currency_switcher_plugins', self::CURRENCY_PLUGINS );
		$found   = $this->detect( is_array( $plugins ) ? $plugins : self::CURRENCY_PLUGINS );

		// WPML's function exists whenever WooCommerce Multilingual is active; only multi-currency mode matters.
		$wpml = array_search( 'WPML Multi-currency', $found, true );
		if ( false !== $wpml && ! wcml_is_multi_currency_on() ) {
			unset( $found[ $wpml ] );
		}

		if ( $this->woopayments_multi_currency_on() ) {
			$found[] = 'WooPayments Multi-Currency';
		}

		return array_values( $found );
	}

	/**
	 * Names of the plugins whose signals are present.
	 *
	 * @param array<string, array<string, string[]>> $plugins Name => signals.
	 * @return string[]
	 */
	private function detect( array $plugins ): array {
		$active = $this->active_plugin_basenames();
		$found  = array();
		foreach ( $plugins as $name => $signals ) {
			if ( $this->matches( (array) $signals, $active ) ) {
				$found[] = (string) $name;
			}
		}
		return $found;
	}

	/**
	 * Whether one plugin's signals are present.
	 *
	 * @param array<string, string[]> $signals Signals.
	 * @param string[]                $active  Active plugin basenames.
	 */
	private function matches( array $signals, array $active ): bool {
		foreach ( (array) ( $signals['plugins'] ?? array() ) as $basename ) {
			if ( in_array( $basename, $active, true ) ) {
				return true;
			}
		}
		foreach ( (array) ( $signals['classes'] ?? array() ) as $class_name ) {
			if ( class_exists( $class_name, false ) ) {
				return true;
			}
		}
		foreach ( (array) ( $signals['constants'] ?? array() ) as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}
		foreach ( (array) ( $signals['functions'] ?? array() ) as $function ) {
			if ( function_exists( $function ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Active plugin basenames, site and network.
	 *
	 * @return string[]
	 */
	private function active_plugin_basenames(): array {
		$active = get_option( 'active_plugins', array() );
		$active = is_array( $active ) ? $active : array();
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) ) {
				$active = array_merge( $active, array_keys( $network ) );
			}
		}
		return array_map( 'strval', $active );
	}

	/**
	 * WooPayments ships Multi-Currency; it only converts when more than one currency is enabled.
	 */
	private function woopayments_multi_currency_on(): bool {
		if ( ! in_array( 'woocommerce-payments/woocommerce-payments.php', $this->active_plugin_basenames(), true ) ) {
			return false;
		}
		$enabled = get_option( 'wcpay_multi_currency_enabled_currencies', array() );
		return is_array( $enabled ) && count( $enabled ) > 1;
	}
}
