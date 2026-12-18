<?php
/**
 * Score storage.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Domain\Assignment;
use AwardFlow\Install\Tables;
use wpdb;

/**
 * All SQL for the scores table.
 */
final class ScoreRepository {

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * Saves scores for an assignment in one statement.
	 *
	 * INSERT … ON DUPLICATE KEY UPDATE, on the (assignment_id, criterion_id)
	 * unique key, so saving a draft twice updates the same rows.
	 *
	 * @param Assignment         $assignment The assignment.
	 * @param array<int, int>    $scores     Scores keyed by criterion ID.
	 * @param array<int, string> $comments   Comments keyed by criterion ID.
	 */
	public function save( Assignment $assignment, array $scores, array $comments ): void {
		if ( array() === $scores ) {
			return;
		}

		$wpdb   = $this->wpdb;
		$now    = current_time( 'mysql', true );
		$values = array();
		$args   = array( $this->tables->scores() );

		foreach ( $scores as $criterion_id => $score ) {
			$values[] = '(%d, %d, %d, %d, %d, %s, %s, %s)';
			array_push( $args, $assignment->id, $assignment->entry_id, $assignment->judge_id, $criterion_id, $score, $comments[ $criterion_id ] ?? '', $now, $now );
		}

		// $values holds placeholders only.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (assignment_id, entry_id, judge_id, criterion_id, score, comment, created_at, updated_at) VALUES ' . implode( ', ', $values ) . '
				ON DUPLICATE KEY UPDATE score = VALUES(score), comment = VALUES(comment), updated_at = VALUES(updated_at)',
				$args
			) ?? ''
		);
		// phpcs:enable
	}

	/**
	 * Scores and comments for an assignment.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @return array<int, array{score: int, comment: string}> Keyed by criterion ID.
	 */
	public function for_assignment( int $assignment_id ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT criterion_id, score, comment FROM %i WHERE assignment_id = %d', $this->tables->scores(), $assignment_id ),
			ARRAY_A
		);

		$scores = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$scores[ (int) $row['criterion_id'] ] = array(
				'score'   => (int) $row['score'],
				'comment' => (string) $row['comment'],
			);
		}

		return $scores;
	}

	/**
	 * Deletes an assignment's scores, for example after a conflict is declared.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	public function delete_for_assignment( int $assignment_id ): void {
		$this->wpdb->delete( $this->tables->scores(), array( 'assignment_id' => $assignment_id ), array( '%d' ) );
	}

	/**
	 * Whether any score exists for the category's entries, which locks its criteria.
	 *
	 * @param int $category_id Category post ID.
	 */
	public function category_has_scores( int $category_id ): bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i s INNER JOIN %i a ON a.id = s.assignment_id WHERE a.category_id = %d LIMIT 1',
				$this->tables->scores(),
				$this->tables->assignments(),
				$category_id
			)
		);

		return null !== $found;
	}
}
