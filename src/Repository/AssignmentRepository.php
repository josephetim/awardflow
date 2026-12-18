<?php
/**
 * Judge assignments.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Install\Tables;
use wpdb;

/**
 * All SQL for the assignments table.
 */
final class AssignmentRepository {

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
	 * @param int $entry_id    Entry post ID.
	 * @param int $judge_id    Judge user ID.
	 * @param int $category_id Category post ID, stored again here for fast progress queries.
	 * @param int $assigned_by User who made the assignment.
	 * @return int 0 if the row could not be inserted, for example because it already exists.
	 */
	public function create( int $entry_id, int $judge_id, int $category_id, int $assigned_by ): int {
		$inserted = $this->wpdb->insert(
			$this->tables->assignments(),
			array(
				'entry_id'    => $entry_id,
				'judge_id'    => $judge_id,
				'category_id' => $category_id,
				'status'      => AssignmentStatus::Assigned->value,
				'assigned_by' => $assigned_by,
				'assigned_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s', '%d', '%s' )
		);

		return false === $inserted ? 0 : (int) $this->wpdb->insert_id;
	}

	/**
	 * Changes an assignment's status.
	 *
	 * @param int              $assignment_id Assignment ID.
	 * @param AssignmentStatus $status        New status.
	 */
	public function set_status( int $assignment_id, AssignmentStatus $status ): void {
		$this->wpdb->update(
			$this->tables->assignments(),
			array( 'status' => $status->value ),
			array( 'id' => $assignment_id ),
			array( '%s' ),
			array( '%d' )
		);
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
}
