<?php
/**
 * PriceRules API client.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Api;

use PriceRules\WooCommerce\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Calls POST /pricing/resolve once, within a fixed time budget, and never retries or waits.
 *
 * Every failure (timeout, connection error, non-200, unexpected body) returns null: the caller
 * keeps WooCommerce's own prices. After a failure the client stops calling for a short time
 * (a circuit breaker), so an outage costs one slow request, not one per page view.
 */
class Client {

	public const DEFAULT_BASE_URL = 'https://pricerules.app/api/v1';

	/** Total time for one call, in seconds (connect included). */
	public const TIMEOUT = 2.5;

	/** Products in one request (the API rejects more with 422). */
	public const MAX_PRODUCTS = 500;

	/** Quantity limits of the API. */
	public const MAX_QUANTITY = 10000;

	/** Longest pause honoured from Retry-After, in seconds. */
	public const MAX_BACKOFF = 60;

	/** Pause after a timeout, connection error or 5xx without Retry-After. */
	public const ERROR_BACKOFF = 30;

	/** Pause after 401: the key is wrong until an admin changes it. */
	public const AUTH_BACKOFF = 300;

	/** Pause after MONTHLY_LIMIT_REACHED. */
	public const QUOTA_BACKOFF = 900;

	public const BACKOFF_TRANSIENT    = 'pricerules_wc_backoff_';
	public const AUTH_ERROR_TRANSIENT = 'pricerules_wc_auth_error';

	/** The match_reason values that never change the WooCommerce price. */
	private const NO_PRICE_REASONS = array( 'NO_RULE', 'RULE_EXCEEDS_BASE_PRICE', 'PRODUCT_NOT_FOUND' );

	/**
	 * Constructor.
	 *
	 * @param string $api_key  The API key.
	 * @param Logger $logger   Logger.
	 * @param string $base_url API base URL.
	 */
	public function __construct(
		private string $api_key,
		private Logger $logger,
		private string $base_url = self::DEFAULT_BASE_URL
	) {
		$this->logger->redact( $api_key );
	}

