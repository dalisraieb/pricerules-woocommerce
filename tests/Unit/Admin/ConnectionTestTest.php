<?php
/**
 * "Test connection": one call, one clear answer, never the key.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\ConnectionTest;
use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class ConnectionTestTest extends TestCase {

	private ApiLog $api_log;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		$this->api_log = new ApiLog();
	}

	private function test_runner( string $key = self::API_KEY ): ConnectionTest {
		$settings = new Settings();
		return new ConnectionTest(
			new Client( $key, new Logger(), 'https://api.test/v1', $this->api_log ),
			new CurrencyGuard( $settings, new ConflictDetector() )
		);
	}

	private function ok_body( int $remaining = 499993 ): array {
		$body            = self::resolve_body( array( self::item( Client::TEST_SKU, null, 'PRODUCT_NOT_FOUND' ) ) );
		$body['data']['customer'] = null;
		$body['billing'] = array(
			'limit'     => 500000,
			'usage'     => 7,
			'remaining' => $remaining,
		);
		return $body;
	}

	/**
	 * Everything the test can show or store, for "never the key" checks.
	 */
	private function everything( array $result ): string {
		return json_encode( $result ) . json_encode( $this->api_log->entries() ) . json_encode( $this->log );
	}

	public function test_a_valid_key_with_matching_currency_is_ok(): void {
		$this->responses[] = self::http( 200, $this->ok_body(), array( 'X-Request-Id' => 'req_1' ) );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_OK, $result['status'] );
		$this->assertStringContainsString( 'accepted the API key', $result['message'] );
		$this->assertStringContainsString( '499,993 resolutions left', $result['message'] );
		$this->assertStringNotContainsString( self::API_KEY, $this->everything( $result ) );
	}

	public function test_it_makes_exactly_one_anonymous_call(): void {
		$this->responses[] = self::http( 200, $this->ok_body() );

		$this->test_runner()->run();

		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0][1]['body'], true );
		$this->assertArrayNotHasKey( 'customer_id', $body );
		$this->assertSame( array( array( 'sku' => Client::TEST_SKU, 'quantity' => 1 ) ), $body['products'] );
		$this->assertSame( 'Bearer ' . self::API_KEY, $this->requests[0][1]['headers']['Authorization'] );
	}

	public function test_a_rejected_key_says_so_and_shows_the_admin_notice(): void {
		$this->responses[] = self::http( 401, array( 'success' => false, 'error' => array( 'code' => 'UNAUTHORIZED', 'message' => 'Invalid API key' ) ) );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_REJECTED, $result['status'] );
		$this->assertStringContainsString( 'rejected the API key', $result['message'] );
		$this->assertArrayHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients );
		$this->assertStringNotContainsString( self::API_KEY, $this->everything( $result ) );
	}

	public function test_a_timeout_is_unreachable(): void {
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2500 milliseconds' );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_UNREACHABLE, $result['status'] );
		$this->assertStringContainsString( 'could not be reached (timeout)', $result['message'] );
		$this->assertStringContainsString( 'not checked', $result['message'] );
	}

	public function test_an_engine_outage_is_unreachable(): void {
		$this->responses[] = self::http( 503, array( 'success' => false, 'error' => array( 'code' => 'PRICING_ENGINE_UNAVAILABLE' ) ) );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_UNREACHABLE, $result['status'] );
		$this->assertStringContainsString( 'HTTP 503 PRICING_ENGINE_UNAVAILABLE', $result['message'] );
	}

	public function test_a_valid_key_with_another_store_currency_reports_the_mismatch(): void {
		$this->options['woocommerce_currency'] = 'USD';
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_CURRENCY, $result['status'] );
		$this->assertStringContainsString( 'accepted the API key', $result['message'] );
		$this->assertStringContainsString( 'The store currency (USD) is not the PriceRules workspace currency (EUR)', $result['message'] );
	}

	public function test_a_missing_workspace_currency_is_reported(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ] = '';
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_CURRENCY, $result['status'] );
		$this->assertStringContainsString( 'workspace currency', $result['message'] );
	}

	public function test_rate_limits_mean_the_key_is_valid(): void {
		$this->responses[] = self::http( 429, array( 'success' => false, 'error' => array( 'code' => 'MONTHLY_LIMIT_REACHED' ) ) );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_LIMITED, $result['status'] );
		$this->assertStringContainsString( 'used all its price resolutions', $result['message'] );
	}

	public function test_no_saved_key_makes_no_call(): void {
		$result = $this->test_runner( '' )->run();

		$this->assertSame( ConnectionTest::STATUS_NO_KEY, $result['status'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_an_unexpected_answer_is_an_error(): void {
		$this->responses[] = self::http( 200, '<html>proxy</html>' );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::STATUS_ERROR, $result['status'] );
		$this->assertStringContainsString( 'HTTP 200, UNEXPECTED_RESPONSE', $result['message'] );
	}

	public function test_success_clears_the_401_notice_and_the_pause(): void {
		$backoff                                          = Client::BACKOFF_TRANSIENT . ApiKey::fingerprint( self::API_KEY );
		$this->transients[ Client::AUTH_ERROR_TRANSIENT ] = array( time(), 60 );
		$this->transients[ $backoff ]                     = array( time() + 300, 300 );
		$this->responses[]                                = self::http( 200, $this->ok_body() );

		$this->test_runner()->run();

		$this->assertArrayNotHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients );
		$this->assertArrayNotHasKey( $backoff, $this->transients );
	}

	public function test_it_runs_even_while_calls_are_paused(): void {
		$this->transients[ Client::BACKOFF_TRANSIENT . ApiKey::fingerprint( self::API_KEY ) ] = array( time() + 300, 300 );
		$this->responses[] = self::http( 200, $this->ok_body() );

		$this->assertSame( ConnectionTest::STATUS_OK, $this->test_runner()->run()['status'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_the_call_is_logged_as_a_connection_test(): void {
		$this->responses[] = self::http( 200, $this->ok_body(), array( 'X-Request-Id' => 'req_test_1' ) );

		$this->test_runner()->run();

		$entry = $this->api_log->entries()[0];
		$this->assertSame( ApiLog::KIND_TEST, $entry['kind'] );
		$this->assertSame( 200, $entry['status'] );
		$this->assertSame( 1, $entry['lines'] );
		$this->assertSame( 'req_test_1', $entry['request_id'] );
	}

	public function test_the_ajax_handler_checks_the_nonce_and_capability(): void {
		Functions\expect( 'check_ajax_referer' )->once()->with( ConnectionTest::ACTION );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_send_json_error' )->once()->with( \Mockery::type( 'array' ), 403 );
		Functions\expect( 'wp_send_json_success' )->never();

		$this->test_runner()->handle();

		$this->assertSame( array(), $this->requests );
	}

	public function test_the_ajax_handler_returns_the_result(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->responses[] = self::http( 200, $this->ok_body() );
		$sent              = null;
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);

		$this->test_runner()->handle();

		$this->assertSame( ConnectionTest::STATUS_OK, $sent['status'] );
		$this->assertStringNotContainsString( self::API_KEY, (string) json_encode( $sent ) );
	}
}
