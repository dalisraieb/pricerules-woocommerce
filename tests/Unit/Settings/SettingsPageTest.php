<?php
/**
 * Settings page: the API key is never printed in full.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Api\Client;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Settings\SettingsPage;
use PriceRules\WooCommerce\Tests\TestCase;

class SettingsPageTest extends TestCase {

	private SettingsPage $page;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		$this->page = new SettingsPage( new Settings() );
		Functions\when( 'get_woocommerce_currencies' )->justReturn(
			array(
				'EUR' => 'Euro',
				'USD' => 'US dollar',
			)
		);
		// No roles besides Customer (a test below adds some).
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public function get_names(): array {
					return array( 'customer' => 'Customer' );
				}
			}
		);
		Functions\when( 'translate_user_role' )->returnArg();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function render_key_field(): string {
		ob_start();
		$this->page->render_api_key_field(
			array(
				'id'    => Settings::API_KEY,
				'title' => 'API key',
			)
		);
		return (string) ob_get_clean();
	}

	public function test_the_key_field_never_prints_the_full_key(): void {
		$html = $this->render_key_field();

		$this->assertStringNotContainsString( self::API_KEY, $html );
		$this->assertStringNotContainsString( substr( self::API_KEY, 8, 20 ), $html );
		$this->assertStringContainsString( 'pf_live_1a2b••••9f0e', $html );
		$this->assertMatchesRegularExpression( '/type="password"/', $html );
		$this->assertMatchesRegularExpression( '/value=""/', $html );
	}

	private function render_tab(): string {
		Functions\when( 'woocommerce_admin_fields' )->alias(
			function () {
				echo '<table class="form-table"></table>';
			}
		);
		ob_start();
		$this->page->render();
		return (string) ob_get_clean();
	}

	public function test_the_tab_starts_with_a_notice_while_test_mode_is_on(): void {
		$this->options[ Settings::TEST_MODE ] = 'yes';

		$html = $this->render_tab();

		$this->assertStringStartsWith( '<div class="notice notice-info inline pricerules-test-mode">', $html );
		$this->assertStringContainsString( 'Test mode is on: only administrators see PriceRules prices. Customers see normal prices until you turn it off.', $html );
	}

	public function test_test_mode_is_on_until_it_is_saved_off(): void {
		unset( $this->options[ Settings::TEST_MODE ] );

		$this->assertStringContainsString( 'Test mode is on', $this->render_tab() );
	}

	public function test_no_test_mode_notice_once_it_is_off(): void {
		$this->options[ Settings::TEST_MODE ] = 'no';

		$html = $this->render_tab();

		$this->assertStringNotContainsString( 'Test mode is on', $html );
		$this->assertStringContainsString( 'form-table', $html );
	}

	public function test_the_field_definitions_do_not_carry_the_key(): void {
		$this->assertStringNotContainsString( self::API_KEY, (string) json_encode( $this->page->fields() ) );
	}

	public function test_an_empty_submission_keeps_the_stored_key(): void {
		// null tells WooCommerce not to update the option.
		$this->assertNull( $this->page->sanitize_api_key( '', array(), '' ) );
		$this->assertNull( $this->page->sanitize_api_key( '', array(), '   ' ) );
	}

	public function test_a_new_key_is_saved_and_the_old_401_forgotten(): void {
		$this->transients[ Client::AUTH_ERROR_TRANSIENT ] = array( time(), 60 );

		$this->assertSame( 'pf_live_new0123', $this->page->sanitize_api_key( '', array(), " pf_live_new0123\n" ) );
		$this->assertArrayNotHasKey( Client::AUTH_ERROR_TRANSIENT, $this->transients );
	}

	public function test_the_key_can_be_removed(): void {
		$_POST[ SettingsPage::CLEAR_KEY ] = '1';

		$this->assertSame( '', $this->page->sanitize_api_key( '', array(), '' ) );
	}

	public function test_currency_must_be_a_known_code(): void {
		$this->assertSame( 'EUR', $this->page->sanitize_currency( 'eur' ) );
		$this->assertSame( '', $this->page->sanitize_currency( 'XXX' ) );
	}

	public function test_cache_ttl_is_clamped(): void {
		$this->assertSame( Settings::MIN_CACHE_TTL, Settings::clamp_ttl( '0' ) );
		$this->assertSame( Settings::MAX_CACHE_TTL, Settings::clamp_ttl( 999999 ) );
		$this->assertSame( Settings::DEFAULT_CACHE_TTL, Settings::clamp_ttl( 'abc' ) );
	}

	public function test_listing_settings_default_to_on_and_48(): void {
		$this->options = array();
		$settings      = new Settings();

		$this->assertTrue( $settings->listing_prices() );
		$this->assertSame( 48, $settings->listing_limit() );

		$this->options[ Settings::LISTING_PRICES ] = 'no';
		$this->assertFalse( $settings->listing_prices() );
	}

	public function test_the_listing_limit_is_clamped(): void {
		$this->assertSame( Settings::MIN_LISTING_LIMIT, Settings::clamp_listing_limit( '0' ) );
		$this->assertSame( Settings::MAX_LISTING_LIMIT, Settings::clamp_listing_limit( 100000 ) );
		$this->assertSame( Settings::DEFAULT_LISTING_LIMIT, Settings::clamp_listing_limit( 'abc' ) );
		$this->assertSame( 12, Settings::clamp_listing_limit( '12' ) );
	}

	public function test_the_listing_settings_are_on_the_settings_tab(): void {
		$fields = array_column( ( new SettingsPage( new Settings() ) )->fields(), null, 'id' );

		$this->assertSame( 'Show PriceRules prices on shop and category pages', $fields[ Settings::LISTING_PRICES ]['desc'] );
		$this->assertSame( 'yes', $fields[ Settings::LISTING_PRICES ]['default'] );
		$this->assertSame( '48', $fields[ Settings::LISTING_LIMIT ]['default'] );
		$this->assertStringContainsString( 'Variable products', $fields[ Settings::LISTING_PRICES ]['desc_tip'] );
	}

	public function test_defaults_are_safe(): void {
		$this->options = array();
		$settings      = new Settings();

		$this->assertFalse( $settings->is_enabled() );
		$this->assertTrue( $settings->is_test_mode() );
		$this->assertFalse( $settings->pricerules_wins() );
		$this->assertSame( Settings::MAPPING_USER_ID, $settings->customer_mapping() );
		$this->assertSame( '', $settings->workspace_currency() );
	}

	public function test_the_checkout_outage_setting_defaults_to_blocking(): void {
		$fields = array_column( $this->page->fields(), null, 'id' );

		$this->assertSame( Settings::CHECKOUT_BLOCK, $fields[ Settings::CHECKOUT_FALLBACK ]['default'] );
		$this->assertSame( array( Settings::CHECKOUT_BLOCK, Settings::CHECKOUT_USE_WOOCOMMERCE ), array_keys( $fields[ Settings::CHECKOUT_FALLBACK ]['options'] ) );
		$this->assertSame( 'If PriceRules is unavailable at checkout', $fields[ Settings::CHECKOUT_FALLBACK ]['title'] );
	}

	public function test_the_settings_link_to_pricerules_to_manage_rules(): void {
		$section = $this->page->fields()[0];

		$this->assertSame( 'title', $section['type'] );
		$this->assertStringContainsString(
			'<a href="https://pricerules.app" target="_blank" rel="noopener noreferrer">Manage rules in PriceRules</a>',
			$section['desc']
		);
	}

	public function test_the_connection_row_comes_right_after_the_api_key(): void {
		$ids = array_column( $this->page->fields(), 'id' );

		$this->assertSame( Settings::PREFIX . 'test_connection', $ids[ array_search( Settings::API_KEY, $ids, true ) + 1 ] );
	}

	public function test_the_test_connection_button_never_prints_the_key(): void {
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'esc_attr_e' )->alias( fn( $text ) => print( $text ) );
		Functions\when( 'esc_html_e' )->alias( fn( $text ) => print( $text ) );
		Functions\when( 'wp_print_inline_script_tag' )->alias( fn( $js ) => print( '<script>' . $js . '</script>' ) );

		ob_start();
		$this->page->render_test_connection_field( array( 'title' => 'Connection' ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'type="button"', $html );
		$this->assertStringContainsString( 'data-action="pricerules_wc_test_connection"', $html );
		$this->assertStringContainsString( 'data-nonce="nonce123"', $html );
		$this->assertStringContainsString( 'Test connection', $html );
		$this->assertStringNotContainsString( self::API_KEY, $html );
		$this->assertStringNotContainsString( substr( self::API_KEY, 8, 20 ), $html );
	}

	public function test_the_result_is_shown_as_text_not_html(): void {
		Functions\when( 'wp_json_encode' )->alias( fn( $data ) => json_encode( $data ) );

		$script = SettingsPage::test_connection_script( 'b', 'o' );

		$this->assertStringContainsString( 'o.textContent=d.message', $script );
		$this->assertStringNotContainsString( 'innerHTML', $script );
	}

	public function test_the_script_sends_the_typed_key_only_when_there_is_one_and_leaves_the_field_alone(): void {
		Functions\when( 'wp_json_encode' )->alias( fn( $data ) => json_encode( $data ) );

		$script = SettingsPage::test_connection_script( 'b', 'o' );

		$this->assertStringContainsString( 'k=document.getElementById(b.dataset.keyField),v=k?k.value.replace(/\s+/g,""):""', $script );
		$this->assertStringContainsString( 'if(v){f.append("api_key",v);}', $script );
		$this->assertStringNotContainsString( 'k.value=', $script, 'The script never writes the field.' );
		$this->assertStringNotContainsString( 'localStorage', $script );
	}

	public function test_the_button_points_at_the_api_key_field_and_explains_what_is_tested(): void {
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'esc_attr_e' )->alias( fn( $text ) => print( $text ) );
		Functions\when( 'esc_html_e' )->alias( fn( $text ) => print( $text ) );
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( null );

		ob_start();
		$this->page->render_test_connection_field( array( 'title' => 'Connection' ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-key-field="' . Settings::API_KEY . '"', $html );
		$this->assertStringContainsString( 'Tests the key in the field above, or the saved key if the field is empty, without saving anything.', $html );
	}

	public function test_the_settings_no_longer_say_the_cart_uses_woocommerce_prices(): void {
		$text = (string) json_encode( $this->page->fields() );

		$this->assertStringNotContainsString( 'cart still uses WooCommerce prices', $text );
		$this->assertStringNotContainsString( 'once cart pricing is available', $text );
		$this->assertStringContainsString( 'in the cart and at checkout', $text );
	}

	public function test_export_settings_have_safe_defaults(): void {
		$settings = new Settings();

		$this->assertSame( Settings::EXPORT_GROUP_NONE, $settings->export_group_source() );
		$this->assertSame( array( 'customer' ), $settings->export_roles() );

		$this->options[ Settings::EXPORT_ROLES ]        = array( 'wholesale', '', 'customer', 'wholesale' );
		$this->options[ Settings::EXPORT_GROUP_SOURCE ] = 'categories';
		$this->assertSame( array( 'customer', 'wholesale' ), $settings->export_roles() );
		$this->assertSame( Settings::EXPORT_GROUP_NONE, $settings->export_group_source() );
	}

	public function test_export_fields_offer_every_role_but_customer(): void {
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public function get_names(): array {
					return array(
						'administrator' => 'Administrator',
						'customer'      => 'Customer',
						'wholesale'     => 'Wholesale buyer',
					);
				}
			}
		);

		$fields = array_column( $this->page->fields(), null, 'id' );

		$this->assertSame(
			array(
				'administrator' => 'Administrator',
				'wholesale'     => 'Wholesale buyer',
			),
			$fields[ Settings::EXPORT_ROLES ]['options']
		);
		$this->assertSame( Settings::EXPORT_GROUP_NONE, $fields[ Settings::EXPORT_GROUP_SOURCE ]['default'] );
		$this->assertSame( array( 'wholesale' ), $this->page->sanitize_roles( array( 'wholesale', 'customer', 'made_up', array() ) ) );
		$this->assertSame( array(), $this->page->sanitize_roles( 'wholesale' ) );
	}
}