	/**
	 * Resolve prices for one customer.
	 *
	 * @param string             $customer_id PriceRules customer_id (never empty).
	 * @param array<string, int> $products    SKU => quantity, at most MAX_PRODUCTS.
	 * @return array<string, PriceQuote>|null SKU => quote, or null when nothing can be trusted.
	 */
	public function resolve( string $customer_id, array $products ): ?array {
		if ( '' === $this->api_key || '' === $customer_id || ! $products ) {
			return null;
		}
		if ( count( $products ) > self::MAX_PRODUCTS ) {
			$this->logger->warning( 'Too many SKUs for one request; WooCommerce prices kept.', array( 'skus' => count( $products ) ) );
			return null;
		}
		if ( $this->in_backoff() ) {
			return null;
		}

		$lines = array();
		foreach ( $products as $sku => $quantity ) {
			$lines[] = array(
				'sku'      => (string) $sku,
				'quantity' => max( 1, min( self::MAX_QUANTITY, (int) $quantity ) ),
			);
		}

		$response = wp_remote_post(
			$this->base_url . '/pricing/resolve',
			array(
				'timeout'             => self::TIMEOUT,
				'connect_timeout'     => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => 2 * 1024 * 1024,
				'user-agent'          => 'pricerules-woocommerce/' . ( defined( 'PRICERULES_WC_VERSION' ) ? PRICERULES_WC_VERSION : 'dev' ),
				'headers'             => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'                => wp_json_encode(
					array(
						'customer_id' => $customer_id,
						'products'    => $lines,
						'mode'        => 'business',
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->logger->error(
				'PriceRules API unreachable or timed out; WooCommerce prices kept.',
				array( 'error' => $response->get_error_code() . ': ' . $response->get_error_message() )
			);
			$this->start_backoff( self::ERROR_BACKOFF );
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status ) {
			$this->handle_error_status( $status, $response, is_array( $body ) ? $body : null );
			return null;
		}

		$quotes = $this->parse( $body, $lines );
		if ( null === $quotes ) {
			$this->logger->error(
				'Unexpected response from the PriceRules API; WooCommerce prices kept.',
				array( 'request_id' => (string) wp_remote_retrieve_header( $response, 'x-request-id' ) )
			);
			return null;
		}

		return $quotes;
	}

	/**
	 * Turn a 200 body into quotes, or null when it doesn't match the contract.
	 *
	 * @param mixed                                         $body  Decoded JSON.
	 * @param array<int, array{sku: string, quantity: int}> $lines The request's lines.
	 * @return array<string, PriceQuote>|null
	 */
	private function parse( $body, array $lines ): ?array {
		if ( ! is_array( $body ) || true !== ( $body['success'] ?? null ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return null;
		}
		$data  = $body['data'];
		$items = $data['items'] ?? null;
		if ( ! is_array( $items ) || count( $items ) !== count( $lines ) || ! array_is_list( $items ) ) {
			return null;
		}

		$customer = $data['customer'] ?? null;
		$found    = is_array( $customer ) && true === ( $customer['found'] ?? null );

		$quotes = array();
		foreach ( $lines as $index => $line ) {
			$item = $items[ $index ];
			if ( ! is_array( $item ) || ( $item['sku'] ?? null ) !== $line['sku'] || ! is_string( $item['match_reason'] ?? null ) ) {
				return null;
			}

			if ( ! $found ) {
				// Unknown customer: the API priced it as anonymous. Keep WooCommerce's price.
				$quotes[ $line['sku'] ] = new PriceQuote( null, 'CUSTOMER_NOT_FOUND' );
				continue;
			}

			$reason = $item['match_reason'];
			$rule   = $item['applied_rule'] ?? null;
			$final  = $item['final_price'] ?? null;

			if ( in_array( $reason, self::NO_PRICE_REASONS, true ) || ! is_array( $rule ) ) {
				$quotes[ $line['sku'] ] = new PriceQuote( null, $reason );
				continue;
			}

			if ( ! is_int( $final ) && ! is_float( $final ) ) {
				return null;
			}
			if ( ! is_finite( (float) $final ) || $final < 0 ) {
				return null;
			}

			$quotes[ $line['sku'] ] = new PriceQuote(
				self::format_price( (float) $final ),
				$reason,
				is_string( $rule['name'] ?? null ) ? $rule['name'] : null
			);
		}

		if ( ! $found ) {
			$this->logger->info( 'Customer not found in PriceRules; WooCommerce prices kept.', array( 'customer_id' => $this->describe_customer( $data ) ) );
		}

		return $quotes;
	}

	/**
	 * Log a non-200 response and pause calls as appropriate. Never waits.
	 *
	 * @param int                       $status   HTTP status.
	 * @param array<string, mixed>      $response The wp_remote_post response.
	 * @param array<string, mixed>|null $body     Decoded error body, if JSON.
	 */
	private function handle_error_status( int $status, array $response, ?array $body ): void {
		$code        = is_array( $body ) && is_array( $body['error'] ?? null ) && is_string( $body['error']['code'] ?? null ) ? $body['error']['code'] : 'UNKNOWN';
		$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
		$retry_after = is_numeric( $retry_after ) ? (int) $retry_after : 0;

		$this->logger->error(
			'PriceRules API error; WooCommerce prices kept.',
			array(
				'status'     => $status,
				'code'       => $code,
				'request_id' => (string) wp_remote_retrieve_header( $response, 'x-request-id' ),
			)
		);

		if ( 401 === $status ) {
			set_transient( self::AUTH_ERROR_TRANSIENT, time(), DAY_IN_SECONDS );
			$this->start_backoff( self::AUTH_BACKOFF );
			return;
		}
		if ( 429 === $status && 'MONTHLY_LIMIT_REACHED' === $code ) {
			$this->start_backoff( self::QUOTA_BACKOFF );
			return;
		}
		if ( 429 === $status || 503 === $status ) {
			$this->start_backoff( $retry_after > 0 ? min( $retry_after, self::MAX_BACKOFF ) : self::ERROR_BACKOFF );
			return;
		}
		if ( $status >= 500 ) {
			$this->start_backoff( self::ERROR_BACKOFF );
		}
		// 400 / 422: a bug on our side for this request only; no pause.
	}

	/**
	 * Whether calls are paused after a recent failure.
	 */
	public function in_backoff(): bool {
		return false !== get_transient( $this->backoff_key() );
	}

	/**
	 * Pause calls for some seconds.
	 *
	 * @param int $seconds Seconds.
	 */
	private function start_backoff( int $seconds ): void {
		set_transient( $this->backoff_key(), time() + $seconds, max( 1, $seconds ) );
	}

	/**
	 * Transient name for this key's pause.
	 */
	private function backoff_key(): string {
		return self::BACKOFF_TRANSIENT . ApiKey::fingerprint( $this->api_key );
	}

	/**
	 * The customer id the API echoed, for logs.
	 *
	 * @param array<string, mixed> $data Response data.
	 */
	private function describe_customer( array $data ): string {
		$customer = $data['customer'] ?? null;
		return is_array( $customer ) && is_string( $customer['id'] ?? null ) ? $customer['id'] : '';
	}

	/**
	 * A price as a WooCommerce decimal string, keeping up to 4 decimals (the API's precision).
	 *
	 * @param float $price Price.
	 */
	public static function format_price( float $price ): string {
		$formatted = rtrim( rtrim( number_format( $price, 4, '.', '' ), '0' ), '.' );
		return '' === $formatted ? '0' : $formatted;
	}
}
