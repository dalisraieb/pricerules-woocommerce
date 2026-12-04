<?php
/**
 * The log of recent API calls: time, status, duration, lines; no secrets, no personal data.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Diagnostics;

use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Tests\TestCase;

class ApiLogTest extends TestCase {

	private ApiLog $api_log;

	protected function setUp(): void {
		parent::setUp();
		$this->api_log = new ApiLog();
	}

	private function client(): Client {
		return new Client( self::API_KEY, new Logger(), 'https://api.test/v1', $this->api_log );
	}

	public function test_a_successful_call_is_logged_with_status_duration_lines_and_request_id(): void {
		$this->responses[] = self::http(
			200,
			self::resolve_body( array( self::item( 'BOLT-10', 8.0 ), self::item( 'NUT-5', 2.0 ) ) ),
			array( 'X-Request-Id' => 'req_abc123' )
		);

		$this->client()->resolve( 'jane@example.com', array( 'BOLT-10' => 1, 'NUT-5' => 1 ) );

		$entries = $this->api_log->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( ApiLog::KIND_RESOLVE, $entries[0]['kind'] );
		$this->assertSame( 200, $entries[0]['status'] );
		$this->assertSame( 2, $entries[0]['lines'] );
		$this->assertSame( ApiLog::RESULT_OK, $entries[0]['result'] );
		$this->assertSame( 'req_abc123', $entries[0]['request_id'] );
		$this->assertGreaterThanOrEqual( 0, $entries[0]['duration_ms'] );
		$this->assertEqualsWithDelta( time(), $entries[0]['time'], 5 );
	}

	public function test_errors_are_logged_with_their_code(): void {
		$this->responses[] = self::http( 401, array( 'success' => false, 'error' => array( 'code' => 'UNAUTHORIZED' ) ) );
		$this->client()->resolve( '42', array( 'A' => 1 ) );

		// Keep the log, drop the pause the error started.
		$this->transients  = array_intersect_key( $this->transients, array( ApiLog::TRANSIENT => true ) );
		$this->responses[] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2500 milliseconds with 0 bytes received from https://api.test/v1' );
		$this->client()->resolve( '42', array( 'A' => 1 ) );

		$this->transients = array_intersect_key( $this->transients, array( ApiLog::TRANSIENT => true ) );
		$this->responses[] = self::http( 200, '{"success":true}' );
		$this->client()->resolve( '42', array( 'A' => 1 ) );

		$entries = $this->api_log->entries();
		$this->assertSame( array( 'UNEXPECTED_RESPONSE', 'timeout', 'UNAUTHORIZED' ), array_column( $entries, 'result' ) );
		$this->assertSame( array( 200, 0, 401 ), array_column( $entries, 'status' ) );
	}

	public function test_refused_requests_are_logged_as_errors(): void {
		$products = array();
		for ( $i = 0; $i <= Client::MAX_PRODUCTS; $i++ ) {
			$products[ 'SKU-' . $i ] = 1;
		}

		$this->client()->resolve( '42', $products );

		$this->assertSame( 'TOO_MANY_SKUS', $this->api_log->entries()[0]['result'] );
		$this->assertSame( Client::MAX_PRODUCTS + 1, $this->api_log->entries()[0]['lines'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_no_key_customer_sku_or_price_is_stored(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'SECRET-SKU', 8.75 ) ), true, 'jane@example.com' ) );

		$this->client()->resolve( 'jane@example.com', array( 'SECRET-SKU' => 1 ) );

		$stored = (string) json_encode( $this->transients[ ApiLog::TRANSIENT ][0] );
		$this->assertStringNotContainsString( self::API_KEY, $stored );
		$this->assertStringNotContainsString( 'jane', $stored );
		$this->assertStringNotContainsString( 'SECRET-SKU', $stored );
		$this->assertStringNotContainsString( '8.75', $stored );
		$this->assertSame(
			array( 'time', 'kind', 'status', 'duration_ms', 'lines', 'result', 'request_id' ),
			array_keys( $this->transients[ ApiLog::TRANSIENT ][0][0] )
		);
	}

	public function test_the_log_keeps_the_last_100_newest_first(): void {
		for ( $i = 1; $i <= 105; $i++ ) {
			$this->api_log->record( ApiLog::KIND_RESOLVE, 200, $i, 1, ApiLog::RESULT_OK, 'req_' . $i );
		}

		$entries = $this->api_log->entries();
		$this->assertCount( ApiLog::MAX_ENTRIES, $entries );
		$this->assertSame( 'req_105', $entries[0]['request_id'] );
		$this->assertSame( 'req_6', $entries[99]['request_id'] );
	}

	public function test_the_log_is_not_autoloaded(): void {
		$this->api_log->record( ApiLog::KIND_RESOLVE, 200, 10, 1, ApiLog::RESULT_OK );

		// A transient with an expiry is stored with autoload off.
		$this->assertGreaterThan( 0, $this->transients[ ApiLog::TRANSIENT ][1] );
	}

	public function test_odd_characters_are_dropped_from_codes(): void {
		$this->api_log->record( ApiLog::KIND_RESOLVE, 500, 10, 1, '<script>alert(1)</script>', "req\n1" );

		$this->assertSame( 'scriptalert1script', $this->api_log->entries()[0]['result'] );
		$this->assertSame( 'req1', $this->api_log->entries()[0]['request_id'] );
	}
}
