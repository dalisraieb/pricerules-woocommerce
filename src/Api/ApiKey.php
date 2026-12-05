<?php
/**
 * API key helpers.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Checking, masking and fingerprinting, so the key itself is never printed or used as a cache key.
 */
final class ApiKey {

	/** Longest key accepted (real keys are 56 characters). */
	public const MAX_LENGTH = 200;

	private const PREFIX_PATTERN = '/^(pf_[a-z]+_)(.*)$/';

	/**
	 * A key as it may be sent and saved: whitespace removed, printable ASCII only, at most
	 * MAX_LENGTH characters; '' otherwise.
	 *
	 * @param string $key Submitted key.
	 */
	public static function clean( string $key ): string {
		$key = (string) preg_replace( '/\s+/', '', $key );
		if ( strlen( $key ) > self::MAX_LENGTH || 1 !== preg_match( '/^[\x21-\x7E]*$/', $key ) ) {
			return '';
		}
		return $key;
	}

	/**
	 * The key as it may be shown: pf_live_1a2b••••9f0e. Short or unknown keys show only bullets.
	 *
	 * @param string $key The full key.
	 */
	public static function mask( string $key ): string {
		$key = trim( $key );
		if ( '' === $key ) {
			return '';
		}

		$prefix = '';
		$secret = $key;
		if ( preg_match( self::PREFIX_PATTERN, $key, $parts ) ) {
			$prefix = $parts[1];
			$secret = $parts[2];
		}

		// Show 4 characters at each end only when at least 16 stay hidden.
		if ( strlen( $secret ) < 24 ) {
			return $prefix . '••••';
		}

		return $prefix . substr( $secret, 0, 4 ) . '••••' . substr( $secret, -4 );
	}

	/**
	 * A short, non-reversible id for the key: changes when the key changes (cache keys, logs).
	 *
	 * @param string $key The full key.
	 */
	public static function fingerprint( string $key ): string {
		return substr( hash( 'sha256', 'pricerules-wc|' . trim( $key ) ), 0, 12 );
	}
}
