<?php
/**
 * customers.csv: the code the plugin sends, the name, the country, the group, and nothing else.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Export;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Export\Csv;
use PriceRules\WooCommerce\Export\CustomerExport;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\Run;
use PriceRules\WooCommerce\Export\Skip;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Tests\Support\ImportValidator;
use PriceRules\WooCommerce\Tests\TestCase;

class CustomerExportTest extends TestCase {

	/**
	 * Users returned by get_users, in ID order.
	 *
	 * @var object[]
	 */
	private array $users = array();

	/**
	 * User meta: user ID => key => value.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = array();

	/**
	 * Arguments of each get_users call.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
		Functions\when( 'get_users' )->alias(
			function ( array $args ) {
				$this->queries[] = $args;
				$matching        = array_values( array_filter( $this->users, fn( $user ) => array() !== array_intersect( $user->roles, $args['role__in'] ) ) );
				return array_slice( $matching, ( $args['paged'] - 1 ) * $args['number'], $args['number'] );
			}
		);
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key, $single ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) {
				foreach ( $this->users as $user ) {
					if ( $user->ID === $id ) {
						return $user;
					}
				}
				return false;
			}
		);
		Functions\expect( 'update_user_meta' )->never();
		Functions\expect( 'wp_update_user' )->never();
	}

	/**
	 * A user with WooCommerce billing details, including data that must never be exported.
	 *
	 * @param int                  $id      ID.
	 * @param string               $display Display name.
	 * @param array<string, mixed> $meta    Meta overrides.
	 * @param string[]             $roles   Roles.
	 */
	private function add_user( int $id, string $display = '', array $meta = array(), array $roles = array( 'customer' ) ): void {
		$this->users[]     = (object) array(
			'ID'           => $id,
			'display_name' => '' === $display ? 'User ' . $id : $display,
			'user_email'   => "user{$id}@private.test",
			'user_login'   => "login{$id}",
			'roles'        => $roles,
		);
		$this->meta[ $id ] = array_merge(
			array(
				'billing_company'    => '',
				'billing_country'    => 'DE',
				'billing_first_name' => 'Firstname' . $id,
				'billing_last_name'  => 'Lastname' . $id,
				'billing_address_1'  => $id . ' Secret Street',
				'billing_postcode'   => '99' . $id,
				'billing_city'       => 'Hiddencity',
				'billing_phone'      => '+49 555 01' . $id,
				'billing_email'      => "billing{$id}@private.test",
				'shipping_address_1' => $id . ' Ship Road',
				'_order_count'       => 17,
				'_money_spent'       => '1234.56',
			),
			$meta
		);
	}

	private function dataset(): CustomerExport {
		$settings = new Settings();
		return new CustomerExport( $settings, new CustomerResolver( $settings ) );
	}

	/**
	 * The file and the run.
	 *
	 * @return array{0: string, 1: Run}
	 */
	private function export(): array {
		$out = '';
		$run = ( new Exporter() )->write_file(
			$this->dataset(),
			function ( string $chunk ) use ( &$out ) {
				$out .= $chunk;
			}
		);
		return array( $out, $run );
	}

	/**
	 * Codes in the file, in order.
	 *
	 * @param string $csv File.
	 * @return string[]
	 */
	private static function codes( string $csv ): array {
		return array_column( ImportValidator::records( $csv ), 'code' );
	}

	/**
	 * Rows as the import reads them, keyed by code.
	 *
	 * @param string $csv File.
	 * @return array<string, array<string, string>>
	 */
	private static function by_code( string $csv ): array {
		$records = ImportValidator::records( $csv );
		return array_combine( array_column( $records, 'code' ), $records );
	}

	public function test_the_file_starts_with_the_exact_header(): void {
		$this->add_user( 1 );
		list( $csv ) = $this->export();

		$this->assertStringStartsWith( "\xEF\xBB\xBFcode,name,country,group\r\n", $csv );
	}

	public function test_the_code_is_the_wordpress_user_id_by_default(): void {
		$this->add_user( 42, '', array( 'billing_company' => 'Acme GmbH' ) );

		list( $csv ) = $this->export();

		$this->assertSame(
			array(
				'42' => array(
					'code'    => '42',
					'name'    => 'Acme GmbH',
					'country' => 'DE',
					'group'   => '',
				),
			),
			self::by_code( $csv )
		);
	}

	public function test_the_code_is_what_checkout_sends_including_the_filter(): void {
		$this->add_user( 42 );
		Filters\expectApplied( 'pricerules_wc_customer_id' )->once()->with( '42', 42 )->andReturn( 'ERP-0042' );

		list( $csv ) = $this->export();

		$this->assertSame( array( 'ERP-0042' ), self::codes( $csv ) );
	}

	public function test_the_code_can_come_from_a_user_meta_field_and_users_without_one_are_skipped(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ]  = Settings::MAPPING_USER_META;
		$this->options[ Settings::CUSTOMER_META_KEY ] = 'erp_code';
		$this->add_user( 1, '', array( 'erp_code' => 'C-001' ) );
		$this->add_user( 2 );
		$this->add_user( 3, '', array( 'erp_code' => '  ' ) );

		list( $csv, $run ) = $this->export();

		$this->assertSame( array( 'C-001' ), self::codes( $csv ) );
		$this->assertSame( array( Skip::NO_CODE => 2 ), $run->skipped_by_reason() );
	}

	public function test_with_email_as_the_code_the_email_is_the_code(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_EMAIL;
		$this->add_user( 7 );

		list( $csv ) = $this->export();

		$this->assertSame( array( 'user7@private.test' ), self::codes( $csv ) );
	}

	public function test_name_is_the_billing_company_then_the_display_name(): void {
		$this->add_user( 1, 'Jane Buyer', array( 'billing_company' => 'Acme, Inc.' ) );
		$this->add_user( 2, 'Jane Buyer' );
		$this->add_user( 3, '   ', array( 'billing_company' => ' ' ) );

		list( $csv, $run ) = $this->export();
		$rows              = self::by_code( $csv );

		$this->assertSame( 'Acme, Inc.', $rows['1']['name'] );
		$this->assertSame( 'Jane Buyer', $rows['2']['name'] );
		$this->assertNotContains( '3', self::codes( $csv ) );
		$this->assertSame( array( Skip::NO_NAME => 1 ), $run->skipped_by_reason() );
	}

	public function test_country_is_the_billing_country_as_an_iso_code(): void {
		$this->add_user( 1, '', array( 'billing_country' => 'fr' ) );
		$this->add_user( 2, '', array( 'billing_country' => '' ) );
		$this->add_user( 3, '', array( 'billing_country' => 'Germany' ) );

		list( $csv ) = $this->export();
		$rows        = self::by_code( $csv );

		$this->assertSame( 'FR', $rows['1']['country'] );
		$this->assertSame( '', $rows['2']['country'] );
		$this->assertSame( '', $rows['3']['country'] );
	}

	public function test_only_customers_and_the_selected_roles_are_exported(): void {
		$this->options[ Settings::EXPORT_ROLES ] = array( 'wholesale_buyer' );
		$this->add_user( 1, '', array(), array( 'customer' ) );
		$this->add_user( 2, '', array(), array( 'wholesale_buyer' ) );
		$this->add_user( 3, '', array(), array( 'administrator' ) );
		$this->add_user( 4, '', array(), array( 'subscriber' ) );

		list( $csv ) = $this->export();

		$this->assertSame( array( '1', '2' ), self::codes( $csv ) );
		$this->assertSame( array( 'customer', 'wholesale_buyer' ), $this->queries[0]['role__in'] );
		$this->assertSame( CustomerExport::BATCH, $this->queries[0]['number'] );
		$this->assertSame( 'ID', $this->queries[0]['orderby'] );
	}

	public function test_group_is_blank_by_default(): void {
		$this->add_user( 1, '', array( 'price_group' => 'VIP' ), array( 'customer' ) );

		list( $csv, $run ) = $this->export();

		$this->assertSame( '', self::by_code( $csv )['1']['group'] );
		$this->assertSame( 0, $run->groups() );
	}

	public function test_group_can_be_the_role(): void {
		$this->options[ Settings::EXPORT_ROLES ]        = array( 'wholesale_buyer' );
		$this->options[ Settings::EXPORT_GROUP_SOURCE ] = Settings::EXPORT_GROUP_ROLE;
		$this->add_user( 1, '', array(), array( 'customer' ) );
		$this->add_user( 2, '', array(), array( 'wholesale_buyer', 'subscriber' ) );

		list( $csv, $run ) = $this->export();
		$rows              = self::by_code( $csv );

		$this->assertSame( 'customer', $rows['1']['group'] );
		$this->assertSame( 'wholesale_buyer', $rows['2']['group'] );
		$this->assertSame( 2, $run->groups() );
	}

	public function test_group_can_be_a_user_meta_field_and_bad_groups_are_skipped(): void {
		$this->options[ Settings::EXPORT_GROUP_SOURCE ]   = Settings::EXPORT_GROUP_META;
		$this->options[ Settings::EXPORT_GROUP_META_KEY ] = 'price_group';
		$this->add_user( 1, '', array( 'price_group' => 'VIP' ) );
		$this->add_user( 2, '', array( 'price_group' => 'vip' ) );
		$this->add_user( 3, '', array( 'price_group' => 'A, B' ) );
		$this->add_user( 4, '', array( 'price_group' => str_repeat( 'g', 81 ) ) );
		$this->add_user( 5, '', array( 'price_group' => str_repeat( 'ü', 80 ) ) );
		$this->add_user( 6, '', array( 'price_group' => '=cmd' ) );
		$this->add_user( 7 );

		list( $csv, $run ) = $this->export();
		$rows              = self::by_code( $csv );

		$this->assertSame( array( '1', '2', '5', '6', '7' ), self::codes( $csv ) );
		$this->assertSame( 'VIP', $rows['1']['group'] );
		$this->assertSame( '=cmd', $rows['6']['group'] );
		$this->assertSame( '', $rows['7']['group'] );
		$this->assertSame( array( Skip::BAD_GROUP => 2 ), $run->skipped_by_reason() );
		// VIP and vip are one group in PriceRules.
		$this->assertSame( 3, $run->groups() );
		$this->assertSame( array(), ImportValidator::errors( 'customers', $csv ) );
	}

	public function test_duplicate_codes_ignoring_case_keep_the_first(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		$this->add_user( 1, 'First', array( Settings::DEFAULT_META_KEY => 'ACME' ) );
		$this->add_user( 2, 'Second', array( Settings::DEFAULT_META_KEY => 'acme' ) );
		$this->add_user( 3, 'Third', array( Settings::DEFAULT_META_KEY => 'Acme' ) );

		list( $csv, $run ) = $this->export();

		$this->assertSame( array( 'ACME' ), self::codes( $csv ) );
		$this->assertSame( 'First', self::by_code( $csv )['ACME']['name'] );
		$this->assertSame( array( Skip::DUPLICATE_CODE => 2 ), $run->skipped_by_reason() );
	}

	public function test_codes_that_start_like_a_formula_are_skipped_never_changed(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		$this->add_user( 1, '', array( Settings::DEFAULT_META_KEY => '=1+1' ) );
		$this->add_user( 2, '', array( Settings::DEFAULT_META_KEY => '+33123' ) );
		$this->add_user( 3, '', array( Settings::DEFAULT_META_KEY => '@team' ) );
		$this->add_user( 4, '', array( Settings::DEFAULT_META_KEY => '-5' ) );

		list( $csv, $run ) = $this->export();

		$this->assertSame( array( '-5' ), self::codes( $csv ) );
		$this->assertSame( array( Skip::UNSAFE_CODE => 3 ), $run->skipped_by_reason() );

		// Raw cell: one space in front, which the import trims.
		$this->assertSame( ' -5', ImportValidator::parse( $csv )[1][0] );
		$this->assertSame( array(), ImportValidator::errors( 'customers', $csv ) );
	}

	public function test_other_codes_are_written_exactly_as_resolved(): void {
		$this->options[ Settings::CUSTOMER_MAPPING ] = Settings::MAPPING_USER_META;
		$this->add_user( 1, 'One', array( Settings::DEFAULT_META_KEY => 'ACME-5' ) );
		$this->add_user( 2, 'Two', array( Settings::DEFAULT_META_KEY => '5-' ) );

		list( $csv ) = $this->export();

		$cells = array_column( array_slice( ImportValidator::parse( $csv ), 1 ), 0 );
		$this->assertSame( array( 'ACME-5', '5-' ), $cells );
	}

	public function test_formula_like_names_get_a_leading_space_that_the_import_trims(): void {
		$this->add_user( 1, '', array( 'billing_company' => '=HYPERLINK("http://evil.test")' ) );
		$this->add_user( 2, '@Home Ltd' );

		list( $csv ) = $this->export();

		foreach ( array_slice( ImportValidator::parse( $csv ), 1 ) as $line ) {
			$this->assertFalse( Csv::starts_like_formula( $line[1] ), $line[1] );
		}
		$rows = self::by_code( $csv );
		$this->assertSame( '=HYPERLINK("http://evil.test")', $rows['1']['name'] );
		$this->assertSame( '@Home Ltd', $rows['2']['name'] );
	}

	public function test_no_personal_data_beyond_code_name_country_and_group(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->add_user( $i, 'Display ' . $i, array( 'billing_company' => 0 === $i % 2 ? 'Company ' . $i : '' ) );
		}

		list( $csv ) = $this->export();

		foreach ( ImportValidator::parse( $csv ) as $line ) {
			$this->assertCount( 4, $line );
		}
		foreach ( array( '@private.test', 'Secret Street', 'Ship Road', 'Hiddencity', '+49 555', 'Firstname', 'Lastname', 'login', '1234.56', '17' ) as $private ) {
			$this->assertStringNotContainsString( $private, $csv, $private );
		}
		$this->assertSame( array(), ImportValidator::errors( 'customers', $csv ) );
	}

	public function test_a_large_customer_list_is_read_in_batches_and_passes_the_import_rules(): void {
		for ( $i = 1; $i <= 450; $i++ ) {
			$this->add_user( $i, '', array( 'billing_company' => 'Company "' . $i . '", Ltd' ) );
		}

		list( $csv, $run ) = $this->export();

		$this->assertSame( 450, $run->exported() );
		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $this->queries, 'paged' ) );
		$this->assertSame( array(), ImportValidator::errors( 'customers', $csv ) );
	}
}
