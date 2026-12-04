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

	/** A made-up key typed in the field, different from the saved one. Not a credential. */
	private const TYPED_KEY = 'pf_live_9e8d7c6b5a4f30211e0d9c8b7a6f5e4d3c2b1a0f9e8d7c6b';

	private ApiLog $api_log;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( fn( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'add_option' )->never();
		$this->api_log = new ApiLog();
		$_POST         = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * The test, with a saved key.
	 *
	 * @param string $saved_key The saved key.
	 */
	private function test_runner( string $saved_key = self::API_KEY ): ConnectionTest {
		$this->options[ Settings::API_KEY ] = $saved_key;
		$settings                           = new Settings();
		return new ConnectionTest(
			$settings,
			new CurrencyGuard( $settings, new ConflictDetector() ),
			fn( string $key ): Client => new Client( $key, new Logger(), 'https://api.test/v1', $this->api_log )
		);
	}

	/**
	 * The key sent in the last request's Authorization header.
	 */
	private function sent_key(): string {
		return substr( end( $this->requests )[1]['headers']['Authorization'], strlen( 'Bearer ' ) );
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

	public function test_the_result_says_the_saved_key_was_tested(): void {
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run();

		$this->assertSame( ConnectionTest::TESTED_SAVED, $result['tested'] );
		$this->assertStringStartsWith( 'Tested the saved key. Connected.', $result['message'] );
		$this->assertStringNotContainsString( 'Save changes', $result['message'] );
	}

	public function test_a_typed_key_is_tested_instead_of_the_saved_one(): void {
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run( self::TYPED_KEY );

		$this->assertSame( self::TYPED_KEY, $this->sent_key() );
		$this->assertSame( ConnectionTest::STATUS_OK, $result['status'] );
		$this->assertSame( ConnectionTest::TESTED_TYPED, $result['tested'] );
		$this->assertStringStartsWith( 'Tested the key you typed (not saved yet). Connected.', $result['message'] );
		$this->assertStringEndsWith( 'Click Save changes to keep this key.', $result['message'] );
	}

	public function test_an_empty_or_blank_field_tests_the_saved_key(): void {
		foreach ( array( '', "  \n\t " ) as $typed ) {
			$this->responses[] = self::http( 200, $this->ok_body() );

			$result = $this->test_runner()->run( $typed );

			$this->assertSame( self::API_KEY, $this->sent_key() );
			$this->assertSame( ConnectionTest::TESTED_SAVED, $result['tested'] );
		}
	}

	public function test_typing_the_saved_key_again_counts_as_the_saved_key(): void {
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run( ' ' . self::API_KEY . ' ' );

		$this->assertSame( self::API_KEY, $this->sent_key() );
		$this->assertSame( ConnectionTest::TESTED_SAVED, $result['tested'] );
	}

	public function test_a_typed_key_can_be_tested_before_any_key_is_saved(): void {
		$this->responses[] = self::http( 200, $this->ok_body() );

		$result = $this->test_runner( '' )->run( self::TYPED_KEY );

		$this->assertSame( ConnectionTest::STATUS_OK, $result['status'] );
		$this->assertSame( self::TYPED_KEY, $this->sent_key() );
	}

	public function test_a_valid_typed_key_with_a_currency_problem_still_asks_to_save(): void {
		$this->options[ Settings::WORKSPACE_CURRENCY ] = '';
		$this->responses[]                             = self::http( 200, $this->ok_body() );

		$result = $this->test_runner()->run( self::TYPED_KEY );

		$this->assertSame( ConnectionTest::STATUS_CURRENCY, $result['status'] );
		$this->assertStringEndsWith( 'Click Save changes to keep this key.', $result['message'] );
	}

	public function test_a_rejected_typed_key_does_not_touch_the_saved_keys_state(): void {
		$this->responses[] = self::http( 401, array( 'success' => false, 'error' => array( 'code' => 'UNAUTHORIZED' ) ) );

		$result = $this->test_runner()->run( self::TYPED_KEY );

		$this->assertSame( ConnectionTest::STATUS_REJECTED, $result['status'] );
		$this->assertStringStartsWith( 'Tested the key you typed (not saved yet). PriceRules rejected this key', $result['message'] );
		$this->assertStringNotContainsString( 'Save changes', $result['message'] );
		$this->assertArrayNotHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients, 'No "key rejected" notice for a key that was never saved.' );
	}

	public function test_a_working_typed_key_does_not_clear_the_saved_keys_state(): void {
		$backoff                                          = Client::BACKOFF_TRANSIENT . ApiKey::fingerprint( self::API_KEY );
		$this->transients[ Client::AUTH_ERROR_TRANSIENT ] = array( time(), 60 );
		$this->transients[ $backoff ]                     = array( time() + 300, 300 );
		$this->responses[]                                = self::http( 200, $this->ok_body() );

		$this->test_runner()->run( self::TYPED_KEY );

		$this->assertArrayHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients );
		$this->assertArrayHasKey( $backoff, $this->transients );
	}

	public function test_a_typed_key_is_never_stored_logged_or_shown(): void {
		$fingerprint = ApiKey::fingerprint( self::TYPED_KEY );
		$secret      = substr( self::TYPED_KEY, 8 );
		$outcomes    = array(
			self::http( 200, $this->ok_body(), array( 'X-Request-Id' => 'req_1' ) ),
			self::http( 401, array( 'success' => false, 'error' => array( 'code' => 'UNAUTHORIZED' ) ) ),
			self::http( 503, array( 'success' => false, 'error' => array( 'code' => 'PRICING_ENGINE_UNAVAILABLE' ) ) ),
			new \WP_Error( 'http_request_failed', 'cURL error 28: timed out; Authorization: Bearer ' . self::TYPED_KEY ),
			self::http( 200, 'Bearer ' . self::TYPED_KEY ),
		);
		$results = array();
		foreach ( $outcomes as $outcome ) {
			$this->responses[] = $outcome;
			$results[]         = $this->test_runner()->run( self::TYPED_KEY );
		}
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_hash' )->alias( fn( $data ) => md5( (string) $data ) );
		Functions\when( 'wp_date' )->alias( fn( $format, $timestamp ) => gmdate( 'Y-m-d H:i', $timestamp ) );
		ob_start();
		( new \PriceRules\WooCommerce\Admin\DiagnosticsPanel( $this->api_log, new \PriceRules\WooCommerce\Diagnostics\CustomerStats() ) )->render();
		$panel = (string) ob_get_clean();

		$this->assertCount( 5, $this->requests, 'One call per test.' );
		$this->assertCount( 5, $this->api_log->entries(), 'Each test is in the call log.' );
		$everything = json_encode( $results ) . json_encode( $this->transients ) . json_encode( $this->options ) . json_encode( $this->log ) . $panel;
		foreach ( array( self::TYPED_KEY, $secret, $fingerprint ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $everything );
		}
		$this->assertSame( self::API_KEY, $this->options[ Settings::API_KEY ], 'The saved key is unchanged.' );
	}

	public function test_the_ajax_handler_tests_the_posted_key(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_POST[ ConnectionTest::TYPED_KEY_FIELD ] = ' ' . self::TYPED_KEY . "\n";
		$this->responses[]                        = self::http( 200, $this->ok_body() );
		$sent                                     = null;
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);

		$this->test_runner()->handle();

		$this->assertSame( self::TYPED_KEY, $this->sent_key() );
		$this->assertSame( ConnectionTest::TESTED_TYPED, $sent['tested'] );
		$this->assertStringNotContainsString( self::TYPED_KEY, (string) json_encode( $sent ) );
	}

	public function test_the_ajax_handler_rejects_before_reading_the_key(): void {
		Functions\expect( 'check_ajax_referer' )->once()->with( ConnectionTest::ACTION );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_send_json_error' )->once();
		Functions\expect( 'sanitize_text_field' )->never();
		$_POST[ ConnectionTest::TYPED_KEY_FIELD ] = self::TYPED_KEY;

		$this->test_runner()->handle();

		$this->assertSame( array(), $this->requests );
	}

	public function test_odd_input_is_not_sent_as_a_key(): void {
		foreach ( array( "pf_live_abc\x00def", str_repeat( 'a', ConnectionTest::MAX_KEY_LENGTH + 1 ), 'pf_live_é' ) as $typed ) {
			$this->responses[] = self::http( 200, $this->ok_body() );

			$result = $this->test_runner()->run( $typed );

			$this->assertSame( self::API_KEY, $this->sent_key(), 'Falls back to the saved key.' );
			$this->assertSame( ConnectionTest::TESTED_SAVED, $result['tested'] );
		}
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
