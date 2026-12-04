<?php
/**
 * Base test case.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use PriceRules\WooCommerce\Settings\Settings;

/**
 * Brain Monkey plus in-memory options, transients and HTTP.
 */
abstract class TestCase extends PHPUnitTestCase {

	/** A made-up key in the real format (pf_live_ + 48 hex). Not a credential. */
	public const API_KEY ='pf_live_1a2b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f9f0e';

	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	protected array $options = array();

	/**
	 * Transients: name => [value, ttl].
	 *
	 * @var array<string, array{0: mixed, 1: int}>
	 */
	protected array $transients = array();

	/**
	 * Requests sent with wp_remote_post: [url, args].
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	protected array $requests = array();

	/**
	 * The next wp_remote_post answers (FIFO). A callable receives (url, args).
	 *
	 * @var array<int, mixed>
	 */
	protected array $responses = array();

	/**
	 * Log lines: [level, message].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	protected array $log = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( false );

		Functions\when( 'get_transient' )->alias( fn( $name ) => isset( $this->transients[ $name ] ) ? $this->transients[ $name ][0] : false );
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $ttl = 0 ) {
				$this->transients[ $name ] = array( $value, (int) $ttl );
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);

		Functions\when( 'wp_json_encode' )->alias( fn( $data ) => json_encode( $data ) );
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof \WP_Error );

		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				$this->requests[] = array( $url, $args );
				$next             = array_shift( $this->responses );
				if ( null === $next ) {
					throw new \LogicException( 'Unexpected HTTP request' );
				}
				return is_callable( $next ) ? $next( $url, $args ) : $next;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $r ) => is_array( $r ) ? ( $r['response']['code'] ?? '' ) : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => is_array( $r ) ? ( $r['body'] ?? '' ) : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			fn( $r, $name ) => is_array( $r ) ? ( array_change_key_case( $r['headers'] ?? array() )[ strtolower( $name ) ] ?? '' ) : ''
		);

		$logger = new class( $this ) {
			public function __construct( private TestCase $test ) {}

			public function log( $level, $message, $context = array() ) {
				$this->test->record_log( $level, $message );
			}
		};
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		// The export empties the in-memory object cache between batches; no cache here.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'wp_cache_flush_runtime' )->justReturn( true );

		Support\FakeProduct::$writes = array();
	}

	protected function tearDown(): void {
		// Hook and function expectations (expectAdded, expect()->once()) are assertions too.
		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Called by the fake WooCommerce logger.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 */
	public function record_log( string $level, string $message ): void {
		$this->log[] = array( $level, $message );
	}

	/**
	 * Settings that let prices apply: enabled, key set, test mode off, EUR everywhere.
	 *
	 * @param array<string, mixed> $overrides Option overrides.
	 */
	protected function configure( array $overrides = array() ): void {
		$this->options = array_merge(
			array(
				Settings::ENABLED            => 'yes',
				Settings::API_KEY            => self::API_KEY,
				Settings::TEST_MODE          => 'no',
				Settings::WORKSPACE_CURRENCY => 'EUR',
				'woocommerce_currency'       => 'EUR',
				'active_plugins'             => array( 'woocommerce/woocommerce.php' ),
			),
			$overrides
		);
	}

	/**
	 * A JSON HTTP response.
	 *
	 * @param int                   $status  Status.
	 * @param mixed                 $body    Body (array = JSON-encoded, string = raw).
	 * @param array<string, string> $headers Headers.
	 */
	protected static function http( int $status, $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
			'headers'  => $headers,
		);
	}

	/**
	 * A 200 resolve body.
	 *
	 * @param array<int, array<string, mixed>> $items    Items.
	 * @param bool                             $found    Whether the customer is known.
	 * @param string                           $customer Customer id.
	 */
	protected static function resolve_body( array $items, bool $found = true, string $customer = '42' ): array {
		return array(
			'mode'    => 'business',
			'success' => true,
			'data'    => array(
				'customer' => array(
					'id'    => $customer,
					'found' => $found,
					'group' => null,
				),
				'warnings' => $found ? array() : array( array( 'code' => 'CUSTOMER_NOT_FOUND' ) ),
				'items'    => $items,
			),
			'meta'    => array( 'request_id' => 'req_test' ),
		);
	}

	/**
	 * One resolved item.
	 *
	 * @param string     $sku    SKU.
	 * @param float|null $final  final_price.
	 * @param string     $reason match_reason.
	 */
	protected static function item( string $sku, ?float $final, string $reason = 'MOST_SPECIFIC_RULE' ): array {
		$has_rule = ! in_array( $reason, array( 'NO_RULE', 'RULE_EXCEEDS_BASE_PRICE', 'PRODUCT_NOT_FOUND' ), true );
		return array(
			'sku'          => $sku,
			'base_price'   => 'PRODUCT_NOT_FOUND' === $reason ? null : 10,
			'quantity'     => 1,
			'final_price'  => $final,
			'applied_rule' => $has_rule ? array(
				'id'   => 'rule-1',
				'name' => 'Contract',
				'type' => 'fixed',
			) : null,
			'match_reason' => $reason,
		);
	}
}
