<?php
/**
 * The running state of one export: what was seen, counted and skipped.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the first row for each SKU or code, ignoring case and surrounding spaces as PriceRules
 * does, and skips the rest. Only short hashes of keys and groups are kept, so the state can be
 * stored between the batches of the preview without holding SKUs, codes or emails.
 */
final class Run {

	/**
	 * Hashes of the keys exported so far.
	 *
	 * @var array<string, true>
	 */
	private array $seen = array();

	/**
	 * Hashes of the distinct groups exported so far.
	 *
	 * @var array<string, true>
	 */
	private array $groups = array();

	/**
	 * Skipped rows per reason.
	 *
	 * @var array<string, int>
	 */
	private array $skipped = array();

	/**
	 * Rows exported.
	 *
	 * @var int
	 */
	private int $exported = 0;

	/**
	 * Check a candidate against earlier rows and count it.
	 *
	 * @param Candidate $candidate Candidate.
	 * @param string    $duplicate Reason to use when the key was already exported.
	 * @return Candidate The candidate, or the candidate skipped as a duplicate.
	 */
	public function take( Candidate $candidate, string $duplicate ): Candidate {
		if ( $candidate->is_row() ) {
			$hash = self::hash( $candidate->key );
			if ( isset( $this->seen[ $hash ] ) ) {
				$candidate = $candidate->skipped( $duplicate );
			} else {
				$this->seen[ $hash ] = true;
				++$this->exported;
				if ( '' !== trim( $candidate->group ) ) {
					$this->groups[ self::hash( $candidate->group ) ] = true;
				}
				return $candidate;
			}
		}
		$this->skipped[ $candidate->reason ] = ( $this->skipped[ $candidate->reason ] ?? 0 ) + 1;
		return $candidate;
	}

	/**
	 * Rows exported.
	 */
	public function exported(): int {
		return $this->exported;
	}

	/**
	 * Rows skipped.
	 */
	public function skipped(): int {
		return array_sum( $this->skipped );
	}

	/**
	 * Skipped rows per reason.
	 *
	 * @return array<string, int>
	 */
	public function skipped_by_reason(): array {
		return $this->skipped;
	}

	/**
	 * Distinct groups in the file (PriceRules creates the ones it doesn't know).
	 */
	public function groups(): int {
		return count( $this->groups );
	}

	/**
	 * The state, to keep between preview batches.
	 *
	 * @return array{seen: string[], groups: string[], skipped: array<string, int>, exported: int}
	 */
	public function to_array(): array {
		return array(
			'seen'     => array_keys( $this->seen ),
			'groups'   => array_keys( $this->groups ),
			'skipped'  => $this->skipped,
			'exported' => $this->exported,
		);
	}

	/**
	 * A state kept by to_array().
	 *
	 * @param mixed $data Stored state.
	 */
	public static function from_array( $data ): self {
		$run = new self();
		if ( ! is_array( $data ) ) {
			return $run;
		}
		$run->seen     = array_fill_keys( array_map( 'strval', (array) ( $data['seen'] ?? array() ) ), true );
		$run->groups   = array_fill_keys( array_map( 'strval', (array) ( $data['groups'] ?? array() ) ), true );
		$run->skipped  = array_map( 'intval', (array) ( $data['skipped'] ?? array() ) );
		$run->exported = (int) ( $data['exported'] ?? 0 );
		return $run;
	}

	/**
	 * How PriceRules compares SKUs, codes and groups: trimmed, case ignored.
	 *
	 * @param string $value Value.
	 */
	public static function normalize( string $value ): string {
		$value = trim( $value );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * A short hash of a normalized value.
	 *
	 * @param string $value Value.
	 */
	private static function hash( string $value ): string {
		return substr( hash( 'sha256', self::normalize( $value ) ), 0, 20 );
	}
}
