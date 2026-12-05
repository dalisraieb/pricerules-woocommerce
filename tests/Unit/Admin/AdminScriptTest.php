<?php
/**
 * The settings tab's script is a file, enqueued on that tab only.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\AdminScript;
use PriceRules\WooCommerce\Admin\ExportScreen;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Export\CustomerExport;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\ProductExport;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Settings\SettingsPage;
use PriceRules\WooCommerce\Tests\TestCase;

class AdminScriptTest extends TestCase {

	private const PLUGIN_FILE = '/var/www/wp-content/plugins/pricerules-for-woocommerce/pricerules-for-woocommerce.php';

	private bool $can = true;

	/**
	 * wp_enqueue_script() calls.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $enqueued = array();

	/**
	 * wp_add_inline_script() calls.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $inline = array();

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $this->can && 'manage_woocommerce' === $cap );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'wp_json_encode' )->alias( fn( $data ) => json_encode( $data ) );
		Functions\when( 'plugins_url' )->alias( fn( $path, $file ) => 'https://shop.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/' . $path );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( ...$args ) {
				$this->enqueued[] = $args;
			}
		);
		Functions\when( 'wp_add_inline_script' )->alias(
			function ( ...$args ) {
				$this->inline[] = $args;
				return true;
			}
		);
		$_GET = array( 'page' => 'wc-settings' );
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	private function script(): AdminScript {
		$settings = new Settings();
		$export   = new ExportScreen(
			$settings,
			new Exporter(),
			array( new ProductExport(), new CustomerExport( $settings, new CustomerResolver( $settings ) ) )
		);
		return new AdminScript( self::PLUGIN_FILE, $export );
	}

	public function test_hooks(): void {
		Actions\expectAdded( 'admin_enqueue_scripts' )->once();

		$this->script()->register();
	}

	public function test_the_file_is_enqueued_on_the_pricerules_tab_in_the_footer_with_its_settings_before_it(): void {
		$_GET['tab'] = SettingsPage::TAB;

		$this->script()->enqueue( AdminScript::SETTINGS_HOOK );

		$this->assertSame(
			array(
				array(
					'pricerules-wc-admin',
					'https://shop.test/wp-content/plugins/pricerules-for-woocommerce/assets/js/admin.js',
					array(),
					PRICERULES_WC_VERSION,
					true,
				),
			),
			$this->enqueued
		);
		$this->assertCount( 1, $this->inline );
		$this->assertSame( 'pricerules-wc-admin', $this->inline[0][0] );
		$this->assertSame( 'before', $this->inline[0][2] );
		$this->assertSame(
			'window.pricerulesWcAdmin = ' . json_encode(
				array(
					'testConnection' => SettingsPage::script_config(),
					'exportCheck'    => array(
						'button'    => 'pricerules-wc-export-check',
						'result'    => 'pricerules-wc-export-result',
						'downloads' => 'pricerules-wc-export-downloads',
						'kinds'     => array( 'products', 'customers' ),
					),
				)
			) . ';',
			$this->inline[0][1]
		);
	}

	/**
	 * Screens where the script must not load.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function other_screens(): array {
		return array(
			'another settings tab'      => array( AdminScript::SETTINGS_HOOK, 'products' ),
			'the general settings tab'  => array( AdminScript::SETTINGS_HOOK, null ),
			'another admin screen'      => array( 'edit.php', SettingsPage::TAB ),
			'the WooCommerce dashboard' => array( 'toplevel_page_woocommerce', null ),
		);
	}

	/**
	 * @dataProvider other_screens
	 */
	public function test_nothing_is_enqueued_elsewhere( string $hook_suffix, ?string $tab ): void {
		if ( null !== $tab ) {
			$_GET['tab'] = $tab;
		}

		$this->script()->enqueue( $hook_suffix );

		$this->assertSame( array(), $this->enqueued );
		$this->assertSame( array(), $this->inline );
	}

	public function test_nothing_is_enqueued_for_users_who_cannot_manage_woocommerce(): void {
		$_GET['tab'] = SettingsPage::TAB;
		$this->can   = false;

		$this->script()->enqueue( AdminScript::SETTINGS_HOOK );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_the_file_exists_and_no_php_prints_an_inline_script(): void {
		$root = dirname( __DIR__, 3 );

		$this->assertFileExists( $root . '/' . AdminScript::FILE );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$source = (string) file_get_contents( (string) $file );
			$this->assertStringNotContainsString( 'wp_print_inline_script_tag', $source, (string) $file );
			$this->assertStringNotContainsString( '<script', $source, (string) $file );
		}
	}

	public function test_the_script_reads_the_settings_it_is_given(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . AdminScript::FILE );

		$this->assertStringContainsString( 'window.' . AdminScript::CONFIG_VAR, $script );
		$this->assertStringContainsString( 'testConnection( config.testConnection );', $script );
		$this->assertStringContainsString( 'exportCheck( config.exportCheck );', $script );
	}
}
