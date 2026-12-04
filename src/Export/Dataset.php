<?php
/**
 * A file to export: products.csv or customers.csv.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the store in batches. Read-only: nothing is written to products or users.
 */
interface Dataset {

	/**
	 * "products" or "customers".
	 */
	public function kind(): string;

	/**
	 * The CSV header.
	 *
	 * @return string[]
	 */
	public function header(): array;

	/**
	 * The skip reason for a repeated SKU or code.
	 */
	public function duplicate_reason(): string;

	/**
	 * The skipped-rows report header.
	 *
	 * @return string[]
	 */
	public function report_header(): array;

	/**
	 * A skipped candidate as a report row.
	 *
	 * @param Candidate $candidate Skipped candidate.
	 * @return string[]
	 */
	public function report_row( Candidate $candidate ): array;

	/**
	 * One batch (page counts from 1). null means there is nothing more; an empty array only means
	 * nothing in this batch could be exported or reported.
	 *
	 * @param int $page Page.
	 * @return Candidate[]|null
	 */
	public function batch( int $page ): ?array;
}
