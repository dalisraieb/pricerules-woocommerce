<?php
/**
 * products.csv: what goes in, what is skipped, and that PriceRules accepts the file.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Export\Csv;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\ProductExport;
use PriceRules\WooCommerce\Export\Run;
use PriceRules\WooCommerce\Export\Skip;
use PriceRules\WooCommerce\Tests\Support\FakeProduct;
use PriceRules\WooCommerce\Tests\Support\ImportValidator;
use PriceRules\WooCommerce\Tests\TestCase;

class ProductExportTest extends TestCase {

	/**
	 * Published simple products and variations, in ID order, as wc_get_products returns them.
	 *
	 * @var FakeProduct[]
	 */
	private array $catalog = array();

	/**
	 * Arguments of each wc_get_products call.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $queries = array();

	/**
	 * Post status by ID (variable parents).
	 *
	 * @var array<int, string>
	 */
	private array $statuses = array();

	/**
	 * Category term IDs by parent product ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $parent_categories = array();

	/**
	 * Category names by term ID (stored HTML-encoded, as WordPress does).
	 *
	 * @var array<int, string>
	 */
	private array $categories = array(
		7 => 'Fasteners',
		8 => 'Nuts &amp; Bolts',
		9 => '+Tools',
	);

	private int $cache_flushes = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'wc_get_products' )->alias(
			function ( array $args ) {
				$this->queries[] = $args;
				return array_slice( $this->catalog, ( $args['page'] - 1 ) * $args['limit'], $args['limit'] );
			}
		);
		Functions\when( 'get_post_status' )->alias( fn( $id ) => $this->statuses[ $id ] ?? false );
		Functions\when( 'wc_get_product_term_ids' )->alias( fn( $id, $taxonomy ) => 'product_cat' === $taxonomy ? ( $this->parent_categories[ $id ] ?? array() ) : array() );
		Functions\when( 'get_term' )->alias(
			fn( $id ) => isset( $this->categories[ $id ] ) ? (object) array(
				'term_id' => $id,
				'name'    => $this->categories[ $id ],
			) : null
		);
		Functions\when( 'wp_cache_supports' )->alias( fn( $feature ) => 'flush_runtime' === $feature );
		Functions\expect( 'wc_price' )->never();
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			function () {
				++$this->cache_flushes;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$this->assertSame( array(), FakeProduct::$writes, 'The export must never change a product.' );
		parent::tearDown();
	}

	/**
	 * A product in the catalog.
	 *
	 * @param int    $id      ID.
	 * @param string $sku     SKU.
	 * @param string $regular Stored regular price.
	 * @param string $name    Name.
	 * @param int[]  $cats    Category IDs.
	 */
	private function add( int $id, string $sku, string $regular = '10', string $name = '', array $cats = array() ): FakeProduct {
		$product                = new FakeProduct( $id, $sku, $regular );
		$product->regular_price = $regular;
		$product->name          = '' === $name ? 'Product ' . $id : $name;
		$product->category_ids  = $cats;
		$this->catalog[]        = $product;
		return $product;
	}

	/**
	 * A variation of a variable product.
	 *
	 * @param int    $id      ID.
	 * @param int    $parent  Parent ID.
	 * @param string $sku     SKU.
	 * @param string $regular Stored regular price.
	 */
	private function add_variation( int $id, int $parent, string $sku, string $regular = '10' ): FakeProduct {
		$product            = $this->add( $id, $sku, $regular, 'Shirt - ' . $sku );
		$product->type      = 'variation';
		$product->parent_id = $parent;
		return $product;
	}

	/**
	 * The generated file, and the run.
	 *
	 * @return array{0: string, 1: Run, 2: string[]}
	 */
	private function export(): array {
		$chunks = array();
		$run    = ( new Exporter() )->write_file(
			new ProductExport(),
			function ( string $chunk ) use ( &$chunks ) {
				$chunks[] = $chunk;
			}
		);
		return array( implode( '', $chunks ), $run, $chunks );
	}

	/**
	 * The skipped-rows report.
	 */
	private function report(): string {
		$out = '';
		( new Exporter() )->write_report(
			new ProductExport(),
			function ( string $chunk ) use ( &$out ) {
				$out .= $chunk;
			}
		);
		return $out;
	}

	/**
	 * Data rows as the import reads them, keyed by SKU.
	 *
	 * @param string $csv File.
	 * @return array<string, array<string, string>>
	 */
	private static function by_sku( string $csv ): array {
		$records = ImportValidator::records( $csv );
		return array_combine( array_column( $records, 'sku' ), $records );
	}

	public function test_the_file_starts_with_the_exact_header(): void {
		$this->add( 1, 'A-1' );
		list( $csv ) = $this->export();

		$this->assertStringStartsWith( "\xEF\xBB\xBFsku,name,base_price,category,group\r\n", $csv );
		$this->assertSame( array( 'sku', 'name', 'base_price', 'category', 'group' ), ProductExport::HEADER );
	}

	public function test_an_empty_store_gives_a_header_only_file(): void {
		list( $csv, $run ) = $this->export();

		$this->assertSame( "\xEF\xBB\xBFsku,name,base_price,category,group\r\n", $csv );
		$this->assertSame( 0, $run->exported() );
	}

	public function test_only_simple_products_and_variations_are_queried_published_only(): void {
		$this->export();

		$this->assertSame( array( 'simple', 'variation' ), $this->queries[0]['type'] );
		$this->assertSame( array( 'publish' ), $this->queries[0]['status'] );
		$this->assertSame( 'ID', $this->queries[0]['orderby'] );
	}

	public function test_each_variation_is_its_own_row_and_the_parent_never_is(): void {
		$this->statuses[50]          = 'publish';
		$this->statuses[60]          = 'draft';
		$this->parent_categories[50] = array( 8, 7 );
		$this->add( 1, 'SIMPLE-1', '5', 'Washer', array( 7 ) );
		$this->add_variation( 51, 50, 'SHIRT-S', '19.9' );
		$this->add_variation( 52, 50, 'SHIRT-M', '21' );
		$this->add_variation( 61, 60, 'HIDDEN-S' ); // Parent is a draft: not sold.

		list( $csv ) = $this->export();
		$rows        = self::by_sku( $csv );

		$this->assertSame( array( 'SIMPLE-1', 'SHIRT-S', 'SHIRT-M' ), array_keys( $rows ) );
		$this->assertSame( '19.9', $rows['SHIRT-S']['base_price'] );
		$this->assertSame( 'Shirt - SHIRT-S', $rows['SHIRT-S']['name'] );
		// A variation takes its parent's first category; names are decoded.
		$this->assertSame( 'Nuts & Bolts', $rows['SHIRT-M']['category'] );
		$this->assertSame( 'Fasteners', $rows['SIMPLE-1']['category'] );
	}

	public function test_base_price_is_the_regular_price_never_the_sale_price(): void {
		$product             = $this->add( 1, 'SALE-1', '100' );
		$product->sale_price = '79.99';

		list( $csv ) = $this->export();

		$this->assertSame( '100', self::by_sku( $csv )['SALE-1']['base_price'] );
		$this->assertStringNotContainsString( '79.99', $csv );
	}

	public function test_group_is_always_blank_and_categories_never_become_groups(): void {
		$this->add( 1, 'A-1', '10', 'Bolt', array( 7 ) );
		list( $csv, $run ) = $this->export();

		$this->assertSame( '', self::by_sku( $csv )['A-1']['group'] );
		$this->assertSame( 0, $run->groups() );
	}

	/**
	 * Store display settings: decimal separator, thousand separator, decimals.
	 */
	public static function display_settings(): array {
		return array(
			'dot decimal, comma thousands, 2' => array( '.', ',', 2 ),
			'comma decimal, dot thousands, 2' => array( ',', '.', 2 ),
			'comma decimal, space thousands, 3' => array( ',', ' ', 3 ),
			'comma decimal, no thousands, 3'  => array( ',', '', 3 ),
			'dot decimal, no thousands, 0'    => array( '.', '', 0 ),
			'apostrophe thousands, 4'         => array( '.', "'", 4 ),
		);
	}

	/**
	 * @dataProvider display_settings
	 */
	public function test_base_price_ignores_the_stores_display_format( string $decimal, string $thousands, int $decimals ): void {
		$this->options['woocommerce_price_decimal_sep']  = $decimal;
		$this->options['woocommerce_price_thousand_sep'] = $thousands;
		$this->options['woocommerce_price_num_decimals'] = $decimals;

		// WooCommerce stores prices with "." whatever the display settings.
		$this->add( 1, 'P-1', '1234.5' );
		$this->add( 2, 'P-2', '1234567.125' );
		$this->add( 3, 'P-3', '0.3333' );
		$this->add( 4, 'P-4', '16.65' );
		$this->add( 5, 'P-5', '1750' );
		$this->add( 6, 'P-6', '2.123456' );

		list( $csv ) = $this->export();
		$rows        = self::by_sku( $csv );

		$this->assertSame(
			array(
				'P-1' => '1234.5',
				'P-2' => '1234567.125',
				'P-3' => '0.3333',
				'P-4' => '16.65',
				'P-5' => '1750',
				'P-6' => '2.1235',
			),
			array_map( fn( $row ) => $row['base_price'], $rows )
		);
		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );
	}

	public function test_duplicate_skus_ignoring_case_keep_the_first_and_report_the_rest(): void {
		$this->add( 1, 'ABC-1', '10', 'First' );
		$this->add( 2, 'abc-1', '11', 'Second' );
		$this->add( 3, 'Abc-1', '12', 'Third' );
		$this->add( 4, 'ÉTÉ-1', '5', 'Accented' );
		$this->add( 5, 'été-1', '6', 'Accented lower' );

		list( $csv, $run ) = $this->export();
		$rows              = ImportValidator::records( $csv );

		$this->assertSame( array( 'ABC-1', 'ÉTÉ-1' ), array_column( $rows, 'sku' ) );
		$this->assertSame( 'First', $rows[0]['name'] );
		$this->assertSame( array( Skip::DUPLICATE_SKU => 3 ), $run->skipped_by_reason() );

		$report = ImportValidator::parse( $this->report() );
		$this->assertSame( array( 'product_id', 'sku', 'name', 'reason' ), $report[0] );
		$this->assertSame( array( '2', '3', '5' ), array_column( array_slice( $report, 1 ), 0 ) );
		$this->assertSame( 'abc-1', $report[1][1] );
		$this->assertStringContainsString( 'first one is exported', $report[1][3] );
	}

	public function test_a_duplicate_in_a_later_batch_is_still_caught(): void {
		for ( $i = 1; $i <= 250; $i++ ) {
			$this->add( $i, 'SKU-' . $i );
		}
		$this->add( 251, 'sku-7' );

		list( $csv, $run ) = $this->export();

		$this->assertSame( 250, $run->exported() );
		$this->assertSame( array( Skip::DUPLICATE_SKU => 1 ), $run->skipped_by_reason() );
		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );
	}

	public function test_rows_that_would_break_the_import_are_skipped_and_reported(): void {
		$this->add( 1, '', '10', 'No SKU' );
		$this->add( 2, '   ', '10', 'Blank SKU' );
		$this->add( 3, 'NO-PRICE', '', 'No price' );
		$this->add( 4, 'COMMA-PRICE', '12,50', 'Comma price' );
		$this->add( 5, 'NEGATIVE', '-3', 'Negative' );
		$this->add( 6, 'HUGE', '123456789', 'Too large' );
		$this->add( 7, '=HYPERLINK("http://x")', '10', 'Formula SKU' );
		$this->add( 8, '+33', '10', 'Plus SKU' );
		$this->add( 9, '@SUM(A1)', '10', 'At SKU' );
		$this->add( 10, 'OK-1', '10', 'Fine' );
		$this->add( 11, '-10-BLUE', '10', 'Dash SKU is allowed' );
		$this->add( 12, 'ROUNDS-OVER', '99999999.99995', 'Rounds to 9 digits' );

		list( $csv, $run ) = $this->export();

		$this->assertSame( array( 'OK-1', '-10-BLUE' ), array_keys( self::by_sku( $csv ) ) );
		// The dash SKU is written with one space in front (the import trims it); others as stored.
		$this->assertStringContainsString( Csv::EOL . 'OK-1,Fine,10,,' . Csv::EOL, $csv );
		$this->assertStringContainsString( Csv::EOL . ' -10-BLUE,Dash SKU is allowed,10,,' . Csv::EOL, $csv );
		$this->assertSame(
			array(
				Skip::NO_SKU          => 2,
				Skip::NO_PRICE        => 1,
				Skip::PRICE_NOT_PLAIN => 1,
				Skip::PRICE_NEGATIVE  => 1,
				Skip::PRICE_TOO_LARGE => 2,
				Skip::UNSAFE_SKU      => 3,
			),
			$run->skipped_by_reason()
		);
		$this->assertSame( 10, $run->skipped() );
		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );

		// The report lists every skipped product, and is itself safe to open in a spreadsheet.
		$report = ImportValidator::parse( $this->report() );
		$this->assertCount( 11, $report );
		$this->assertSame( array( '1', '2', '3', '4', '5', '6', '7', '8', '9', '12' ), array_column( array_slice( $report, 1 ), 0 ) );
		foreach ( array_slice( $report, 1 ) as $line ) {
			foreach ( $line as $cell ) {
				$this->assertFalse( Csv::starts_like_formula( $cell ), $cell );
			}
		}
	}

	public function test_skus_are_written_exactly_as_stored(): void {
		$this->add( 1, 'Ab-1/x "q"', '10', 'Quoted' );
		$this->add( 2, 'with,comma', '10', 'Comma' );

		list( $csv ) = $this->export();

		$this->assertStringContainsString( "\r\n\"Ab-1/x \"\"q\"\"\",Quoted,10,,\r\n", $csv );
		$this->assertSame( array( 'Ab-1/x "q"', 'with,comma' ), array_keys( self::by_sku( $csv ) ) );
	}

	public function test_a_blank_name_falls_back_to_the_sku(): void {
		$this->add( 1, 'NAMELESS', '10', '   ' );

		list( $csv ) = $this->export();

		$this->assertSame( 'NAMELESS', self::by_sku( $csv )['NAMELESS']['name'] );
	}

	public function test_formula_like_names_and_categories_get_a_leading_space_that_the_import_trims(): void {
		$this->add( 1, 'F-1', '10', '=HYPERLINK("http://evil.test","Click")', array( 9 ) );
		$this->add( 2, 'F-2', '10', '-20% bolt', array( 7 ) );
		$this->add( 3, 'F-3', '10', '@risk', array( 7 ) );
		$this->add( 4, 'F-4', '10', "\tTabbed", array( 7 ) );

		list( $csv ) = $this->export();

		// Raw cells: nothing a spreadsheet would run.
		foreach ( array_slice( ImportValidator::parse( $csv ), 1 ) as $line ) {
			foreach ( array( 1, 3 ) as $column ) {
				$this->assertFalse( Csv::starts_like_formula( $line[ $column ] ), $line[ $column ] );
			}
		}
		$this->assertStringContainsString( '" =HYPERLINK(""http://evil.test"",""Click"")"', $csv );

		// After the import's trim, the values are exactly the store's.
		$rows = self::by_sku( $csv );
		$this->assertSame( '=HYPERLINK("http://evil.test","Click")', $rows['F-1']['name'] );
		$this->assertSame( '+Tools', $rows['F-1']['category'] );
		$this->assertSame( '-20% bolt', $rows['F-2']['name'] );
		$this->assertSame( '@risk', $rows['F-3']['name'] );
		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );
	}

	public function test_a_realistic_catalogue_passes_the_import_rules(): void {
		$this->statuses[100]          = 'publish';
		$this->parent_categories[100] = array( 9 );
		$this->add( 1, 'BOLT-M8', '0.12', 'Bolt M8, zinc', array( 8 ) );
		$this->add( 2, 'NUT-"Q"', '1.5', 'Nut "quoted" 8mm', array( 8 ) );
		$this->add( 3, 'MULTI', '3', "Two\nlines\r\nname", array( 7 ) );
		$this->add( 4, 'ÜBER-1', '12.3456', 'Über Schraube – 日本', array() );
		$this->add( 5, 'ZERO', '0', 'Free sample', array( 7 ) );
		$this->add( 6, 'MAX', '99999999.9999', 'Maximum', array( 7 ) );
		$this->add_variation( 101, 100, 'SHIRT-L', '25' );
		$this->add( 7, 'bolt-m8', '9', 'Case duplicate' );
		$this->add( 8, '', '9', 'No SKU' );

		list( $csv, $run ) = $this->export();

		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );
		$this->assertSame( 7, $run->exported() );
		$this->assertSame( 2, $run->skipped() );
		$this->assertSame( "Two\nlines\r\nname", self::by_sku( $csv )['MULTI']['name'] );
	}

	public function test_a_large_catalogue_is_read_and_sent_in_batches(): void {
		for ( $i = 1; $i <= 1050; $i++ ) {
			$this->add( $i, 'SKU-' . $i );
		}

		list( $csv, $run, $chunks ) = $this->export();

		$this->assertSame( 1050, $run->exported() );
		// 11 pages of at most 100, then an empty page ends it.
		$this->assertCount( 12, $this->queries );
		$this->assertSame( array_fill( 0, 12, ProductExport::BATCH ), array_column( $this->queries, 'limit' ) );
		$this->assertSame( range( 1, 12 ), array_column( $this->queries, 'page' ) );
		// The header, then one chunk per batch: the file is never built whole.
		$this->assertCount( 12, $chunks );
		// The in-memory object cache is emptied after every batch.
		$this->assertSame( 11, $this->cache_flushes );
		$this->assertSame( array(), ImportValidator::errors( 'products', $csv ) );
	}
}
