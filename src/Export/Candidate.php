<?php
/**
 * One product or customer, before the duplicate check.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Either a CSV row or a skip reason, plus what the skipped-rows report shows.
 */
final class Candidate {

	/**
	 * Constructor.
	 *
	 * @param int                $id     Product or user ID.
	 * @param string             $key    SKU or customer code (duplicates are checked on it).
	 * @param array<int, string> $row    CSV values ([] when skipped).
	 * @param string             $reason Skip reason ('' when exported).
	 * @param string             $label  Name shown in the report.
	 * @param string             $group  Group value ('' = none), counted to warn about the plan's group limit.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $key,
		public readonly array $row,
		public readonly string $reason,
		public readonly string $label,
		public readonly string $group
	) {}

	/**
	 * A row to export.
	 *
	 * @param int                $id    ID.
	 * @param string             $key   SKU or code.
	 * @param array<int, string> $row   CSV values.
	 * @param string             $label Name.
	 * @param string             $group Group.
	 */
	public static function row( int $id, string $key, array $row, string $label, string $group = '' ): self {
		return new self( $id, $key, $row, '', $label, $group );
	}

	/**
	 * A skipped product or customer.
	 *
	 * @param int    $id     ID.
	 * @param string $key    SKU or code ('' when there is none).
	 * @param string $reason Skip reason.
	 * @param string $label  Name.
	 */
	public static function skip( int $id, string $key, string $reason, string $label = '' ): self {
		return new self( $id, $key, array(), $reason, $label, '' );
	}

	/**
	 * Whether it is exported (so far: duplicates are checked later).
	 */
	public function is_row(): bool {
		return '' === $this->reason;
	}

	/**
	 * The same, skipped for a reason.
	 *
	 * @param string $reason Skip reason.
	 */
	public function skipped( string $reason ): self {
		return new self( $this->id, $this->key, array(), $reason, $this->label, '' );
	}
}
