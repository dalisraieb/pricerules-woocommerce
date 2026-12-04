<?php
/**
 * Counts customers PriceRules couldn't price.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Two counts for the settings page: logged-in customers with no customer code (the mapping gave
 * nothing, so WooCommerce prices were shown) and customer codes PriceRules doesn't know.
 *
 * Only keyed hashes (wp_hash) of user IDs and customer codes are kept, to count each customer once;
 * no email, code or name is stored. A customer is written once, then only read, so a busy store
 * doesn't write on every page view. At most MAX_TRACKED customers per count.
 */
class CustomerStats {

	public const TRANSIENT    = 'pricerules_wc_customer_stats';
	public const MAX_TRACKED  = 1000;
	public const TTL          = 30 * 86400;
	public const NO_MAPPING   = 'no_mapping';
	public const NOT_FOUND    = 'not_found';
	private const KINDS       = array( self::NO_MAPPING, self::NOT_FOUND );
	private const SINCE_FIELD = 'since';

	/**
	 * Hashes already seen in this request, per kind (skips repeated reads).
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $seen = array();

	/**
	 * A logged-in user had no customer code.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public function no_mapping( int $user_id ): void {
		if ( $user_id > 0 ) {
			$this->add( self::NO_MAPPING, 'user:' . $user_id );
		}
	}

	/**
	 * PriceRules answered CUSTOMER_NOT_FOUND for a customer code.
	 *
	 * @param string $customer_id The customer_id sent.
	 */
	public function not_found( string $customer_id ): void {
		if ( '' !== $customer_id ) {
			$this->add( self::NOT_FOUND, 'customer:' . $customer_id );
		}
	}

	/**
	 * Counts and the time counting started (null when nothing was counted yet).
	 *
	 * @return array{no_mapping: int, not_found: int, since: int|null}
	 */
	public function counts(): array {
		$stored = $this->stored();
		return array(
			self::NO_MAPPING => count( $stored[ self::NO_MAPPING ] ),
			self::NOT_FOUND  => count( $stored[ self::NOT_FOUND ] ),
			'since'          => $stored[ self::SINCE_FIELD ],
		);
	}

	/**
	 * Count one customer once.
	 *
	 * @param string $kind  NO_MAPPING or NOT_FOUND.
	 * @param string $value What identifies the customer (hashed before storing).
	 */
	private function add( string $kind, string $value ): void {
		$hash = substr( wp_hash( 'pricerules-wc|' . $value ), 0, 16 );
		if ( isset( $this->seen[ $kind ][ $hash ] ) ) {
			return;
		}
		$this->seen[ $kind ][ $hash ] = true;

		$stored = $this->stored();
		if ( isset( $stored[ $kind ][ $hash ] ) || count( $stored[ $kind ] ) >= self::MAX_TRACKED ) {
			return;
		}
		$stored[ $kind ][ $hash ]    = time();
		$stored[ self::SINCE_FIELD ] = $stored[ self::SINCE_FIELD ] ?? time();
		set_transient( self::TRANSIENT, $stored, self::TTL );
	}

	/**
	 * The stored counts, normalised.
	 *
	 * @return array{no_mapping: array<string, int>, not_found: array<string, int>, since: int|null}
	 */
	private function stored(): array {
		$stored = get_transient( self::TRANSIENT );
		$stored = is_array( $stored ) ? $stored : array();
		$result = array( self::SINCE_FIELD => isset( $stored[ self::SINCE_FIELD ] ) && is_int( $stored[ self::SINCE_FIELD ] ) ? $stored[ self::SINCE_FIELD ] : null );
		foreach ( self::KINDS as $kind ) {
			$result[ $kind ] = isset( $stored[ $kind ] ) && is_array( $stored[ $kind ] ) ? $stored[ $kind ] : array();
		}
		return $result;
	}
}
