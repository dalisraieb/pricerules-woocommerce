<?php
/**
 * Order lines record the PriceRules price, admin-only.
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Unit\Order;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use PriceRules\WooCommerce\Order\OrderLineMeta;
use PriceRules\WooCommerce\Tests\Support\CartTestCase;

class OrderLineMetaTest extends CartTestCase {

	private function order_item(): object {
		return new class() {
			public array $meta = array();

			public function add_meta_data( $key, $value, $unique = false ): void {
				$this->meta[ $key ] = $value;
			}
		};
	}

	public function test_a_pricerules_line_gets_its_price_the_woocommerce_price_the_reason_and_the_time(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 8.0, 2 ) ) ) );
		$pricing           = $this->cart_pricing();
		$pricing->apply( $this->cart( array( 'a' => array( 10, 2 ) ) ) );
		$item = $this->order_item();

		( new OrderLineMeta( $pricing ) )->add_line_meta( $item, 'a', array() );

		$this->assertSame( '8', $item->meta[ OrderLineMeta::PRICE ] );
		$this->assertSame( '10', $item->meta[ OrderLineMeta::WC_PRICE ] );
		$this->assertSame( 'MOST_SPECIFIC_RULE (Contract)', $item->meta[ OrderLineMeta::REASON ] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $item->meta[ OrderLineMeta::PRICED_AT ] );
		$this->assertEqualsWithDelta( time(), strtotime( $item->meta[ OrderLineMeta::PRICED_AT ] ), 5 );
	}

	public function test_lines_without_a_pricerules_price_get_no_meta(): void {
		$this->responses[] = self::http( 200, self::resolve_body( array( self::qitem( 'BOLT-10', 10.0, 1, 'NO_RULE' ) ) ) );
		$pricing           = $this->cart_pricing();
		$pricing->apply(
			$this->cart(
				array(
					'a' => array( 10, 1 ),
					'c' => array( 12, 1 ),
				)
			)
		);
		$item = $this->order_item();

		$meta = new OrderLineMeta( $pricing );
		$meta->add_line_meta( $item, 'a', array() );
		$meta->add_line_meta( $item, 'c', array() );
		$meta->add_line_meta( $item, 'unknown', array() );

		$this->assertSame( array(), $item->meta );
	}

	public function test_guest_orders_get_no_meta(): void {
		$this->login( 0 );
		$pricing = $this->cart_pricing();
		$pricing->apply( $this->cart( array( 'a' => array( 10, 1 ) ) ) );
		$item = $this->order_item();

		( new OrderLineMeta( $pricing ) )->add_line_meta( $item, 'a', array() );

		$this->assertSame( array(), $item->meta );
	}

	public function test_meta_keys_are_hidden_from_customers(): void {
		// WooCommerce hides order item meta starting with "_" in customer views and emails; the admin order screen shows it.
		foreach ( array_keys( OrderLineMeta::labels() ) as $key ) {
			$this->assertStringStartsWith( '_pricerules_', $key );
		}
	}

	public function test_the_admin_order_screen_shows_labels_and_formatted_prices(): void {
		$meta  = new OrderLineMeta();
		$price = (object) array(
			'key'   => OrderLineMeta::PRICE,
			'value' => '8',
		);
		$other = (object) array(
			'key'   => 'Color',
			'value' => 'Red',
		);

		$this->assertSame( 'PriceRules price', $meta->display_key( '_pricerules_price', $price ) );
		$this->assertSame( '<span>€8.00</span>', $meta->display_value( '8', $price ) );
		$this->assertSame( 'Color', $meta->display_key( 'Color', $other ) );
		$this->assertSame( 'Red', $meta->display_value( 'Red', $other ) );
	}

	public function test_the_order_screen_shows_a_readable_reason_next_to_the_raw_code(): void {
		$meta = new OrderLineMeta();
		$cases = array(
			'MOST_SPECIFIC_RULE (Acme <contract>)' => 'Contract price <code>MOST_SPECIFIC_RULE (Acme &lt;contract&gt;)</code>',
			'CUSTOMER_LEVEL_RULE'                  => 'Contract price <code>CUSTOMER_LEVEL_RULE</code>',
			'CUSTOMER_GROUP_SKU_RULE (Trade)'      => 'Customer group price <code>CUSTOMER_GROUP_SKU_RULE (Trade)</code>',
			'CUSTOMER_GROUP_RULE'                  => 'Customer group price <code>CUSTOMER_GROUP_RULE</code>',
			'SKU_LEVEL_RULE (Spring sale)'         => 'Business price <code>SKU_LEVEL_RULE (Spring sale)</code>',
			'DEFAULT_RULE'                         => 'Business price <code>DEFAULT_RULE</code>',
		);
		foreach ( $cases as $stored => $expected ) {
			$reason = (object) array(
				'key'   => OrderLineMeta::REASON,
				'value' => $stored,
			);
			$this->assertSame( $expected, $meta->display_value( $stored, $reason ), $stored );
		}
		$this->assertSame( 'PriceRules reason', $meta->display_key( OrderLineMeta::REASON, (object) array( 'key' => OrderLineMeta::REASON ) ) );
	}

	public function test_wp_admin_registers_only_the_display_filters(): void {
		Actions\expectAdded( 'woocommerce_checkout_create_order_line_item' )->never();
		Filters\expectAdded( 'woocommerce_order_item_display_meta_key' )->once();
		Filters\expectAdded( 'woocommerce_order_item_display_meta_value' )->once();

		( new OrderLineMeta() )->register();
	}

	public function test_the_storefront_also_records_lines(): void {
		Actions\expectAdded( 'woocommerce_checkout_create_order_line_item' )->once();

		( new OrderLineMeta( $this->cart_pricing() ) )->register();
	}
}
