<?php
/**
 * WordPress user → PriceRules customer_id.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Customer;

use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a logged-in user to the customer_id sent to PriceRules.
 */
class CustomerResolver {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * The customer_id for a user, or '' when the user can't be mapped (then no PriceRules price).
	 *
	 * @param int $user_id WordPress user ID (0 = guest).
	 */
	public function customer_id( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		switch ( $this->settings->customer_mapping() ) {
			case Settings::MAPPING_USER_META:
				$value = get_user_meta( $user_id, $this->settings->customer_meta_key(), true );
				$id    = is_scalar( $value ) ? trim( (string) $value ) : '';
				break;

			case Settings::MAPPING_EMAIL:
				$user = get_userdata( $user_id );
				$id   = $user ? trim( (string) $user->user_email ) : '';
				break;

			default:
				$id = (string) $user_id;
		}

		/**
		 * Filters the PriceRules customer_id for a user. Return '' for no PriceRules price.
		 *
		 * @param string $id      The customer_id.
		 * @param int    $user_id The WordPress user ID.
		 */
		$id = apply_filters( 'pricerules_wc_customer_id', $id, $user_id );

		return is_string( $id ) ? trim( $id ) : '';
	}
}
