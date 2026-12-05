<?php
/**
 * Settings link on the Plugins page and the WooCommerce submenu entry.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\Menu;
use PriceRules\WooCommerce\Tests\TestCase;

class MenuTest extends TestCase {

	private const BASENAME = 'pricerules-for-woocommerce/pricerules-for-woocommerce.php';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_GET = array();
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	public function test_hooks(): void {
		Filters\expectAdded( 'plugin_action_links_' . self::BASENAME )->once();
		Actions\expectAdded( 'admin_menu' )->once();
		Filters\expectAdded( 'submenu_file' )->once();

		( new Menu( self::BASENAME ) )->register();
	}

	public function test_a_settings_link_comes_first_under_the_plugin_name(): void {
		$links = ( new Menu( self::BASENAME ) )->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );

		$this->assertSame( array( 'settings', 'deactivate' ), array_keys( $links ) );
		$this->assertSame( '<a href="https://shop.test/wp-admin/admin.php?page=wc-settings&tab=pricerules">Settings</a>', $links['settings'] );
	}

	public function test_no_settings_link_for_users_who_cannot_open_it(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame( array( 'deactivate' => 'x' ), ( new Menu( self::BASENAME ) )->action_links( array( 'deactivate' => 'x' ) ) );
	}

	public function test_the_submenu_entry_opens_the_settings_tab_under_woocommerce(): void {
		Functions\expect( 'add_submenu_page' )
			->once()
			->with( 'woocommerce', 'PriceRules', 'PriceRules', 'manage_woocommerce', 'admin.php?page=wc-settings&tab=pricerules' );
		Functions\expect( 'add_menu_page' )->never();

		( new Menu( self::BASENAME ) )->add_submenu();
	}

	public function test_the_entry_is_highlighted_on_the_tab_only(): void {
		$menu = new Menu( self::BASENAME );
		$this->assertSame( 'wc-settings', $menu->highlight( 'wc-settings', 'woocommerce' ) );

		$_GET = array(
			'page' => 'wc-settings',
			'tab'  => 'pricerules',
		);
		Functions\when( 'sanitize_key' )->alias( fn( $key ) => strtolower( (string) $key ) );
		Functions\when( 'wp_unslash' )->returnArg();

		$this->assertSame( Menu::SUBMENU_SLUG, $menu->highlight( 'wc-settings', 'woocommerce' ) );
	}
}
