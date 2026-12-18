<?php
/**
 * Results and scores CSV exports.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Domain\Criterion;
use AwardFlow\Domain\CsvCell;
use AwardFlow\Domain\EntryResult;

/**
 * Writes results and individual scores as CSV, with every cell protected against formula injection.
 */
final class ResultsCsv {

	/**
	 * Writes a category's ranked results, one row per entry.
	 *
	 * @param resource                                                         $handle   Writable stream.
	 * @param array<int, EntryResult>                                          $results  Results, in order.
	 * @param array<int, Criterion>                                            $criteria The category's criteria.
	 * @param array<int, array{name: string, company: string, status: string}> $entries  Entry details keyed by entry ID.
	 */
	public static function write_results( $handle, array $results, array $criteria, array $entries ): void {
		$headings = array(
			__( 'Rank', 'awardflow' ),
			__( 'Entry ID', 'awardflow' ),
			__( 'Nominee name', 'awardflow' ),
			__( 'Nominee company', 'awardflow' ),
			__( 'Status', 'awardflow' ),
			__( 'Score', 'awardflow' ),
			__( 'Raw score', 'awardflow' ),
			__( 'Judges', 'awardflow' ),
			__( 'Standard deviation', 'awardflow' ),
			__( 'Note', 'awardflow' ),
		);

		foreach ( $criteria as $criterion ) {
			/* translators: %s: criterion name. */
			$headings[] = sprintf( __( '%s (average %%)', 'awardflow' ), $criterion->label );
		}

		self::start( $handle, $headings );

		foreach ( $results as $result ) {
			$entry = $entries[ $result->entry_id ] ?? array(
				'name'    => '',
				'company' => '',
				'status'  => '',
			);
			$row   = array(
				null !== $result->rank ? $result->rank : '',
				$result->entry_id,
				$entry['name'],
				$entry['company'],
				$entry['status'],
				self::number( $result->score ),
				self::number( $result->raw_score ),
				$result->judges,
				self::number( $result->std_dev ),
				self::note( $result ),
			);

			foreach ( $criteria as $criterion ) {
				$row[] = self::number( $result->criteria[ $criterion->id ] ?? null );
			}

			self::line( $handle, $row );
		}
	}

	/**
	 * Writes every individual score, for audit. Rows are written as they're read, so memory use stays flat.
	 *
	 * @param resource                                                                                                                                                          $handle     Writable stream.
	 * @param iterable<array{id: int, entry_id: int, judge_id: int, criterion: string, max_score: int, score: int, comment: string, status: string, submitted_at: string|null}> $rows       Score rows.
	 * @param callable(int): string                                                                                                                                             $entry_name Nominee name for an entry ID.
	 * @param callable(int): string                                                                                                                                             $judge_name Display name for a judge ID.
	 */
	public static function write_scores( $handle, iterable $rows, callable $entry_name, callable $judge_name ): void {
		self::start(
			$handle,
			array(
				__( 'Entry ID', 'awardflow' ),
				__( 'Nominee name', 'awardflow' ),
				__( 'Judge', 'awardflow' ),
				__( 'Criterion', 'awardflow' ),
				__( 'Score', 'awardflow' ),
				__( 'Maximum', 'awardflow' ),
				__( 'Comment', 'awardflow' ),
				__( 'Assignment status', 'awardflow' ),
				__( 'Submitted (UTC)', 'awardflow' ),
			)
		);

		$count = 0;
		foreach ( $rows as $row ) {
			self::line(
				$handle,
				array(
					$row['entry_id'],
					$entry_name( $row['entry_id'] ),
					$judge_name( $row['judge_id'] ),
					$row['criterion'],
					$row['score'],
					$row['max_score'],
					$row['comment'],
					$row['status'],
					$row['submitted_at'],
				)
			);

			// Hand finished rows to the web server regularly instead of holding them all in its buffer.
			++$count;
			if ( 0 === $count % 500 ) {
				fflush( $handle );
			}
		}
	}

	/**
	 * Writes the byte order mark and the heading row.
	 *
	 * @param resource           $handle   Writable stream.
	 * @param array<int, string> $headings Column headings.
	 */
	private static function start( $handle, array $headings ): void {
		// A byte order mark, so spreadsheet programs read names with accents correctly.
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing to an output stream.
		self::line( $handle, $headings );
	}

	/**
	 * Writes one row with every cell made safe.
	 *
	 * @param resource                               $handle Writable stream.
	 * @param array<int, string|int|float|bool|null> $row    Cells.
	 */
	private static function line( $handle, array $row ): void {
		fputcsv( $handle, CsvCell::row( $row ), ',', '"', '' );
	}

	/**
	 * A number with two decimals and a dot, whatever the site's locale, or an empty cell.
	 *
	 * @param float|null $value Number.
	 */
	private static function number( ?float $value ): string {
		return null === $value ? '' : number_format( $value, 2, '.', '' );
	}

	/**
	 * Why an entry isn't simply ranked.
	 *
	 * @param EntryResult $result Result.
	 */
	private static function note( EntryResult $result ): string {
		if ( $result->incomplete ) {
			return __( 'Incomplete: not enough judges have submitted', 'awardflow' );
		}

		return $result->tied ? __( 'Tied: needs a manager decision', 'awardflow' ) : '';
	}
}
