<?php
/**
 * A static guard: the plugin's code never writes product data.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class NoProductWritesTest extends TestCase {

	/** Calls that would change products, prices, stock or post data. */
	private const FORBIDDEN = array(
		'/\bupdate_post_meta\s*\(/',
		'/\badd_post_meta\s*\(/',
		'/\bdelete_post_meta\s*\(/',
		'/\bwp_update_post\s*\(/',
		'/\bwp_insert_post\s*\(/',
		'/\bwc_update_product_stock\s*\(/',
		'/->\s*save\s*\(/',
		'/->\s*set_(regular_|sale_)?price\s*\(/',
		'/->\s*set_props\s*\(/',
		'/->\s*(update|add|delete)_meta_data\s*\(/',
		'/\$wpdb\s*->\s*(update|insert|replace|delete)\s*\(/',
	);

	public function test_src_contains_no_product_write(): void {
		$root  = dirname( __DIR__, 2 ) . '/src';
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, RecursiveDirectoryIterator::SKIP_DOTS ) );

		$checked = 0;
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$checked;
			$code = (string) file_get_contents( $file->getPathname() );
			if ( 'OrderLineMeta.php' === $file->getFilename() ) {
				// The one allowed write: meta on the new order line item, never on a product.
				$this->assertDoesNotMatchRegularExpression( '/->\s*(update|delete)_meta_data\s*\(/', $code );
				$this->assertSame( 4, preg_match_all( '/->\s*add_meta_data\s*\(/', $code ) );
				$this->assertSame( 4, preg_match_all( '/\$item->add_meta_data\(/', $code ), 'Order line meta may only be added to $item.' );
				$code = (string) preg_replace( '/\$item->add_meta_data\(/', '', $code );
			}
			foreach ( self::FORBIDDEN as $pattern ) {
				$this->assertDoesNotMatchRegularExpression( $pattern, $code, $file->getFilename() . ' matches ' . $pattern );
			}
		}

		$this->assertGreaterThan( 5, $checked );
	}
}
