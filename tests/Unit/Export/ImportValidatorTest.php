<?php
/**
 * The test validator itself rejects what the import rejects (so a passing file means something).
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use PHPUnit\Framework\TestCase;
use PriceRules\WooCommerce\Tests\Support\ImportValidator;

class ImportValidatorTest extends TestCase {

	private const PRODUCTS  = "sku,name,base_price,category,group\r\n";
	private const CUSTOMERS = "code,name,country,group\r\n";

	public function test_a_valid_file_passes(): void {
		$this->assertSame( array(), ImportValidator::errors( 'products', "\xEF\xBB\xBF" . self::PRODUCTS . "A,\"Bolt, M8\",1750.5,Tools,\r\nB,Nut,0,,VIP\r\n\r\n" ) );
		$this->assertSame( array(), ImportValidator::errors( 'customers', self::CUSTOMERS . "42,Acme,DE,\r\n43, Spaced ,,\r\n" ) );
	}

	public static function bad_files(): array {
		$long = str_repeat( 'g', 81 );
		return array(
			'wrong header'            => array( 'products', "sku,name,price,category,group\r\nA,B,1,,\r\n" ),
			'header order'            => array( 'customers', "name,code,country,group\r\nA,1,,\r\n" ),
			'missing sku'             => array( 'products', self::PRODUCTS . " ,Bolt,1,,\r\n" ),
			'duplicate sku case'      => array( 'products', self::PRODUCTS . "abc,Bolt,1,,\r\nABC ,Nut,1,,\r\n" ),
			'blank name'              => array( 'products', self::PRODUCTS . "A,  ,1,,\r\n" ),
			'comma decimal'           => array( 'products', self::PRODUCTS . "A,Bolt,\"12,50\",,\r\n" ),
			'thousand separator'      => array( 'products', self::PRODUCTS . "A,Bolt,\"1,750.00\",,\r\n" ),
			'currency'                => array( 'products', self::PRODUCTS . "A,Bolt,€12,,\r\n" ),
			'negative'                => array( 'products', self::PRODUCTS . "A,Bolt,-1,,\r\n" ),
			'nine digits'             => array( 'products', self::PRODUCTS . "A,Bolt,123456789,,\r\n" ),
			'five decimals'           => array( 'products', self::PRODUCTS . "A,Bolt,1.12345,,\r\n" ),
			'missing price'           => array( 'products', self::PRODUCTS . "A,Bolt,,,\r\n" ),
			'group with comma'        => array( 'customers', self::CUSTOMERS . "1,Acme,DE,\"a,b\"\r\n" ),
			'group too long'          => array( 'customers', self::CUSTOMERS . "1,Acme,DE,{$long}\r\n" ),
			'duplicate code case'     => array( 'customers', self::CUSTOMERS . "C-1,Acme,,\r\nc-1,Other,,\r\n" ),
			'too few values'          => array( 'customers', self::CUSTOMERS . "1,Acme,DE\r\n" ),
			'unquoted comma in value' => array( 'customers', self::CUSTOMERS . "1,Acme, Inc,DE,\r\n" ),
			'stray quote'             => array( 'customers', self::CUSTOMERS . "1,Ac\"me,DE,\r\n" ),
			'unclosed quote'          => array( 'customers', self::CUSTOMERS . "1,\"Acme,DE,\r\n" ),
			'not utf-8'               => array( 'customers', self::CUSTOMERS . "1,M\xFCller,DE,\r\n" ),
		);
	}

	/**
	 * @dataProvider bad_files
	 */
	public function test_a_bad_row_rejects_the_file( string $kind, string $csv ): void {
		$this->assertNotSame( array(), ImportValidator::errors( $kind, $csv ) );
	}
}
