<?php
/**
 * Keeps an active WooCommerce sale price when it is lower than the PriceRules price.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Pricing;

use PriceRules\WooCommerce\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * A customer with a PriceRules price must never pay more than the sale price every guest sees.
 * When the product is on sale in WooCommerce and the sale price is lower, the WooCommerce price
 * stays and a note is logged (once per product and price per request).
 */
class SalePriceGuard {

	/**
	 * Notes already logged in this request.
	 *
	 * @var array<string, true>
	 */
	private array $logged = array();

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Whether WooCommerce's active sale price is lower than the PriceRules price (then keep WooCommerce's).
	 *
	 * Reads the stored values ('edit' context), so no price filter runs.
	 *
	 * @param \WC_Product $product          Product.
	 * @param string      $pricerules_price The PriceRules unit price.
	 */
	public function sale_is_lower( $product, string $pricerules_price ): bool {
		if ( ! is_object( $product ) || ! $product->is_on_sale( 'edit' ) ) {
			return false;
		}
		$sale = $product->get_sale_price( 'edit' );
		if ( ! is_numeric( $sale ) || round( (float) $sale, 4 ) >= round( (float) $pricerules_price, 4 ) ) {
			return false;
		}

		$note = $product->get_id() . '|' . $sale . '|' . $pricerules_price;
		if ( ! isset( $this->logged[ $note ] ) ) {
			$this->logged[ $note ] = true;
			$this->logger->info(
				'WooCommerce sale price is lower than the PriceRules price; the sale price is kept.',
				array(
					'product_id'       => $product->get_id(),
					'sale_price'       => (string) $sale,
					'pricerules_price' => $pricerules_price,
				)
			);
		}
		return true;
	}
}
