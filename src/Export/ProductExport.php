<?php
/**
 * The products.csv file: sku,name,base_price,category,group.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * One row per published simple product and per enabled variation of a published variable
 * product, each with its own SKU. The variable parent is never a row (it is not what is sold).
 *
 * - base_price: the stored regular price (never the sale price, never the display format).
 * - category: the product's first category name (a variation uses its parent's categories).
 * - group: always blank, so PriceRules keeps the product's current group. Groups are never made
 *   from categories: every unknown group would be created, and the Free plan allows 5.
 */
class ProductExport implements Dataset {

	public const KIND   = 'products';
	public const BATCH  = 100;
	public const HEADER = array( 'sku', 'name', 'base_price', 'category', 'group' );

	/**
	 * Category names by term ID.
	 *
	 * @var array<int, string>
	 */
	private array $category_names = array();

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
		return Skip::DUPLICATE_SKU;
	}

	/**
	 * {@inheritDoc}
	 */
	public function report_header(): array {
		return array( 'product_id', 'sku', 'name', 'reason' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Candidate $candidate Skipped candidate.
	 */
	public function report_row( Candidate $candidate ): array {
		return array( (string) $candidate->id, $candidate->key, $candidate->label, Skip::label( $candidate->reason ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $page Page.
	 */
	public function batch( int $page ): ?array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return null;
		}
		$products = wc_get_products(
			array(
				'type'    => array( 'simple', 'variation' ),
				'status'  => array( 'publish' ),
				'limit'   => self::BATCH,
				'page'    => max( 1, $page ),
				'orderby' => 'ID',
				'order'   => 'ASC',
				'return'  => 'objects',
			)
		);
		if ( ! is_array( $products ) || array() === $products ) {
			return null;
		}

		$parents    = array();
		$candidates = array();
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) ) {
				continue;
			}
			$parent_id = $this->is_variation( $product ) ? (int) $product->get_parent_id() : 0;
			if ( $parent_id > 0 ) {
				// A variation is only sold while its variable product is published.
				$parents[ $parent_id ] ??= get_post_status( $parent_id );
				if ( 'publish' !== $parents[ $parent_id ] ) {
					continue;
				}
			}
			$candidates[] = $this->candidate( $product, $parent_id );
		}
		return $candidates;
	}

	/**
	 * One product as a row or a skip.
	 *
	 * @param object $product   WC_Product (simple or variation).
	 * @param int    $parent_id Parent ID for a variation, else 0.
	 */
	public function candidate( $product, int $parent_id = 0 ): Candidate {
		$id   = (int) $product->get_id();
		$sku  = (string) $product->get_sku( 'edit' );
		$name = trim( (string) $product->get_name( 'edit' ) );

		if ( '' === trim( $sku ) ) {
			return Candidate::skip( $id, '', Skip::NO_SKU, $name );
		}
		if ( Csv::is_unsafe_identifier( $sku ) ) {
			return Candidate::skip( $id, $sku, Skip::UNSAFE_SKU, $name );
		}

		list( $status, $base_price ) = BasePrice::from_stored( $product->get_regular_price( 'edit' ) );
		$price_reasons               = array(
			BasePrice::MISSING   => Skip::NO_PRICE,
			BasePrice::NOT_PLAIN => Skip::PRICE_NOT_PLAIN,
			BasePrice::NEGATIVE  => Skip::PRICE_NEGATIVE,
			BasePrice::TOO_LARGE => Skip::PRICE_TOO_LARGE,
		);
		if ( isset( $price_reasons[ $status ] ) ) {
			return Candidate::skip( $id, $sku, $price_reasons[ $status ], $name );
		}

		return Candidate::row(
			$id,
			$sku,
			array(
				Csv::protect( $sku ),
				Csv::protect( '' !== $name ? $name : trim( $sku ) ),
				$base_price,
				Csv::protect( $this->first_category( $product, $parent_id ) ),
				'',
			),
			$name
		);
	}

	/**
	 * Whether a product is a variation.
	 *
	 * @param object $product Product.
	 */
	private function is_variation( $product ): bool {
		return method_exists( $product, 'is_type' ) ? (bool) $product->is_type( 'variation' ) : false;
	}

	/**
	 * The first category name, as WooCommerce lists them (by name), or ''.
	 *
	 * @param object $product   Product.
	 * @param int    $parent_id Parent ID for a variation, else 0.
	 */
	private function first_category( $product, int $parent_id ): string {
		if ( $parent_id > 0 ) {
			$ids = function_exists( 'wc_get_product_term_ids' ) ? wc_get_product_term_ids( $parent_id, 'product_cat' ) : array();
		} else {
			$ids = method_exists( $product, 'get_category_ids' ) ? $product->get_category_ids( 'edit' ) : array();
		}
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( array() === $ids ) {
			return '';
		}
		$id = $ids[0];
		if ( ! isset( $this->category_names[ $id ] ) ) {
			$term                        = get_term( $id, 'product_cat' );
			$name                        = is_object( $term ) && isset( $term->name ) ? (string) $term->name : '';
			$this->category_names[ $id ] = trim( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
		}
		return $this->category_names[ $id ];
	}
}
