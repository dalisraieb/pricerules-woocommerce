<?php
/**
 * The suggested privacy policy text says what is sent to PriceRules.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Admin\PrivacyPolicy;
use PriceRules\WooCommerce\Tests\TestCase;

class PrivacyPolicyTest extends TestCase {

	public function test_hooks(): void {
		Actions\expectAdded( 'admin_init' )->once();

		( new PrivacyPolicy() )->register();
	}

	public function test_the_text_is_registered_under_the_plugin_name(): void {
		$policy = new PrivacyPolicy();
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->with( 'PriceRules for WooCommerce', $policy->content() );

		$policy->add();
	}

	public function test_the_text_names_what_is_sent_and_links_to_the_pricerules_privacy_policy(): void {
		$html = ( new PrivacyPolicy() )->content();

		foreach ( array( 'customer ID', 'user ID on this site by default', 'email address', 'customer code', 'SKU and quantity', 'do not send your name, address or payment details' ) as $part ) {
			$this->assertStringContainsString( $part, $html );
		}
		$this->assertStringContainsString( '<a href="https://pricerules.app/privacy">PriceRules Privacy Policy</a>', $html );
	}
}
