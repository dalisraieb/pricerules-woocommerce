<?php
/**
 * Customer mapping.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Customer;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\TestCase;

class CustomerResolverTest extends TestCase {

	private function resolver(): CustomerResolver {
		return new CustomerResolver( new Settings() );
	}

	public function test_the_default_is_the_user_id_and_no_email_is_read(): void {
		Functions\expect( 'get_userdata' )->never();

		$this->assertSame( '42', $this->resolver()->customer_id( 42 ) );
	}

	public function test_guests_have_no_customer_id(): void {
		$this->assertSame( '', $this->resolver()->customer_id( 0 ) );
	}

	public function test_customer_code_from_user_meta(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ]  = Settings::MAPPING_USER_META;
		$this->options[ Settings::CUSTOMER_META_KEY ] = 'erp_code';
		Functions\expect( 'get_user_meta' )->once()->with( 42, 'erp_code', true )->andReturn( ' ACME-BUILD ' );

		$this->assertSame( 'ACME-BUILD', $this->resolver()->customer_id( 42 ) );
	}

	public function test_missing_meta_means_no_customer(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		Functions\when( 'get_user_meta' )->justReturn( '' );

		$this->assertSame( '', $this->resolver()->customer_id( 42 ) );
	}

	public function test_email_only_when_chosen(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_EMAIL;
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'user_email' => 'buyer@example.com' ) );

		$this->assertSame( 'buyer@example.com', $this->resolver()->customer_id( 42 ) );
	}

	public function test_an_unknown_mapping_falls_back_to_the_user_id(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = 'phone';
		Functions\expect( 'get_userdata' )->never();

		$this->assertSame( '42', $this->resolver()->customer_id( 42 ) );
	}
}
