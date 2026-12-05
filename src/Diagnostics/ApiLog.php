<?php
/**
 * The last API calls, for the settings page.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the last MAX_ENTRIES API calls and client-side errors: time, HTTP status, duration, line
 * count, result code and the API's request ID. Nothing else: no key, no customer, no SKU, no price.
 *
 * Stored as one transient (not autoloaded, expires after a month without calls). Best effort: two
 * calls finishing at the same moment may keep only one of the two entries.
 */
class ApiLog {

	public const TRANSIENT   = 'pricerules_wc_api_log';
	public const MAX_ENTRIES = 100;
	public const TTL         = 30 * 86400;

	public const KIND_RESOLVE = 'resolve';
	public const KIND_TEST    = 'test';
	public const KIND_LISTING = 'listing';

	/** Result of a call that returned usable prices. */
	public const RESULT_OK = 'OK';

	/**
	 * Add an entry (newest first).
	 *
	 * @param string $kind        KIND_RESOLVE, KIND_LISTING or KIND_TEST.
	 * @param int    $status      HTTP status, 0 when there was no response.
	 * @param int    $duration_ms Duration in milliseconds.
	 * @param int    $lines       Product lines in the request.
	 * @param string $result      RESULT_OK, the API's error code, or a client-side code (timeout, …).
	 * @param string $request_id  The API's X-Request-Id, if any.
	 */
	public function record( string $kind, int $status, int $duration_ms, int $lines, string $result, string $request_id = '' ): void {
		$entries = $this->entries();
		array_unshift(
			$entries,
			array(
				'time'        => time(),
				'kind'        => $kind,
				'status'      => $status,
				'duration_ms' => max( 0, $duration_ms ),
				'lines'       => max( 0, $lines ),
				'result'      => self::clean( $result, 64 ),
				'request_id'  => self::clean( $request_id, 64 ),
			)
		);
		set_transient( self::TRANSIENT, array_slice( $entries, 0, self::MAX_ENTRIES ), self::TTL );
	}

	/**
	 * Entries, newest first.
	 *
	 * @return array<int, array{time: int, kind: string, status: int, duration_ms: int, lines: int, result: string, request_id: string}>
	 */
	public function entries(): array {
		$stored = get_transient( self::TRANSIENT );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$entries = array();
		foreach ( $stored as $entry ) {
			if ( is_array( $entry ) && isset( $entry['time'], $entry['status'], $entry['result'] ) ) {
				$entries[] = array(
					'time'        => (int) $entry['time'],
					'kind'        => (string) ( $entry['kind'] ?? self::KIND_RESOLVE ),
					'status'      => (int) $entry['status'],
					'duration_ms' => (int) ( $entry['duration_ms'] ?? 0 ),
					'lines'       => (int) ( $entry['lines'] ?? 0 ),
					'result'      => (string) $entry['result'],
					'request_id'  => (string) ( $entry['request_id'] ?? '' ),
				);
			}
		}
		return array_slice( $entries, 0, self::MAX_ENTRIES );
	}

	/**
	 * Keep codes and request IDs short and printable.
	 *
	 * @param string $value  Value.
	 * @param int    $length Maximum length.
	 */
	private static function clean( string $value, int $length ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_.:\-]/', '', $value ), 0, $length );
	}
}
