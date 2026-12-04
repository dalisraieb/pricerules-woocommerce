<?php
/**
 * A static guard: the export changes nothing and saves no file.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use PHPUnit\Framework\TestCase;

class ExportIsReadOnlyTest extends TestCase {

	/** Writes to the store, users or the file system. */
	private const FORBIDDEN = array(
		'/\bupdate_(option|user_meta|post_meta|term_meta|metadata)\s*\(/',
		'/\badd_(option|user_meta|post_meta|term_meta)\s*\(/',
		'/\bdelete_(option|user_meta|post_meta|term_meta)\s*\(/',
		'/\bwp_(update|insert|delete)_(post|user|term)\s*\(/',
		'/->\s*save\s*\(/',
		'/->\s*set_\w+\s*\(/',
		'/\$wpdb\b/',
		'/\b(file_put_contents|fopen|fwrite|fputcsv|tempnam|tmpfile|move_uploaded_file|copy|rename|unlink|mkdir)\s*\(/',
		'/\b(wp_upload_dir|wp_upload_bits|WP_Filesystem)\b/',
	);

	public function test_export_code_only_reads(): void {
		$root  = dirname( __DIR__, 3 ) . '/src';
		$files = array_merge( glob( $root . '/Export/*.php' ), array( $root . '/Admin/ExportScreen.php' ) );

		$this->assertGreaterThan( 5, count( $files ) );
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file );
			foreach ( self::FORBIDDEN as $pattern ) {
				$this->assertDoesNotMatchRegularExpression( $pattern, $code, basename( $file ) . ' matches ' . $pattern );
			}
		}
	}

	public function test_the_only_stored_state_is_the_preview_count_and_it_expires(): void {
		$code = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Admin/ExportScreen.php' );

		$this->assertSame( 1, preg_match_all( '/\bset_transient\s*\(/', $code ) );
		$this->assertStringContainsString( 'HOUR_IN_SECONDS', $code );
	}
}
