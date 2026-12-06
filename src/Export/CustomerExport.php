<?php
/**
 * The customers.csv file: code,name,country,group.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

use PriceRules\WooCommerce\Customer\CustomerResolver;
use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One row per user who can buy: the "customer" role plus the roles the owner selected.
 *
 * - code: exactly what the plugin sends at checkout for that user (CustomerResolver, including the
 *   pricerules_wc_customer_id filter). Users without one are skipped.
 * - name: billing company, else display name.
 * - country: billing country (ISO 2-letter, as WooCommerce stores it), else blank.
 * - group: blank by default; or the user's role, or a user meta field (setting).
 *
 * Nothing else is read into the file: no email (unless the email is the customer code), address,
 * phone or order.
 */
class CustomerExport implements Dataset {

	public const KIND          = 'customers';
	public const BATCH         = 200;
	public const HEADER        = array( 'code', 'name', 'country', 'group' );
	public const MAX_GROUP_LEN = 80;

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Settings.
	 * @param CustomerResolver $resolver The customer_id the plugin sends.
	 */
	public function __construct( private Settings $settings, private CustomerResolver $resolver ) {}

	/**
	 * {@inheritDoc}
	 */
	public function kind(): string {
		return self::KIND;
	}

	/**
	 * {@inheritDoc}
	 */
	public function header(): array {
		return self::HEADER;
	}

	/**
	 * {@inheritDoc}
	 */
	public function duplicate_reason(): string {
		return Skip::DUPLICATE_CODE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function report_header(): array {
		return array( 'user_id', 'code', 'reason' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Candidate $candidate Skipped candidate.
	 */
	public function report_row( Candidate $candidate ): array {
		return array( (string) $candidate->id, $candidate->key, Skip::label( $candidate->reason ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $page Page.
	 */
	public function batch( int $page ): ?array {
		$users = get_users(
			array(
				'role__in'    => $this->settings->export_roles(),
				'number'      => self::BATCH,
				'paged'       => max( 1, $page ),
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'fields'      => 'all_with_meta',
				'count_total' => false,
			)
		);
		if ( ! is_array( $users ) || array() === $users ) {
			return null;
		}

		$candidates = array();
		foreach ( $users as $user ) {
			if ( is_object( $user ) && isset( $user->ID ) ) {
				$candidates[] = $this->candidate( $user );
			}
		}
		return $candidates;
	}

	/**
	 * One user as a row or a skip.
	 *
	 * @param object $user WP_User.
	 */
	public function candidate( $user ): Candidate {
		$id   = (int) $user->ID;
		$code = $this->resolver->customer_id( $id );

		if ( '' === $code ) {
			return Candidate::skip( $id, '', Skip::NO_CODE );
		}
		if ( Csv::is_unsafe_identifier( $code ) ) {
			return Candidate::skip( $id, $code, Skip::UNSAFE_CODE );
		}

		$name = self::meta_string( $id, 'billing_company' );
		if ( '' === $name ) {
			$name = trim( (string) ( $user->display_name ?? '' ) );
		}
		if ( '' === $name ) {
			return Candidate::skip( $id, $code, Skip::NO_NAME );
		}

		$group = $this->group( $user );
		if ( str_contains( $group, ',' ) || self::length( $group ) > self::MAX_GROUP_LEN ) {
			return Candidate::skip( $id, $code, Skip::BAD_GROUP );
		}

		$country = strtoupper( self::meta_string( $id, 'billing_country' ) );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$country = '';
		}

		return Candidate::row(
			$id,
			$code,
			array( Csv::protect( $code ), Csv::protect( $name ), Csv::protect( $country ), Csv::protect( $group ) ),
			'',
			$group
		);
	}

	/**
	 * The group value for a user, per the setting ('' = blank: PriceRules keeps the current group).
	 *
	 * @param object $user WP_User.
	 */
	private function group( $user ): string {
		switch ( $this->settings->export_group_source() ) {
			case Settings::EXPORT_GROUP_ROLE:
				$roles = array_values( array_map( 'strval', (array) ( $user->roles ?? array() ) ) );
				// The first of the user's roles that made them exported, else their first role.
				$exported = array_values( array_intersect( $roles, $this->settings->export_roles() ) );
				return trim( $exported[0] ?? ( $roles[0] ?? '' ) );

			case Settings::EXPORT_GROUP_META:
				$key = $this->settings->export_group_meta_key();
				return '' === $key ? '' : self::meta_string( (int) $user->ID, $key );
		}
		return '';
	}

	/**
	 * A user meta value as trimmed text ('' when not text).
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Meta key.
	 */
	private static function meta_string( int $user_id, string $key ): string {
		$value = get_user_meta( $user_id, $key, true );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Characters in a string.
	 *
	 * @param string $value Value.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}
}
