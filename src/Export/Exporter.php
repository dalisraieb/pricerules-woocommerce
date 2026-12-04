<?php
/**
 * Writes an export file, or counts it, batch by batch.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Export;

defined( 'ABSPATH' ) || exit;

/**
 * The same rows feed the preview counts, the CSV file and the skipped-rows report. Output goes to
 * a writer callable (the HTTP response), batch by batch: nothing is written to disk. After each
 * batch WordPress's in-memory object cache is emptied, so memory stays flat on large stores.
 */
class Exporter {

	/** Guard against a query that never runs out of pages. */
	public const MAX_PAGES = 100000;

	/**
	 * Write the import file: BOM, header, then the rows that pass.
	 *
	 * @param Dataset  $dataset Products or customers.
	 * @param callable $write   Receives each chunk of CSV text.
	 */
	public function write_file( Dataset $dataset, callable $write ): Run {
		$write( Csv::BOM . Csv::line( $dataset->header() ) );
		return $this->walk(
			$dataset,
			static fn( Candidate $candidate ): string => $candidate->is_row() ? Csv::line( $candidate->row ) : '',
			$write
		);
	}

	/**
	 * Write the skipped-rows report (for the owner, not for import).
	 *
	 * @param Dataset  $dataset Products or customers.
	 * @param callable $write   Receives each chunk of CSV text.
	 */
	public function write_report( Dataset $dataset, callable $write ): Run {
		$write( Csv::BOM . Csv::line( $dataset->report_header() ) );
		return $this->walk(
			$dataset,
			static function ( Candidate $candidate ) use ( $dataset ): string {
				return $candidate->is_row() ? '' : Csv::line( array_map( array( Csv::class, 'protect' ), $dataset->report_row( $candidate ) ) );
			},
			$write
		);
	}

	/**
	 * Count batches from $page on until the time budget is spent (preview, one AJAX request).
	 *
	 * @param Dataset $dataset Products or customers.
	 * @param Run     $run     State so far.
	 * @param int     $start   First page to read.
	 * @param float   $seconds Time budget.
	 * @return int The next page to read, or 0 when everything was read.
	 */
	public function count( Dataset $dataset, Run $run, int $start, float $seconds ): int {
		$deadline = microtime( true ) + $seconds;
		for ( $page = max( 1, $start ); $page <= self::MAX_PAGES; ++$page ) {
			$batch = $dataset->batch( $page );
			if ( null === $batch ) {
				return 0;
			}
			foreach ( $batch as $candidate ) {
				$run->take( $candidate, $dataset->duplicate_reason() );
			}
			self::free_memory();
			if ( microtime( true ) >= $deadline ) {
				return $page + 1;
			}
		}
		return 0;
	}

	/**
	 * Read every batch, write what $line makes of each candidate.
	 *
	 * @param Dataset  $dataset Dataset.
	 * @param callable $line    fn( Candidate ): string.
	 * @param callable $write   Writer.
	 */
	private function walk( Dataset $dataset, callable $line, callable $write ): Run {
		$run = new Run();
		for ( $page = 1; $page <= self::MAX_PAGES; ++$page ) {
			$batch = $dataset->batch( $page );
			if ( null === $batch ) {
				break;
			}
			$chunk = '';
			foreach ( $batch as $candidate ) {
				$chunk .= $line( $run->take( $candidate, $dataset->duplicate_reason() ) );
			}
			if ( '' !== $chunk ) {
				$write( $chunk );
			}
			self::free_memory();
		}
		return $run;
	}

	/**
	 * Empty the in-memory object cache (products, users and their meta loaded for the batch).
	 * A persistent object cache keeps its data; only this request's copy is dropped.
	 */
	public static function free_memory(): void {
		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
