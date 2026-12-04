<?php
/**
 * Counts of customers without a customer code, or with one PriceRules doesn't know.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Diagnostics;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class CustomerStatsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'wp_hash' )->alias( fn( $data ) => hash_hmac( 'md5', (string) $data, 'test-salt' ) );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	private function gate( CustomerStats $stats ): Gate {
		$settings = new Settings();
		$detector = new ConflictDetector();
		return new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ), $stats );
	}

	public function test_logged_in_customers_without_a_customer_code_are_counted_once_each(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		Functions\when( 'get_user_meta' )->justReturn( '' );
		$stats = new CustomerStats();

		foreach ( array( 7, 7, 8, 7 ) as $user_id ) {
			Functions\when( 'get_current_user_id' )->justReturn( $user_id );
			$this->assertSame( '', $this->gate( new CustomerStats() )->customer_for_current_user() );
		}

		$this->assertSame( 2, $stats->counts()['no_mapping'] );
		$this->assertSame( 0, $stats->counts()['not_found'] );
		$this->assertEqualsWithDelta( time(), $stats->counts()['since'], 5 );
	}

	public function test_mapped_customers_and_guests_are_not_counted(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		$stats = new CustomerStats();
		$this->assertSame( '9', $this->gate( $stats )->customer_for_current_user() );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->assertSame( '', $this->gate( $stats )->customer_for_current_user() );

		$this->assertSame( 0, $stats->counts()['no_mapping'] );
	}

	public function test_customer_codes_unknown_to_pricerules_are_counted(): void {
		$stats  = new CustomerStats();
		$client = new Client( self::API_KEY, new Logger(), 'https://api.test/v1', null, $stats );

		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'A', 10.0, 'NO_RULE' ) ), false, 'jane@example.com' ) );
		$client->resolve( 'jane@example.com', array( 'A' => 1 ) );
		$this->responses[] = self::http( 200, self::resolve_body( array( self::item( 'A', 8.0 ) ), true, 'known' ) );
		$client->resolve( 'known', array( 'A' => 1 ) );

		$this->assertSame( 1, $stats->counts()['not_found'] );
	}

	public function test_only_hashes_are_stored(): void {
		$stats = new CustomerStats();
		$stats->not_found( 'jane@example.com' );
		$stats->no_mapping( 1234 );

		$stored = (string) json_encode( $this->transients[ CustomerStats::TRANSIENT ][0] );
		$this->assertStringNotContainsString( 'jane', $stored );
		$this->assertStringNotContainsString( '1234', $stored );
	}

	public function test_a_customer_already_counted_causes_no_write(): void {
		( new CustomerStats() )->no_mapping( 5 );
		$this->transients[ CustomerStats::TRANSIENT ][1] = -1; // Marker: rewritten if set_transient runs again.

		( new CustomerStats() )->no_mapping( 5 );

		$this->assertSame( -1, $this->transients[ CustomerStats::TRANSIENT ][1] );
	}

	public function test_counting_stops_at_the_cap(): void {
		$stored = array(
			CustomerStats::NO_MAPPING => array_fill_keys( array_map( fn( $i ) => 'h' . $i, range( 1, CustomerStats::MAX_TRACKED ) ), 1 ),
			CustomerStats::NOT_FOUND  => array(),
			'since'                   => 1,
		);
		$this->transients[ CustomerStats::TRANSIENT ] = array( $stored, 60 );

		( new CustomerStats() )->no_mapping( 99 );

		$this->assertSame( CustomerStats::MAX_TRACKED, ( new CustomerStats() )->counts()['no_mapping'] );
	}
}
