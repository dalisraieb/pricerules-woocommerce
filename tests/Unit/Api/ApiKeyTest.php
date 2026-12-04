<?php
/**
 * API key masking.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Api;

use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Tests\TestCase;

class ApiKeyTest extends TestCase {

	public function test_mask_shows_prefix_and_four_characters_at_each_end(): void {
		$this->assertSame( 'pf_live_1a2b••••9f0e', ApiKey::mask( self::API_KEY ) );
	}

	public function test_mask_never_contains_the_secret_part(): void {
		$secret = substr( self::API_KEY, strlen( 'pf_live_' ) );
		$masked = ApiKey::mask( self::API_KEY );

		$this->assertStringNotContainsString( $secret, $masked );
		$this->assertStringNotContainsString( substr( $secret, 0, 8 ), $masked );
		$this->assertStringNotContainsString( substr( $secret, -8 ), $masked );
	}

	public function test_short_or_unknown_keys_show_only_bullets(): void {
		$this->assertSame( 'pf_live_••••', ApiKey::mask( 'pf_live_abcdef' ) );
		$this->assertSame( '••••', ApiKey::mask( 'secret123' ) );
		$this->assertSame( '', ApiKey::mask( '' ) );
	}

	public function test_fingerprint_is_stable_short_and_not_the_key(): void {
		$print = ApiKey::fingerprint( self::API_KEY );

		$this->assertSame( $print, ApiKey::fingerprint( self::API_KEY ) );
		$this->assertSame( 12, strlen( $print ) );
		$this->assertStringNotContainsString( $print, self::API_KEY );
		$this->assertNotSame( $print, ApiKey::fingerprint( 'pf_live_other' ) );
	}
}
