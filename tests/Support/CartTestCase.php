<?php
/**
 * Shared fixtures for cart and checkout tests.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Support;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Cart\CartPricing;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Http\PageCache;
use PriceRules\WooCommerce\Logger;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Pricing\PriceProvider;
use PriceRules\WooCommerce\Pricing\SalePriceGuard;
use PriceRules\WooCommerce\Safety\ConflictDetector;
use PriceRules\WooCommerce\Safety\CurrencyGuard;
use PriceRules\WooCommerce\Safety\Gate;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

abstract class CartTestCase extends TestCase {

	/**
	 * Products by ID.
	 *
	 * @var array<int, FakeProduct>
	 */
	protected array $products = array();

	/**
	 * The WooCommerce session.
	 *
	 * @var object
	 */
	protected object $session;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();

		$this->products = array(
			10 => new FakeProduct( 10, 'BOLT-10', '10' ),
			11 => new FakeProduct( 11, 'NUT-5', '3' ),
			12 => new FakeProduct( 12, '', '7' ),
		);

		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $text ) => strip_tags( (string) $text ) );
		Functions\when( 'wc_price' )->alias( fn( $price ) => '<span>€' . number_format( (float) $price, 2 ) . '</span>' );

		$this->session = new class() {
			public array $data = array();

			public function get( $key, $default = null ) {
				return $this->data[ $key ] ?? $default;
			}

			public function set( $key, $value ): void {
				$this->data[ $key ] = $value;
			}
		};
		$wc          = new \stdClass();
		$wc->session = $this->session;
		Functions\when( 'WC' )->justReturn( $wc );

		$this->login( 42 );

		foreach ( array( 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'wp_update_post', 'wp_insert_post', 'update_option', 'add_option', 'update_user_meta', 'wc_update_product_stock' ) as $write ) {
			Functions\expect( $write )->never();
		}
	}

	protected function tearDown(): void {
		$this->assertSame( array(), FakeProduct::$writes, 'A product setter or save() was called.' );
		parent::tearDown();
	}

	protected function login( int $user_id, bool $admin = false ): void {
		Functions\when( 'is_user_logged_in' )->justReturn( $user_id > 0 );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'current_user_can' )->justReturn( $admin );
	}

	protected function cart_pricing( ?PageCache $page_cache = null ): CartPricing {
		$settings = new Settings();
		$detector = new ConflictDetector();
		$gate     = new Gate( $settings, $detector, new CurrencyGuard( $settings, $detector ), new CustomerResolver( $settings ) );
		$logger   = new Logger();
		$provider = new PriceProvider( new Client( self::API_KEY, $logger, 'https://api.test/v1' ), new PriceCache( 'scope', 300 ) );
		return new CartPricing( $gate, $provider, new SalePriceGuard( $logger ), $settings, null, $page_cache );
	}

	/**
	 * A cart: key => [product ID, quantity]. Each line gets its own product object, like WooCommerce.
	 *
	 * @param array<string, array{0: int, 1: int}> $lines Lines.
	 */
	protected function cart( array $lines ): object {
		$items = array();
		foreach ( $lines as $key => $line ) {
			$source        = $this->products[ $line[0] ];
			$product       = clone $source;
			$items[ $key ] = array(
				'key'      => $key,
				'data'     => $product,
				'quantity' => $line[1],
			);
		}
		return new class( $items ) {
			public function __construct( private array $items ) {}

			public function get_cart(): array {
				return $this->items;
			}
		};
	}

	/**
	 * The products sent in a request.
	 *
	 * @param int $index Request index.
	 * @return array<int, array{sku: string, quantity: int}>
	 */
	protected function sent_products( int $index = 0 ): array {
		return json_decode( $this->requests[ $index ][1]['body'], true )['products'];
	}

	/**
	 * A resolved item at a quantity.
	 */
	protected static function qitem( string $sku, ?float $final, int $quantity, string $reason = 'MOST_SPECIFIC_RULE' ): array {
		$item             = self::item( $sku, $final, $reason );
		$item['quantity'] = $quantity;
		return $item;
	}
}
