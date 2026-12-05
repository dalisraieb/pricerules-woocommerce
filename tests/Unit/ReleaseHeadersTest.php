<?php
/**
 * The version and compatibility headers agree everywhere.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReleaseHeadersTest extends TestCase {

	private const VERSION = '0.1.0';

	/**
	 * Header fields of a file: "Name: value" lines, as WordPress reads them.
	 *
	 * @param string $file File relative to the plugin root.
	 * @return array<string, string>
	 */
	private static function headers( string $file ): array {
		$text = (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
		preg_match_all( '/^[ \t\/*#@]*([A-Za-z][A-Za-z ]+):[ \t]*(\S.*)$/m', $text, $matches, PREG_SET_ORDER );
		$headers = array();
		foreach ( $matches as $match ) {
			$headers[ trim( $match[1] ) ] ??= trim( $match[2] );
		}
		return $headers;
	}

	public function test_the_plugin_header(): void {
		$headers = self::headers( 'pricerules-for-woocommerce.php' );

		$this->assertSame( 'PriceRules for WooCommerce', $headers['Plugin Name'] );
		$this->assertSame( self::VERSION, $headers['Version'] );
		$this->assertSame( '8.1', $headers['Requires PHP'] );
		$this->assertSame( '11.3', $headers['WC tested up to'] );
		$this->assertSame( 'woocommerce', $headers['Requires Plugins'] );
		$this->assertSame( 'pricerules-for-woocommerce', $headers['Text Domain'] );
		$this->assertSame( 'MIT', $headers['License'] );
		// No languages folder ships, so no Domain Path.
		$this->assertArrayNotHasKey( 'Domain Path', $headers );
	}

	public function test_the_version_constant_matches_the_header(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/pricerules-for-woocommerce.php' );

		$this->assertStringContainsString( "define( 'PRICERULES_WC_VERSION', '" . self::VERSION . "' );", $source );
	}

	public function test_the_readme_header(): void {
		$headers = self::headers( 'readme.txt' );

		$this->assertSame( self::VERSION, $headers['Stable tag'] );
		$this->assertSame( '7.1', $headers['Tested up to'] );
		$this->assertSame( '8.1', $headers['Requires PHP'] );
		$this->assertSame( self::headers( 'pricerules-for-woocommerce.php' )['Requires at least'], $headers['Requires at least'] );
		$this->assertStringContainsString( '= ' . self::VERSION . ' =', (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ) );
	}
}
