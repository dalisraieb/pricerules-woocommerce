<?php
/**
 * "Test connection" on the settings tab.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Safety\CurrencyGuard;

defined( 'ABSPATH' ) || exit;

/**
 * One API call with the saved key, one plain-text answer: the key is valid, the key was rejected,
 * PriceRules can't be reached, or the key is valid but the store currency doesn't match the
 * workspace currency. The key is never part of the answer.
 */
class ConnectionTest {

	public const ACTION = 'pricerules_wc_test_connection';

	public const STATUS_OK          = 'ok';
	public const STATUS_REJECTED    = 'rejected';
	public const STATUS_UNREACHABLE = 'unreachable';
	public const STATUS_CURRENCY    = 'currency';
	public const STATUS_LIMITED     = 'limited';
	public const STATUS_NO_KEY      = 'no_key';
	public const STATUS_ERROR       = 'error';

	/**
	 * Constructor.
	 *
	 * @param Client        $client   API client (with the saved key).
	 * @param CurrencyGuard $currency Currency check.
	 */
	public function __construct( private Client $client, private CurrencyGuard $currency ) {}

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
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'pricerules-woocommerce' ) ), 403 );
			return;
		}
		wp_send_json_success( $this->run() );
	}

	/**
	 * Run the test.
	 *
	 * @return array{status: string, message: string}
	 */
	public function run(): array {
		$result = $this->client->test_connection();

		switch ( $result['status'] ) {
			case Client::TEST_OK:
				$problems = $this->currency_problems();
				if ( $problems ) {
					return self::answer(
						self::STATUS_CURRENCY,
						__( 'PriceRules accepted the API key, but no PriceRules prices will be shown:', 'pricerules-woocommerce' ) . ' ' . implode( ' ', $problems )
					);
				}
				$message = __( 'Connected. PriceRules accepted the API key and the store currency matches the workspace currency.', 'pricerules-woocommerce' );
				if ( null !== $result['remaining'] ) {
					$message .= ' ' . sprintf(
						/* translators: %s: number of price resolutions left */
						__( '%s resolutions left this period.', 'pricerules-woocommerce' ),
						number_format( (float) $result['remaining'], 0, '.', ',' )
					);
				}
				return self::answer( self::STATUS_OK, $message );

			case Client::TEST_REJECTED:
				return self::answer(
					self::STATUS_REJECTED,
					__( 'PriceRules rejected the API key (401). Create a key in PriceRules under API keys, paste it above and save.', 'pricerules-woocommerce' )
				);

			case Client::TEST_UNREACHABLE:
				return self::answer(
					self::STATUS_UNREACHABLE,
					sprintf(
						/* translators: %s: what went wrong, e.g. "timeout" or "HTTP 503" */
						__( 'PriceRules could not be reached (%s). The key was not checked. Try again in a minute.', 'pricerules-woocommerce' ),
						$result['http'] > 0 ? 'HTTP ' . $result['http'] . ( '' !== $result['code'] ? ' ' . $result['code'] : '' ) : $result['code']
					)
				);

			case Client::TEST_LIMITED:
				return self::answer(
					self::STATUS_LIMITED,
					'MONTHLY_LIMIT_REACHED' === $result['code']
						? __( 'PriceRules accepted the API key, but the workspace has used all its price resolutions for this period. Customers see WooCommerce prices until the period ends or the plan changes.', 'pricerules-woocommerce' )
						: __( 'PriceRules accepted the API key, but too many requests were made in the last minute (429). Try again shortly.', 'pricerules-woocommerce' )
				);
		}

		if ( 'NO_API_KEY' === $result['code'] ) {
			return self::answer( self::STATUS_NO_KEY, __( 'No API key is saved yet. Paste the key above, save, then test.', 'pricerules-woocommerce' ) );
		}

		return self::answer(
			self::STATUS_ERROR,
			sprintf(
				/* translators: 1: HTTP status, 2: error code */
				__( 'Unexpected answer from PriceRules (HTTP %1$d, %2$s). See WooCommerce → Status → Logs, source "pricerules".', 'pricerules-woocommerce' ),
				$result['http'],
				'' !== $result['code'] ? $result['code'] : 'UNKNOWN'
			)
		);
	}

	/**
	 * Currency problems (workspace currency not set, a different store currency, a currency switcher).
	 *
	 * @return string[]
	 */
	private function currency_problems(): array {
		return array_values( $this->currency->problems() );
	}

	/**
	 * A result.
	 *
	 * @param string $status  Status.
	 * @param string $message Plain-text message.
	 * @return array{status: string, message: string}
	 */
	private static function answer( string $status, string $message ): array {
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}
}
