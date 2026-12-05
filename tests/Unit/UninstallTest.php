<?php
/**
 * Deleting the plugin removes its own options, transients and logs, and nothing else.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Diagnostics\ApiLog;
use PriceRules\WooCommerce\Diagnostics\BasePriceMonitor;
use PriceRules\WooCommerce\Diagnostics\CustomerStats;
use PriceRules\WooCommerce\Pricing\PriceCache;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\FakeWpdb;
use PriceRules\WooCommerce\Tests\TestCase;

class UninstallTest extends TestCase {

	private FakeWpdb $wpdb;

	private string $uploads;

	/**
	 * WP_PLUGIN_DIR: a constant, so one folder for the whole run, emptied after each test.
	 */
	private static string $plugins_dir = '';

	/**
	 * Files deleted through wp_delete_file().
	 *
	 * @var string[]
	 */
	private array $deleted_files = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'pricerules-for-woocommerce/pricerules-for-woocommerce.php' );
		}
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/pricerules-uninstall-plugins-' . bin2hex( random_bytes( 4 ) ) );
		}
		self::$plugins_dir = WP_PLUGIN_DIR;
		// The copy being deleted is still on disk while uninstall.php runs.
		$this->install_copy( 'pricerules-for-woocommerce/pricerules-for-woocommerce.php' );
		$this->configure();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->uploads = sys_get_temp_dir() . '/pricerules-uninstall-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->uploads . '/wc-logs', 0777, true );

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'trailingslashit' )->alias( fn( $path ) => rtrim( $path, '/\\' ) . '/' );
		Functions\when( 'wp_upload_dir' )->alias( fn() => array( 'basedir' => $this->uploads ) );
		Functions\when( 'wp_delete_file' )->alias(
			function ( $file ) {
				$this->deleted_files[] = basename( $file );
				unlink( $file );
			}
		);
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->uploads . '/wc-logs/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->uploads . '/wc-logs' );
		rmdir( $this->uploads );
		foreach ( (array) glob( self::$plugins_dir . '/*/*' ) as $file ) {
			unlink( $file );
		}
		foreach ( (array) glob( self::$plugins_dir . '/*' ) as $dir ) {
			rmdir( $dir );
		}
		rmdir( self::$plugins_dir );
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Puts a plugin main file under WP_PLUGIN_DIR.
	 *
	 * @param string $basename Folder and file, as WordPress names plugins.
	 */
	private function install_copy( string $basename ): void {
		$path = self::$plugins_dir . '/' . $basename;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		file_put_contents( $path, '<?php' );
	}

	private function uninstall(): void {
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Option rows a store with the plugin has, plus rows that belong to others.
	 *
	 * @return array<string, mixed>
	 */
	private static function option_rows(): array {
		return array(
			// The plugin's own.
			Settings::ENABLED                                           => 'yes',
			Settings::API_KEY                                           => self::API_KEY,
			Settings::LISTING_LIMIT                                     => '48',
			Settings::EXPORT_ROLES                                      => array( 'wholesale' ),
			'_transient_' . PriceCache::PREFIX . 'abc'                  => array( 'final_price' => '8' ),
			'_transient_timeout_' . PriceCache::PREFIX . 'abc'          => time() + 300,
			'_transient_' . ApiLog::TRANSIENT                           => array(),
			'_transient_timeout_' . ApiLog::TRANSIENT                   => time() + 300,
			'_transient_' . CustomerStats::TRANSIENT                    => array(),
			'_transient_' . BasePriceMonitor::TRANSIENT                 => array(),
			'_transient_pricerules_wc_export_state_1_products'          => array(),
			// Others': must stay.
			'woocommerce_currency'                                      => 'EUR',
			'pricerulesXwcXlookalike'                                   => 'kept: "_" must not match any character',
			'my_pricerules_wc_setting'                                  => 'kept: another prefix',
			'_transient_wc_count_comments'                              => 'kept',
			'_transient_timeout_wc_count_comments'                      => 'kept',
			'_site_transient_pricerules_wc_x'                           => 'kept: never written by the plugin',
		);
	}

	private static function kept( array $rows ): array {
		return array_values(
			array_filter(
				array_keys( $rows ),
				static fn( $name ) => in_array( $name, array( 'woocommerce_currency', 'pricerulesXwcXlookalike', 'my_pricerules_wc_setting', '_transient_wc_count_comments', '_transient_timeout_wc_count_comments', '_site_transient_pricerules_wc_x' ), true )
			)
		);
	}

	public function test_options_and_transients_in_the_options_table_are_removed_and_nothing_else(): void {
		$this->wpdb->option_rows['wp_options'] = self::option_rows();

		$this->uninstall();

		$this->assertSame( self::kept( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_options'] ) );
	}

	public function test_transients_held_in_an_object_cache_are_deleted_by_name(): void {
		$backoff          = Client::BACKOFF_TRANSIENT . ApiKey::fingerprint( self::API_KEY );
		$this->transients = array(
			ApiLog::TRANSIENT              => array( array(), 300 ),
			CustomerStats::TRANSIENT       => array( array(), 300 ),
			BasePriceMonitor::TRANSIENT    => array( array(), 300 ),
			Client::AUTH_ERROR_TRANSIENT   => array( time(), 300 ),
			$backoff                       => array( time() + 60, 60 ),
			'wc_some_other_plugin'         => array( 'kept', 300 ),
		);

		$this->uninstall();

		$this->assertSame( array( 'wc_some_other_plugin' ), array_keys( $this->transients ) );
	}

	public function test_woocommerce_log_rows_with_the_pricerules_source_are_removed(): void {
		$this->wpdb->tables['wp_woocommerce_log'] = array(
			array(
				'log_id' => 1,
				'source' => 'pricerules',
			),
			array(
				'log_id' => 2,
				'source' => 'pricerules-other',
			),
			array(
				'log_id' => 3,
				'source' => 'woocommerce',
			),
			array(
				'log_id' => 4,
				'source' => 'pricerules',
			),
		);

		$this->uninstall();

		$this->assertSame( array( 2, 3 ), array_column( $this->wpdb->tables['wp_woocommerce_log'], 'log_id' ) );
	}

	public function test_woocommerce_log_files_with_the_pricerules_source_are_removed(): void {
		$files = array(
			'pricerules-2026-12-05-0123456789abcdef.log'       => true,
			'pricerules-2026-12-04-0123456789abcdef.1.log'     => true,
			'pricerules-other-2026-12-05-0123456789abcdef.log' => false,
			'woocommerce-2026-12-05-0123456789abcdef.log'      => false,
			'pricerules-notes.log'                             => false,
			'index.html'                                       => false,
		);
		foreach ( array_keys( $files ) as $name ) {
			file_put_contents( $this->uploads . '/wc-logs/' . $name, 'x' );
		}

		$this->uninstall();

		$left = array_map( 'basename', (array) glob( $this->uploads . '/wc-logs/*' ) );
		sort( $left );
		$expected = array_keys( array_filter( $files, static fn( $removed ) => ! $removed ) );
		sort( $expected );
		$this->assertSame( $expected, $left );
	}

	public function test_no_log_table_or_folder_is_fine(): void {
		$this->wpdb->option_rows['wp_options'] = self::option_rows();
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => $this->uploads . '/missing' ) );

		$this->uninstall();

		$this->assertSame( array(), $this->deleted_files );
		$this->assertSame( self::kept( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_options'] ) );
	}

	public function test_every_site_of_a_network_is_cleaned(): void {
		$this->wpdb->option_rows['wp_options']   = self::option_rows();
		$this->wpdb->option_rows['wp_2_options'] = self::option_rows();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( array( 1, 2 ) );
		Functions\when( 'switch_to_blog' )->alias( fn( $id ) => $this->wpdb->use_site( (int) $id ) );
		Functions\when( 'restore_current_blog' )->alias( fn() => $this->wpdb->use_site( 1 ) );

		$this->uninstall();

		$this->assertSame( self::kept( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_options'] ) );
		$this->assertSame( self::kept( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_2_options'] ) );
	}

	public function test_other_plugins_in_the_plugins_folder_do_not_stop_the_cleanup(): void {
		$this->wpdb->option_rows['wp_options'] = self::option_rows();
		$this->install_copy( 'woocommerce/woocommerce.php' );
		$this->install_copy( 'pricerules-woocommerce-helper/helper.php' );

		$this->uninstall();

		$this->assertSame( self::kept( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_options'] ) );
	}

	/**
	 * Copies of the plugin that share its settings.
	 *
	 * @return array<string, array{string}>
	 */
	public static function other_copies(): array {
		return array(
			'0.1.0 folder'           => array( 'pricerules-woocommerce/pricerules-woocommerce.php' ),
			'GitHub download folder' => array( 'pricerules-woocommerce-main/pricerules-woocommerce.php' ),
			'second new-slug copy'   => array( 'pricerules-for-woocommerce-2/pricerules-for-woocommerce.php' ),
		);
	}

	/**
	 * @dataProvider other_copies
	 */
	public function test_nothing_is_removed_while_another_copy_is_installed( string $other_copy ): void {
		$this->install_copy( $other_copy );
		$this->wpdb->option_rows['wp_options']    = self::option_rows();
		$this->wpdb->tables['wp_woocommerce_log'] = array(
			array(
				'log_id' => 1,
				'source' => 'pricerules',
			),
		);
		$this->transients = array( ApiLog::TRANSIENT => array( array(), 300 ) );
		file_put_contents( $this->uploads . '/wc-logs/pricerules-2026-12-05-0123456789abcdef.log', 'x' );

		$this->uninstall();

		$this->assertSame( array_keys( self::option_rows() ), array_keys( $this->wpdb->option_rows['wp_options'] ) );
		$this->assertSame( array( 1 ), array_column( $this->wpdb->tables['wp_woocommerce_log'], 'log_id' ) );
		$this->assertSame( array( ApiLog::TRANSIENT ), array_keys( $this->transients ) );
		$this->assertSame( array(), $this->deleted_files );
	}

	public function test_it_does_nothing_outside_an_uninstall(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );

		$this->assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' ) || exit;", $source );
	}
}
