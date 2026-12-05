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
	public const LISTING_PRICES     = self::PREFIX . 'listing_prices';
	public const LISTING_LIMIT      = self::PREFIX . 'listing_limit';

	/** Export: where the customers.csv "group" column comes from. */
	public const EXPORT_GROUP_SOURCE = self::PREFIX . 'export_group_source';
	/** Export: the user meta key for the group (EXPORT_GROUP_META). */
	public const EXPORT_GROUP_META_KEY = self::PREFIX . 'export_group_meta_key';
	/** Export: roles exported as customers besides "customer". */
	public const EXPORT_ROLES = self::PREFIX . 'export_roles';

	/** Customers.csv group: blank (default; PriceRules keeps the current group). */
	public const EXPORT_GROUP_NONE = 'none';
	/** Customers.csv group: the user's WooCommerce/WordPress role. */
	public const EXPORT_GROUP_ROLE = 'role';
	/** Customers.csv group: a user meta field. */
	public const EXPORT_GROUP_META = 'user_meta';

	/** The role always exported. */
	public const CUSTOMER_ROLE = 'customer';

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

	/** Products priced on listings per page view (default, and limits: one API request holds 500). */
	public const DEFAULT_LISTING_LIMIT = 48;
	public const MIN_LISTING_LIMIT     = 1;
	public const MAX_LISTING_LIMIT     = 500;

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
	 * Whether shop, category and other product listings show PriceRules prices (default on).
	 */
	public function listing_prices(): bool {
		return 'yes' === get_option( self::LISTING_PRICES, 'yes' );
	}

	/**
	 * Products priced on listings per page view, clamped to [MIN_LISTING_LIMIT, MAX_LISTING_LIMIT].
	 */
	public function listing_limit(): int {
		return self::clamp_listing_limit( get_option( self::LISTING_LIMIT, self::DEFAULT_LISTING_LIMIT ) );
	}

	/**
	 * Clamp a listing limit to the allowed range.
	 *
	 * @param mixed $value Raw option value.
	 */
	public static function clamp_listing_limit( $value ): int {
		$limit = is_numeric( $value ) ? (int) $value : self::DEFAULT_LISTING_LIMIT;
		return max( self::MIN_LISTING_LIMIT, min( self::MAX_LISTING_LIMIT, $limit ) );
	}

	/**
	 * Where the customers.csv "group" column comes from (default: none, left blank).
	 */
	public function export_group_source(): string {
		$source = get_option( self::EXPORT_GROUP_SOURCE, self::EXPORT_GROUP_NONE );
		return in_array( $source, array( self::EXPORT_GROUP_ROLE, self::EXPORT_GROUP_META ), true ) ? $source : self::EXPORT_GROUP_NONE;
	}

	/**
	 * The user meta key holding the customer's group (EXPORT_GROUP_META), or ''.
	 */
	public function export_group_meta_key(): string {
		$key = get_option( self::EXPORT_GROUP_META_KEY, '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Roles exported as customers: "customer" plus the roles the owner selected.
	 *
	 * @return string[]
	 */
	public function export_roles(): array {
		$roles = get_option( self::EXPORT_ROLES, array() );
		$roles = is_array( $roles ) ? array_filter( array_map( 'strval', $roles ), static fn( $role ) => '' !== trim( $role ) ) : array();
		return array_values( array_unique( array_merge( array( self::CUSTOMER_ROLE ), array_map( 'trim', $roles ) ) ) );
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
