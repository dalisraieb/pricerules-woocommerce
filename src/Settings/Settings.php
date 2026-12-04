<?php
/**
 * Typed access to the plugin's options.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the options saved on WooCommerce → Settings → PriceRules.
 */
class Settings {

	public const PREFIX = 'pricerules_wc_';

	public const ENABLED            = self::PREFIX . 'enabled';
	public const API_KEY            = self::PREFIX . 'api_key';
	public const CUSTOMER_MAPPING   = self::PREFIX . 'customer_mapping';
	public const CUSTOMER_META_KEY  = self::PREFIX . 'customer_meta_key';
	public const CACHE_TTL          = self::PREFIX . 'cache_ttl';
	public const SHOW_REASON        = self::PREFIX . 'show_reason';
	public const TEST_MODE          = self::PREFIX . 'test_mode';
	public const WORKSPACE_CURRENCY = self::PREFIX . 'workspace_currency';
	public const PRICERULES_WINS    = self::PREFIX . 'pricerules_wins';
	public const CHECKOUT_FALLBACK  = self::PREFIX . 'checkout_unavailable';

	/** If PriceRules is unavailable at checkout: stop the order (default). */
	public const CHECKOUT_BLOCK = 'block';
	/** If PriceRules is unavailable at checkout: charge WooCommerce prices. */
	public const CHECKOUT_USE_WOOCOMMERCE = 'woocommerce';

	public const MAPPING_USER_ID   = 'user_id';
	public const MAPPING_USER_META = 'user_meta';
	public const MAPPING_EMAIL     = 'email';

	public const DEFAULT_META_KEY  = 'pricerules_customer_code';
	public const DEFAULT_CACHE_TTL = 300;
	public const MIN_CACHE_TTL     = 30;
	public const MAX_CACHE_TTL     = 3600;

	/**
	 * Whether the on/off switch is on (default off).
	 */
	public function is_enabled(): bool {
		return 'yes' === get_option( self::ENABLED, 'no' );
	}

	/**
	 * The stored API key, or an empty string. Never print it: use ApiKey::mask().
	 */
	public function api_key(): string {
		$key = get_option( self::API_KEY, '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * How a WordPress user becomes a PriceRules customer_id (default: the user ID).
	 */
	public function customer_mapping(): string {
		$mapping = get_option( self::CUSTOMER_MAPPING, self::MAPPING_USER_ID );
		return in_array( $mapping, array( self::MAPPING_USER_ID, self::MAPPING_USER_META, self::MAPPING_EMAIL ), true )
			? $mapping
			: self::MAPPING_USER_ID;
	}

	/**
	 * The user meta key holding the customer code (user_meta mapping).
	 */
	public function customer_meta_key(): string {
		$key = get_option( self::CUSTOMER_META_KEY, self::DEFAULT_META_KEY );
		$key = is_string( $key ) ? trim( $key ) : '';
		return '' === $key ? self::DEFAULT_META_KEY : $key;
	}

	/**
	 * Seconds a resolved price is kept, clamped to [MIN_CACHE_TTL, MAX_CACHE_TTL].
	 */
	public function cache_ttl(): int {
		return self::clamp_ttl( get_option( self::CACHE_TTL, self::DEFAULT_CACHE_TTL ) );
	}

	/**
	 * Whether to show the pricing reason under cart lines.
	 */
	public function show_reason(): bool {
		return 'yes' === get_option( self::SHOW_REASON, 'no' );
	}

	/**
	 * Test mode (default on): only administrators see PriceRules prices.
	 */
	public function is_test_mode(): bool {
		return 'yes' === get_option( self::TEST_MODE, 'yes' );
	}

	/**
	 * The workspace's currency as entered by the admin (upper-case ISO code), or ''.
	 */
	public function workspace_currency(): string {
		$currency = get_option( self::WORKSPACE_CURRENCY, '' );
		return is_string( $currency ) ? strtoupper( trim( $currency ) ) : '';
	}

	/**
	 * Whether PriceRules prices apply even when another pricing plugin is active.
	 */
	public function pricerules_wins(): bool {
		return 'yes' === get_option( self::PRICERULES_WINS, 'no' );
	}

	/**
	 * What to do when PriceRules can't confirm prices as an order is placed (default: block).
	 */
	public function checkout_fallback(): string {
		return self::CHECKOUT_USE_WOOCOMMERCE === get_option( self::CHECKOUT_FALLBACK, self::CHECKOUT_BLOCK )
			? self::CHECKOUT_USE_WOOCOMMERCE
			: self::CHECKOUT_BLOCK;
	}

	/**
	 * Clamp a TTL value to the allowed range.
	 *
	 * @param mixed $value Raw option value.
	 */
	public static function clamp_ttl( $value ): int {
		$ttl = is_numeric( $value ) ? (int) $value : self::DEFAULT_CACHE_TTL;
		return max( self::MIN_CACHE_TTL, min( self::MAX_CACHE_TTL, $ttl ) );
	}
}
