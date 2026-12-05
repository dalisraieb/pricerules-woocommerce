<?php
/**
 * "Export for PriceRules": admin-only, nonce-checked, read-only, counted before download.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\ExportScreen;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Export\CustomerExport;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\ProductExport;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\Support\ImportValidator;
use PriceRules\WooCommerce\Tests\TestCase;
use RuntimeException;

class ExportScreenTest extends TestCase {

	/**
	 * Products in the store.
	 *
	 * @var FakeProduct[]
	 */
	private array $catalog = array();

	/**
	 * Customers in the store.
	 *
	 * @var object[]
	 */
	private array $users = array();

	private bool $can = true;

	/**
	 * Files opened for download: [filename, contents].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $downloads = array();

	private int $finished = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $this->can && 'manage_woocommerce' === $cap );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( fn( $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) );
		Functions\when( 'absint' )->alias( fn( $n ) => abs( (int) $n ) );
		Functions\when( 'wp_die' )->alias(
			function ( $message = '', $title = '', $args = array() ) {
				throw new RuntimeException( 'wp_die ' . ( $args['response'] ?? 500 ) );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			function ( $data = null, $status = null ) {
				throw new RuntimeException( 'json_error ' . $status . ' ' . json_encode( $data ) );
			}
		);
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data = null ) {
				throw new RuntimeException( 'json_success ' . json_encode( $data ) );
			}
		);
		Functions\when( 'wc_get_products' )->alias( fn( array $args ) => array_slice( $this->catalog, ( $args['page'] - 1 ) * $args['limit'], $args['limit'] ) );
		Functions\when( 'get_users' )->alias( fn( array $args ) => array_slice( $this->users, ( $args['paged'] - 1 ) * $args['number'], $args['number'] ) );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url, $action ) => $url . '&_wpnonce=nonce-' . $action );
		Functions\when( 'wp_create_nonce' )->alias( fn( $action ) => 'nonce-' . $action );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'update_user_meta' )->never();
		$_GET  = array();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		$this->assertSame( array(), FakeProduct::$writes );
		parent::tearDown();
	}

	private function screen( float $seconds = ExportScreen::PREVIEW_SECONDS ): ExportScreen {
		$settings = new Settings();
		return new ExportScreen(
			$settings,
			new Exporter(),
			array( new ProductExport(), new CustomerExport( $settings, new CustomerResolver( $settings ) ) ),
			$seconds,
			function ( string $filename ) {
				$index                     = count( $this->downloads );
				$this->downloads[ $index ] = array( $filename, '' );
				return function ( string $chunk ) use ( $index ) {
					$this->downloads[ $index ][1] .= $chunk;
				};
			},
			function () {
				++$this->finished;
			}
		);
	}

	private function add_product( int $id, string $sku, string $regular = '10' ): void {
		$product                = new FakeProduct( $id, $sku, $regular );
		$product->regular_price = $regular;
		$this->catalog[]        = $product;
	}

	private function add_user( int $id ): void {
		$this->users[] = (object) array(
			'ID'           => $id,
			'display_name' => 'User ' . $id,
			'user_email'   => "u{$id}@private.test",
			'roles'        => array( 'customer' ),
		);
	}

	/**
	 * Run a handler that ends with an exception (wp_die / wp_send_json_*), return its message.
	 *
	 * @param callable $handler Handler.
	 */
	private static function ended( callable $handler ): string {
		try {
			$handler();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * Decoded data of a json_success / json_error message.
	 *
	 * @param string $message Message.
	 */
	private static function json( string $message ): array {
		return json_decode( substr( $message, strpos( $message, '{' ) ), true );
	}

	public function test_hooks(): void {
		Actions\expectAdded( 'woocommerce_settings_tabs_pricerules' )->once()->with( \Mockery::type( 'array' ), 15 );
		Actions\expectAdded( 'admin_post_' . ExportScreen::DOWNLOAD )->once();
		Actions\expectAdded( 'wp_ajax_' . ExportScreen::PREVIEW )->once();
		Actions\expectAdded( 'admin_post_nopriv_' . ExportScreen::DOWNLOAD )->never();
		Actions\expectAdded( 'wp_ajax_nopriv_' . ExportScreen::PREVIEW )->never();

		$this->screen()->register();
	}

	public function test_download_without_the_capability_is_refused_before_anything_is_read(): void {
		$this->can = false;
		$this->add_product( 1, 'A' );
		$_GET = array( 'file' => 'products' );
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'wc_get_products' )->never();

		$this->assertSame( 'wp_die 403', self::ended( array( $this->screen(), 'download' ) ) );
		$this->assertSame( array(), $this->downloads );
	}

	public function test_download_checks_the_nonce(): void {
		$_GET = array( 'file' => 'products' );
		Functions\expect( 'check_admin_referer' )->once()->with( ExportScreen::DOWNLOAD )->andReturnUsing(
			function () {
				throw new RuntimeException( 'bad nonce' );
			}
		);

		$this->assertSame( 'bad nonce', self::ended( array( $this->screen(), 'download' ) ) );
		$this->assertSame( array(), $this->downloads );
	}

	public function test_an_unknown_file_is_refused(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		$_GET = array( 'file' => '../../wp-config' );

		$this->assertSame( 'wp_die 400', self::ended( array( $this->screen(), 'download' ) ) );
		$this->assertSame( array(), $this->downloads );
	}

	public function test_products_csv_is_streamed_and_valid(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		$this->add_product( 1, 'A-1', '12.5' );
		$this->add_product( 2, 'a-1', '13' );
		$this->add_product( 3, '', '1' );
		$_GET = array( 'file' => 'products' );

		$this->screen()->download();

		$this->assertSame( 1, $this->finished );
		$this->assertSame( 'products.csv', $this->downloads[0][0] );
		$this->assertSame( "\xEF\xBB\xBFsku,name,base_price,category,group\r\nA-1,Product A-1,12.5,,\r\n", $this->downloads[0][1] );
		$this->assertSame( array(), ImportValidator::errors( 'products', $this->downloads[0][1] ) );
	}

	public function test_customers_csv_and_the_skipped_report_are_downloads_too(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		$this->add_user( 5 );
		$this->add_product( 1, '', '1' );

		$_GET = array( 'file' => 'customers' );
		$this->screen()->download();
		$_GET = array( 'file' => 'products-skipped' );
		$this->screen()->download();

		$this->assertSame( 'customers.csv', $this->downloads[0][0] );
		$this->assertSame( "\xEF\xBB\xBFcode,name,country,group\r\n5,User 5,,\r\n", $this->downloads[0][1] );
		$this->assertSame( 'products-skipped.csv', $this->downloads[1][0] );
		$this->assertStringContainsString( "1,,Product,No SKU\r\n", $this->downloads[1][1] );
	}

	public function test_preview_without_the_capability_is_refused(): void {
		$this->can = false;
		Functions\expect( 'check_ajax_referer' )->once()->with( ExportScreen::PREVIEW );
		Functions\expect( 'wc_get_products' )->never();
		$_POST = array(
			'kind' => 'products',
			'page' => '1',
		);

		$this->assertStringStartsWith( 'json_error 403', self::ended( array( $this->screen(), 'preview' ) ) );
	}

	public function test_preview_counts_what_will_be_exported_and_skipped(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$this->add_product( 1, 'A-1' );
		$this->add_product( 2, 'B-1' );
		$this->add_product( 3, 'b-1' );
		$this->add_product( 4, '' );
		$this->add_product( 5, 'C-1', '' );
		$_POST = array(
			'kind' => 'products',
			'page' => '1',
		);

		$data = self::json( self::ended( array( $this->screen(), 'preview' ) ) );

		$this->assertTrue( $data['done'] );
		$this->assertSame( 2, $data['exported'] );
		$this->assertSame( 3, $data['skipped'] );
		$this->assertSame( 'products.csv: 2 products will be exported, 3 skipped.', $data['lines'][0] );
		$this->assertContains( '– No SKU: 1', $data['lines'] );
		$this->assertContains( '– No regular price: 1', $data['lines'] );
		$this->assertSame( array(), $this->transients );
	}

	public function test_preview_of_a_large_store_runs_in_steps_and_keeps_no_skus_or_codes(): void {
		for ( $i = 1; $i <= 260; $i++ ) {
			$this->add_product( $i, 'SKU-' . $i );
		}
		$this->add_product( 261, 'sku-1' );
		$screen = $this->screen( 0.0 ); // One batch per request.

		$steps = array();
		$page  = 1;
		do {
			$result  = $screen->preview_step( 'products', $page );
			$steps[] = $result;
			if ( ! $result['done'] ) {
				$state = serialize( $this->transients['pricerules_wc_export_state_1_products'][0] );
				$this->assertStringNotContainsString( 'SKU-', $state );
				$this->assertStringNotContainsString( 'sku-', $state );
				$this->assertSame( HOUR_IN_SECONDS, $this->transients['pricerules_wc_export_state_1_products'][1] );
			}
			$page = $result['next'];
		} while ( ! $result['done'] );

		$this->assertCount( 4, $steps );
		$this->assertSame( array( 2, 3, 4, 0 ), array_column( $steps, 'next' ) );
		$this->assertSame( 260, end( $steps )['exported'] );
		$this->assertSame( 1, end( $steps )['skipped'] );
		$this->assertArrayNotHasKey( 'pricerules_wc_export_state_1_products', $this->transients );
		$this->assertStringContainsString( 'Free plan\'s 250', implode( ' ', end( $steps )['lines'] ) );
	}

	public function test_a_preview_step_out_of_order_is_refused(): void {
		$this->add_product( 1, 'A' );
		$this->assertNull( $this->screen()->preview_step( 'products', 3 ) );
		$this->assertNull( $this->screen()->preview_step( 'orders', 1 ) );
	}

	public function test_customer_preview_mentions_groups_and_the_plan(): void {
		$this->options[ Settings::EXPORT_GROUP_SOURCE ] = Settings::EXPORT_GROUP_ROLE;
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->add_user( $i );
		}

		$result = $this->screen()->preview_step( 'customers', 1 );
		$text   = implode( "\n", $result['lines'] );

		$this->assertStringContainsString( 'customers.csv: 30 customers will be exported, 0 skipped.', $text );
		$this->assertStringContainsString( 'Free plan\'s 25', $text );
		$this->assertStringContainsString( '1 group in the file', $text );
	}

	public function test_no_warning_when_prices_exclude_tax_and_currencies_match(): void {
		$this->assertSame( array(), $this->screen()->warnings() );
	}

	public function test_warns_when_prices_are_entered_with_tax(): void {
		$this->options['woocommerce_calc_taxes']         = 'yes';
		$this->options['woocommerce_prices_include_tax'] = 'yes';

		$warnings = $this->screen()->warnings();

		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'including tax', $warnings[0] );
		$this->assertStringContainsString( 'PriceRules does not handle tax', $warnings[0] );
	}

	public function test_warns_when_the_store_currency_differs_or_the_workspace_currency_is_unset(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		$this->assertStringContainsString( 'The store currency (USD) differs from the workspace currency (EUR)', implode( ' ', $this->screen()->warnings() ) );

		$this->options[ Settings::WORKSPACE_CURRENCY ] = '';
		$this->assertStringContainsString( 'workspace currency is not set', implode( ' ', $this->screen()->warnings() ) );
	}

	public function test_warns_that_the_file_will_contain_emails_when_email_is_the_code(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_EMAIL;

		$this->assertStringContainsString( 'customers.csv will contain your customers\' email addresses', implode( ' ', $this->screen()->warnings() ) );
	}

	public function test_the_box_is_admin_only(): void {
		$this->can = false;
		ob_start();
		$this->screen()->render();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_the_box_shows_the_plan_note_warnings_and_nonce_protected_downloads_after_the_check(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_EMAIL;
		ob_start();
		$this->screen()->render();
		$html = str_replace( '&amp;', '&', (string) ob_get_clean() );

		$this->assertStringContainsString( 'The Free plan allows 250 products and 25 customers. An import over your plan&#039;s limit is rejected whole', str_replace( "'", '&#039;', $html ) );
		$this->assertStringContainsString( 'email addresses', $html );
		$this->assertStringContainsString( 'data-nonce="nonce-' . ExportScreen::PREVIEW . '"', $html );
		$this->assertMatchesRegularExpression( '/id="pricerules-wc-export-downloads" hidden/', $html );
		foreach ( array_keys( ExportScreen::FILES ) as $file ) {
			$this->assertStringContainsString( 'file=' . $file . '&_wpnonce=nonce-' . ExportScreen::DOWNLOAD, $html );
		}
		$this->assertStringNotContainsString( '<script', $html, 'The script is enqueued, not printed inline.' );
		foreach ( array( '-check', '-result', '-downloads' ) as $suffix ) {
			$this->assertStringContainsString( 'id="' . ExportScreen::BOX . $suffix . '"', $html );
		}
		// The script shows results as text, never as HTML.
		$script = self::admin_js();
		$this->assertStringContainsString( 'p.textContent = t;', $script );
		$this->assertStringNotContainsString( 'innerHTML', $script );
	}

	private static function admin_js(): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/js/admin.js' );
	}

	public function test_the_script_config_names_the_elements_and_the_kinds_in_order(): void {
		$this->assertSame(
			array(
				'button'    => 'pricerules-wc-export-check',
				'result'    => 'pricerules-wc-export-result',
				'downloads' => 'pricerules-wc-export-downloads',
				'kinds'     => array( 'products', 'customers' ),
			),
			$this->screen()->script_config()
		);
	}

	public function test_skipped_rows_buttons_start_hidden_and_show_only_when_rows_were_skipped(): void {
		ob_start();
		$this->screen()->render();
		$html = (string) ob_get_clean();

		foreach ( array( 'products-skipped', 'customers-skipped' ) as $file ) {
			// display:none as well: WordPress's .button CSS overrides the hidden attribute.
			$this->assertMatchesRegularExpression( '/data-file="' . $file . '"\s+hidden style="display:none"/', $html );
		}
		foreach ( array( 'products', 'customers' ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/data-file="' . $file . '"\s+hidden/', $html );
		}
		// The check hides a file's skipped-rows button when nothing was skipped, and shows it otherwise.
		$script = self::admin_js();
		$this->assertStringContainsString( "d.querySelector( '[data-file=\"' + r.kind + '-skipped\"]' )", $script );
		$this->assertMatchesRegularExpression( "/s\.hidden = r\.skipped < 1;\s*s\.style\.display = r\.skipped < 1 \? 'none' : '';/", $script );
	}
}
