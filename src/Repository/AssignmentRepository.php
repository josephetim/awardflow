<?php
/**
 * Assignment storage.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Domain\Assignment;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\PostType;
use wpdb;

/**
 * All SQL for the assignments table.
 */
final class AssignmentRepository {

	private const COLUMNS = 'a.id, a.entry_id, a.judge_id, a.category_id, a.status, a.assigned_at, a.submitted_at';

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * Assigns a judge to an entry, and returns the new assignment ID.
	 *
	 * Uses INSERT IGNORE, so if the judge is already on the entry, nothing
	 * changes and 0 is returned. The unique key on (entry_id, judge_id) makes
	 * this safe even when two requests assign at the same moment.
	 *
	 * @param int $entry_id    Entry post ID.
	 * @param int $judge_id    Judge user ID.
	 * @param int $category_id Category post ID, stored again here for fast progress queries.
	 * @param int $assigned_by User who made the assignment.
	 */
	public function create( int $entry_id, int $judge_id, int $category_id, int $assigned_by ): int {
		$wpdb     = $this->wpdb;
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (entry_id, judge_id, category_id, status, assigned_by, assigned_at) VALUES (%d, %d, %d, %s, %d, %s)',
				$this->tables->assignments(),
				$entry_id,
				$judge_id,
				$category_id,
				AssignmentStatus::Assigned->value,
				$assigned_by,
				current_time( 'mysql', true )
			) ?? ''
		);

		return 1 === $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Loads one assignment.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	public function find( int $assignment_id ): ?Assignment {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i a WHERE a.id = %d', $this->tables->assignments(), $assignment_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a fixed column list.
			ARRAY_A
		);

		return is_array( $row ) ? Assignment::from_row( $row ) : null;
	}

	/**
	 * A judge's assignments, oldest category first. Served by the (judge_id, status) index.
	 *
	 * @param int $judge_id Judge user ID.
	 * @return list<Assignment>
	 */
	public function for_judge( int $judge_id ): array {
		$wpdb = $this->wpdb;

		return $this->hydrate(
			$wpdb->get_results(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i a WHERE a.judge_id = %d ORDER BY a.category_id, a.entry_id', $this->tables->assignments(), $judge_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a fixed column list.
				ARRAY_A
			)
		);
	}

	/**
	 * Every assignment for one entry. Served by the (entry_id, judge_id) unique key.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return list<Assignment>
	 */
	public function for_entry( int $entry_id ): array {
		$wpdb = $this->wpdb;

		return $this->hydrate(
			$wpdb->get_results(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i a WHERE a.entry_id = %d ORDER BY a.id', $this->tables->assignments(), $entry_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a fixed column list.
				ARRAY_A
			)
		);
	}

	/**
	 * Every assignment in a category. Served by the (category_id, status) index.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<Assignment>
	 */
	public function for_category( int $category_id ): array {
		$wpdb = $this->wpdb;

		return $this->hydrate(
			$wpdb->get_results(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i a WHERE a.category_id = %d ORDER BY a.entry_id, a.id', $this->tables->assignments(), $category_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a fixed column list.
				ARRAY_A
			)
		);
	}

	/**
	 * Changes an assignment's status, and records the submission time when submitting.
	 *
	 * @param int              $assignment_id Assignment ID.
	 * @param AssignmentStatus $status        New status.
	 * @param string|null      $reason        Conflict reason, kept only for conflicts.
	 */
	public function set_status( int $assignment_id, AssignmentStatus $status, ?string $reason = null ): void {
		$data = array(
			'status'          => $status->value,
			'conflict_reason' => AssignmentStatus::Conflicted === $status ? $reason : null,
		);

		if ( AssignmentStatus::Submitted === $status ) {
			$data['submitted_at'] = current_time( 'mysql', true );
		}

		$this->wpdb->update( $this->tables->assignments(), $data, array( 'id' => $assignment_id ), null, array( '%d' ) );
	}

	/**
	 * The reason a judge gave for a conflict, if any.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	public function conflict_reason( int $assignment_id ): ?string {
		$wpdb   = $this->wpdb;
		$reason = $wpdb->get_var( $wpdb->prepare( 'SELECT conflict_reason FROM %i WHERE id = %d', $this->tables->assignments(), $assignment_id ) );

		return null === $reason ? null : (string) $reason;
	}

	/**
	 * Removes an assignment.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	public function delete( int $assignment_id ): void {
		$this->wpdb->delete( $this->tables->assignments(), array( 'id' => $assignment_id ), array( '%d' ) );
	}

	/**
	 * Whether the judge has an assignment to the entry that is not conflicted.
	 *
	 * Served by the unique key on (entry_id, judge_id).
	 *
	 * @param int $entry_id Entry post ID.
	 * @param int $judge_id Judge user ID.
	 */
	public function has_active_assignment( int $entry_id, int $judge_id ): bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE entry_id = %d AND judge_id = %d AND status <> %s LIMIT 1',
				$this->tables->assignments(),
				$entry_id,
				$judge_id,
				AssignmentStatus::Conflicted->value
			)
		);

		return null !== $found;
	}

	/**
	 * Assignment counts per status in a category, per judge. Served by the (category_id, status) index.
	 *
	 * @param int $category_id Category post ID.
	 * @return array<int, array<string, int>> Counts by status, keyed by judge ID.
	 */
	public function judge_counts( int $category_id ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT judge_id, status, COUNT(*) AS total FROM %i WHERE category_id = %d GROUP BY judge_id, status',
				$this->tables->assignments(),
				$category_id
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['judge_id'] ][ (string) $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Active and submitted judges for each of several entries, for the entries list.
	 *
	 * @param array<int, int> $entry_ids Entry post IDs.
	 * @return array<int, array{active: int, submitted: int}> Keyed by entry ID.
	 */
	public function counts_for_entries( array $entry_ids ): array {
		$entry_ids = array_values( array_filter( array_map( 'intval', $entry_ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( array() === $entry_ids ) {
			return array();
		}

		$wpdb         = $this->wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds %d only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT entry_id, SUM(status <> %s) AS active, SUM(status = %s) AS submitted FROM %i WHERE entry_id IN ({$placeholders}) GROUP BY entry_id",
				array_merge( array( AssignmentStatus::Conflicted->value, AssignmentStatus::Submitted->value, $this->tables->assignments() ), $entry_ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['entry_id'] ] = array(
				'active'    => (int) $row['active'],
				'submitted' => (int) $row['submitted'],
			);
		}

		return $counts;
	}

	/**
	 * Assignment counts per status for every category, for the progress screen.
	 *
	 * @return array<int, array<string, int>> Counts by status, keyed by category ID.
	 */
	public function category_counts(): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.category_id, a.status, COUNT(*) AS total FROM %i a INNER JOIN %i p ON p.ID = a.category_id AND p.post_type = %s GROUP BY a.category_id, a.status',
				$this->tables->assignments(),
				$wpdb->posts,
				PostType::Category->value
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['category_id'] ][ (string) $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Turns rows into assignments.
	 *
	 * @param mixed $rows Rows from get_results().
	 * @return list<Assignment>
	 */
	private function hydrate( mixed $rows ): array {
		$assignments = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$assignments[] = Assignment::from_row( $row );
			}
		}

		return $assignments;
	}
}
