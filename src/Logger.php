<?php
/**
 * Logging through WooCommerce's logger.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to WooCommerce → Status → Logs, source "pricerules". Never logs the API key.
 */
class Logger {

	public const SOURCE = 'pricerules';

	/**
	 * Strings that must never reach the log (the API key).
	 *
	 * @var string[]
	 */
	private array $secrets = array();

	/**
	 * Register a value to redact from every message.
	 *
	 * @param string $secret The value.
	 */
	public function redact( string $secret ): void {
		if ( '' !== $secret ) {
			$this->secrets[] = $secret;
		}
	}

	/**
	 * Log a warning.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context (scalars only).
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Log an error.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context (scalars only).
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Log an informational message.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context (scalars only).
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Write one entry.
	 *
	 * @param string               $level   WooCommerce log level.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	protected function log( string $level, string $message, array $context ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$line = $message;
		if ( $context ) {
			$line .= ' ' . wp_json_encode( $context );
		}
		foreach ( $this->secrets as $secret ) {
			$line = str_replace( $secret, '[redacted]', $line );
		}
		wc_get_logger()->log( $level, $line, array( 'source' => self::SOURCE ) );
	}
}
