<?php
/**
 * Records PriceRules prices on order lines.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Order;

use PriceRules\WooCommerce\Cart\CartPricing;

defined( 'ABSPATH' ) || exit;

/**
 * When an order line is created from a cart line priced by PriceRules, store on the order line
 * (never on the product) the PriceRules price, WooCommerce's price, the reason and the time.
 *
 * The keys start with "_": WooCommerce hides them from customers (emails, thank-you page, My
 * account) and shows them on the admin order screen, where they get readable labels here.
 * Written through the order item CRUD API, so it works with HPOS.
 */
class OrderLineMeta {

	public const PRICE     = '_pricerules_price';
	public const WC_PRICE  = '_pricerules_wc_price';
	public const REASON    = '_pricerules_reason';
	public const PRICED_AT = '_pricerules_priced_at';

	/**
	 * Constructor.
	 *
	 * @param CartPricing|null $cart Cart pricing (null in wp-admin, where only labels are needed).
	 */
	public function __construct( private ?CartPricing $cart = null ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		if ( null !== $this->cart ) {
			add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_line_meta' ), 10, 3 );
		}
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'display_key' ), 10, 2 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'display_value' ), 10, 2 );
	}

	/**
	 * On woocommerce_checkout_create_order_line_item.
	 *
	 * @param \WC_Order_Item_Product $item          The new order line.
	 * @param string                 $cart_item_key Its cart item key.
	 * @param array<string, mixed>   $values        The cart item (unused).
	 */
	public function add_line_meta( $item, $cart_item_key, $values = array() ): void {
		unset( $values );
		if ( null === $this->cart || ! is_object( $item ) ) {
			return;
		}
		$line = $this->cart->line( (string) $cart_item_key );
		if ( null === $line || null === $line['quote'] ) {
			return;
		}

		$reason = $line['quote']->match_reason;
		if ( null !== $line['quote']->rule_name && '' !== $line['quote']->rule_name ) {
			$reason .= ' (' . $line['quote']->rule_name . ')';
		}

		$item->add_meta_data( self::PRICE, $line['price'], true );
		$item->add_meta_data( self::WC_PRICE, $line['wc_price'], true );
		$item->add_meta_data( self::REASON, $reason, true );
		$item->add_meta_data( self::PRICED_AT, gmdate( 'Y-m-d\TH:i:s\Z' ), true );
	}

	/**
	 * Readable labels on the admin order screen.
	 *
	 * @param string $display_key Key shown.
	 * @param object $meta        Meta (key, value).
	 */
	public function display_key( $display_key, $meta ) {
		$labels = self::labels();
		$key    = is_object( $meta ) && isset( $meta->key ) ? (string) $meta->key : '';
		return $labels[ $key ] ?? $display_key;
	}

	/**
	 * Prices formatted on the admin order screen.
	 *
	 * @param string $display_value Value shown.
	 * @param object $meta          Meta (key, value).
	 */
	public function display_value( $display_value, $meta ) {
		$key = is_object( $meta ) && isset( $meta->key ) ? (string) $meta->key : '';
		if ( in_array( $key, array( self::PRICE, self::WC_PRICE ), true ) && is_numeric( $meta->value ) && function_exists( 'wc_price' ) ) {
			return wc_price( (float) $meta->value );
		}
		if ( self::REASON === $key && is_scalar( $meta->value ) && '' !== (string) $meta->value ) {
			// The readable label first, the stored value (match_reason and rule name) unchanged beside it.
			$raw = (string) $meta->value;
			return esc_html( self::reason_label( $raw ) ) . ' <code>' . esc_html( $raw ) . '</code>';
		}
		return $display_value;
	}

	/**
	 * A readable label for the stored reason ("MOST_SPECIFIC_RULE (Rule name)"), for shop staff.
	 *
	 * @param string $reason Stored reason: the match_reason, optionally followed by the rule name.
	 */
	public static function reason_label( string $reason ): string {
		$code = strtok( trim( $reason ), ' ' );
		switch ( $code ) {
			case 'MOST_SPECIFIC_RULE':
			case 'CUSTOMER_PRODUCT_GROUP_RULE':
			case 'CUSTOMER_LEVEL_RULE':
				return __( 'Contract price', 'pricerules-for-woocommerce' );
			case 'CUSTOMER_GROUP_SKU_RULE':
			case 'CUSTOMER_GROUP_PRODUCT_GROUP_RULE':
			case 'CUSTOMER_GROUP_RULE':
				return __( 'Customer group price', 'pricerules-for-woocommerce' );
			default:
				return __( 'Business price', 'pricerules-for-woocommerce' );
		}
	}

	/**
	 * Meta key => label.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::PRICE     => __( 'PriceRules price', 'pricerules-for-woocommerce' ),
			self::WC_PRICE  => __( 'WooCommerce price', 'pricerules-for-woocommerce' ),
			self::REASON    => __( 'PriceRules reason', 'pricerules-for-woocommerce' ),
			self::PRICED_AT => __( 'Priced at (UTC)', 'pricerules-for-woocommerce' ),
		);
	}
}
