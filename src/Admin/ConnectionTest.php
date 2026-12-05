<?php
/**
 * "Test connection" on the settings tab.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use Closure;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One API call, one plain-text answer: the key is valid, the key was rejected, PriceRules can't be
 * reached, or the key is valid but the store currency doesn't match the workspace currency.
 *
 * The key tested is the one typed in the API key field, if any (sent only in this nonce-protected,
 * capability-checked AJAX request), otherwise the saved key. A typed key is used for this one call
 * and dropped: it is never saved, logged or printed, and testing it changes nothing stored for the
 * saved key. The answer says which key was tested and never contains the key.
 */
class ConnectionTest {

	public const ACTION = 'pricerules_wc_test_connection';

	/** The POST field holding the typed key. */
	public const TYPED_KEY_FIELD = 'api_key';

	/** Longest typed key accepted (real keys are 56 characters). */
	public const MAX_KEY_LENGTH = 200;

	public const STATUS_OK          = 'ok';
	public const STATUS_REJECTED    = 'rejected';
	public const STATUS_UNREACHABLE = 'unreachable';
	public const STATUS_CURRENCY    = 'currency';
	public const STATUS_LIMITED     = 'limited';
	public const STATUS_NO_KEY      = 'no_key';
	public const STATUS_ERROR       = 'error';

