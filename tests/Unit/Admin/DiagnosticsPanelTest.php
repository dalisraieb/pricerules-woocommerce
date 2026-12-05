<?php
/**
 * The diagnostics panel under the settings.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\DiagnosticsPanel;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Tests\TestCase;

class DiagnosticsPanelTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_hash' )->alias( fn( $data ) => md5( (string) $data ) );
		Functions\when( 'wp_date' )->alias( fn( $format, $timestamp ) => gmdate( 'Y-m-d H:i', $timestamp ) );
		Functions\when( '_n' )->alias( fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
	}

	private function render(): string {
		ob_start();
		( new DiagnosticsPanel( new ApiLog(), new CustomerStats() ) )->render();
		return (string) ob_get_clean();
	}

	public function test_it_renders_after_the_settings_fields(): void {
		Actions\expectAdded( 'woocommerce_settings_tabs_pricerules' )->once()->with( \Mockery::type( 'array' ), 20 );

		( new DiagnosticsPanel( new ApiLog(), new CustomerStats() ) )->register();
	}

	public function test_an_empty_log(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'No API calls yet.', $html );
		$this->assertStringContainsString( '0 logged-in customers had no customer code', $html );
		$this->assertStringContainsString( '0 customer codes were not found in PriceRules', $html );
	}

	public function test_calls_and_counts_are_listed(): void {
		$log = new ApiLog();
		$log->record( ApiLog::KIND_RESOLVE, 200, 140, 3, ApiLog::RESULT_OK, 'req_ok' );
		$log->record( ApiLog::KIND_RESOLVE, 0, 2500, 12, 'timeout' );
		$log->record( ApiLog::KIND_TEST, 401, 90, 1, 'UNAUTHORIZED', 'req_401' );
		$stats = new CustomerStats();
		$stats->no_mapping( 3 );
		$stats->not_found( 'jane@example.com' );
		$stats->not_found( 'ACME' );

		$html = $this->render();

		$this->assertStringContainsString( '<td>Connection test</td><td>401</td><td>90 ms</td><td>1</td><td>UNAUTHORIZED</td><td>req_401</td>', $html );
		$this->assertStringContainsString( '<td>Prices</td><td>no response</td><td>2500 ms</td><td>12</td><td>timeout</td>', $html );
		$this->assertStringContainsString( '<td>Prices</td><td>200</td><td>140 ms</td><td>3</td><td>OK</td><td>req_ok</td>', $html );
		$this->assertStringContainsString( '1 logged-in customer had no customer code', $html );
		$this->assertStringContainsString( '2 customer codes were not found', $html );
		$this->assertStringNotContainsString( 'jane', $html );
		$this->assertStringNotContainsString( 'ACME', $html );
		$this->assertStringNotContainsString( self::API_KEY, $html );
	}

	public function test_listing_calls_are_labelled_listing_prices(): void {
		( new ApiLog() )->record( ApiLog::KIND_LISTING, 200, 210, 16, ApiLog::RESULT_OK, 'req_list' );

		$this->assertStringContainsString( '<td>Listing prices</td><td>200</td><td>210 ms</td><td>16</td><td>OK</td><td>req_list</td>', $this->render() );
	}

	public function test_nothing_for_users_without_access(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame( '', $this->render() );
	}
}