	public const TESTED_TYPED = 'typed';
	public const TESTED_SAVED = 'saved';

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings    Settings (the saved key).
	 * @param CurrencyGuard $currency    Currency check.
	 * @param Closure       $make_client Builds a Client for a key: fn( string $key ): Client.
	 */
	public function __construct( private Settings $settings, private CurrencyGuard $currency, private Closure $make_client ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The admin-ajax handler.
	 */
	public function handle(): void {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'pricerules-for-woocommerce' ) ), 403 );
			return;
		}
		// The nonce was checked above.
		$typed = isset( $_POST[ self::TYPED_KEY_FIELD ] ) ? self::clean_key( sanitize_text_field( wp_unslash( $_POST[ self::TYPED_KEY_FIELD ] ) ) ) : '';
		wp_send_json_success( $this->run( $typed ) );
	}

	/**
	 * Run the test.
	 *
	 * @param string $typed_key The key typed in the API key field ('' = test the saved key).
	 * @return array{status: string, tested: string, message: string}
	 */
	public function run( string $typed_key = '' ): array {
		$typed_key = self::clean_key( $typed_key );
		$saved_key = $this->settings->api_key();
		// A typed key equal to the saved one is the saved key.
		$typed  = '' !== $typed_key && $typed_key !== $saved_key;
		$tested = $typed ? self::TESTED_TYPED : self::TESTED_SAVED;
		$key    = $typed ? $typed_key : $saved_key;

		if ( '' === $key ) {
			return self::answer( self::STATUS_NO_KEY, $tested, __( 'No API key to test. Paste your key in the API key field, then click Test connection.', 'pricerules-for-woocommerce' ) );
		}

		$client = ( $this->make_client )( $key );
		$result = $client instanceof Client ? $client->test_connection( ! $typed ) : array(
			'status'    => Client::TEST_ERROR,
			'http'      => 0,
			'code'      => 'NO_CLIENT',
			'remaining' => null,
		);
		unset( $key, $typed_key, $client );

		return $this->describe( $result, $tested );
	}

	/**
	 * Turn the client's result into an answer.
	 *
	 * @param array{status: string, http: int, code: string, remaining: int|null} $result Client result.
	 * @param string                                                              $tested TESTED_TYPED or TESTED_SAVED.
	 * @return array{status: string, tested: string, message: string}
	 */
	private function describe( array $result, string $tested ): array {
		$typed = self::TESTED_TYPED === $tested;
		$save  = $typed ? ' ' . __( 'Click Save changes to keep this key.', 'pricerules-for-woocommerce' ) : '';

		switch ( $result['status'] ) {
			case Client::TEST_OK:
				$problems = array_values( $this->currency->problems() );
				if ( $problems ) {
					return self::answer(
						self::STATUS_CURRENCY,
						$tested,
						__( 'PriceRules accepted the API key, but no PriceRules prices will be shown:', 'pricerules-for-woocommerce' ) . ' ' . implode( ' ', $problems ) . $save
					);
				}
				$message = __( 'Connected. PriceRules accepted the API key and the store currency matches the workspace currency.', 'pricerules-for-woocommerce' );
				if ( null !== $result['remaining'] ) {
					$message .= ' ' . sprintf(
						/* translators: %s: number of price resolutions left */
						__( '%s resolutions left this period.', 'pricerules-for-woocommerce' ),
						number_format( (float) $result['remaining'], 0, '.', ',' )
					);
				}
				return self::answer( self::STATUS_OK, $tested, $message . $save );

			case Client::TEST_REJECTED:
				return self::answer(
					self::STATUS_REJECTED,
					$tested,
					$typed
						? __( 'PriceRules rejected this key (401). Check that you copied the whole key from PriceRules under API keys.', 'pricerules-for-woocommerce' )
						: __( 'PriceRules rejected the API key (401). Create a key in PriceRules under API keys, paste it above and save.', 'pricerules-for-woocommerce' )
				);

			case Client::TEST_UNREACHABLE:
				return self::answer(
					self::STATUS_UNREACHABLE,
					$tested,
					sprintf(
						/* translators: %s: what went wrong, e.g. "timeout" or "HTTP 503" */
						__( 'PriceRules could not be reached (%s). The key was not checked. Try again in a minute.', 'pricerules-for-woocommerce' ),
						$result['http'] > 0 ? 'HTTP ' . $result['http'] . ( '' !== $result['code'] ? ' ' . $result['code'] : '' ) : $result['code']
					)
				);

			case Client::TEST_LIMITED:
				return self::answer(
					self::STATUS_LIMITED,
					$tested,
					( 'MONTHLY_LIMIT_REACHED' === $result['code']
						? __( 'PriceRules accepted the API key, but the workspace has used all its price resolutions for this period. Customers see WooCommerce prices until the period ends or the plan changes.', 'pricerules-for-woocommerce' )
						: __( 'PriceRules accepted the API key, but too many requests were made in the last minute (429). Try again shortly.', 'pricerules-for-woocommerce' ) ) . $save
				);
		}

		return self::answer(
			self::STATUS_ERROR,
			$tested,
			sprintf(
				/* translators: 1: HTTP status, 2: error code */
				__( 'Unexpected answer from PriceRules (HTTP %1$d, %2$s). See WooCommerce → Status → Logs, source "pricerules".', 'pricerules-for-woocommerce' ),
				$result['http'],
				'' !== $result['code'] ? $result['code'] : 'UNKNOWN'
			)
		);
	}

	/**
	 * A key as it may be sent: no whitespace, printable ASCII only, bounded length; '' otherwise.
	 *
	 * @param string $key Submitted key.
	 */
	private static function clean_key( string $key ): string {
		$key = (string) preg_replace( '/\s+/', '', $key );
		if ( strlen( $key ) > self::MAX_KEY_LENGTH || 1 !== preg_match( '/^[\x21-\x7E]*$/', $key ) ) {
			return '';
		}
		return $key;
	}

	/**
	 * A result, its message starting with which key was tested.
	 *
	 * @param string $status  Status.
	 * @param string $tested  TESTED_TYPED or TESTED_SAVED.
	 * @param string $message Plain-text message.
	 * @return array{status: string, tested: string, message: string}
	 */
	private static function answer( string $status, string $tested, string $message ): array {
		$which = self::TESTED_TYPED === $tested
			? __( 'Tested the key you typed (not saved yet).', 'pricerules-for-woocommerce' )
			: __( 'Tested the saved key.', 'pricerules-for-woocommerce' );
		return array(
			'status'  => $status,
			'tested'  => $tested,
			'message' => $which . ' ' . $message,
		);
	}
}
