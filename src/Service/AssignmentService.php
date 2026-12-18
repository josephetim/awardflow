<?php
/**
 * Assigning judges.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Domain\LoadBalancer;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Repository\ScoreRepository;
use WP_Error;
use WP_Post;

/**
 * Assigns judges to entries: one at a time, or balanced across a category's judge pool.
 */
final class AssignmentService {

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentRepository  $assignments Assignment storage.
	 * @param ScoreRepository       $scores      Score storage.
	 * @param EntryRepository       $entries     Entry storage.
	 * @param CategorySettingsStore $settings    Category settings.
	 * @param JudgePool             $pool        Judge pools.
	 * @param AuditLogger           $audit       Audit log.
	 */
	public function __construct(
		private readonly AssignmentRepository $assignments,
		private readonly ScoreRepository $scores,
		private readonly EntryRepository $entries,
		private readonly CategorySettingsStore $settings,
		private readonly JudgePool $pool,
		private readonly AuditLogger $audit,
	) {}

	/**
	 * Assigns one judge to one entry.
	 *
	 * @param int $entry_id Entry post ID.
	 * @param int $judge_id Judge user ID.
	 * @return int|WP_Error The new assignment ID.
	 */
	public function assign( int $entry_id, int $judge_id ): int|WP_Error {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			return self::forbidden();
		}

		$entry = $this->judgeable_entry( $entry_id );

		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		if ( $judge_id < 1 || ! user_can( $judge_id, Capabilities::JUDGE_ENTRIES ) ) {
			return new WP_Error( 'awardflow_not_a_judge', __( 'That user cannot judge entries.', 'awardflow' ), array( 'status' => 400 ) );
		}

		$assignment_id = $this->assignments->create( $entry->ID, $judge_id, $entry->post_parent, get_current_user_id() );

		if ( 0 === $assignment_id ) {
			return new WP_Error( 'awardflow_already_assigned', __( 'That judge is already assigned to this entry.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$this->assigned( $assignment_id, $entry->ID, $judge_id );

		return $assignment_id;
	}

	/**
	 * Removes an assignment that hasn't been submitted, with any draft scores.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @return true|WP_Error
	 */
	public function unassign( int $assignment_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			return self::forbidden();
		}

		$assignment = $this->assignments->find( $assignment_id );

		if ( null === $assignment ) {
			return new WP_Error( 'awardflow_assignment_not_found', __( 'Assignment not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		if ( AssignmentStatus::Submitted === $assignment->status ) {
			return new WP_Error( 'awardflow_scores_locked', __( 'This judge has submitted scores. Reopen the assignment instead of removing it.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$this->scores->delete_for_assignment( $assignment->id );
		$this->assignments->delete( $assignment->id );
		$this->audit->log(
			'assignment.removed',
			'entry',
			$assignment->entry_id,
			array(
				'assignment_id' => $assignment->id,
				'judge_id'      => $assignment->judge_id,
			)
		);

		return true;
	}

	/**
	 * Gives every judgeable entry in a category enough judges, spreading the work evenly.
	 *
	 * Running it twice changes nothing the second time. Judges who declared a
	 * conflict on an entry are never picked for it again, and a conflicted
	 * assignment doesn't count towards the entry's judges, so another judge
	 * fills the gap.
	 *
	 * @param int            $category_id Category post ID.
	 * @param list<int>|null $entry_ids   Only these entries, or null for all.
	 * @return array{assigned: int, short: array<int, int>}|WP_Error Short lists entries the pool couldn't fill, with how many judges each still needs.
	 */
	public function auto_assign( int $category_id, ?array $entry_ids = null ): array|WP_Error {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			return self::forbidden();
		}

		$category = get_post( $category_id );

		if ( ! $category instanceof WP_Post || PostType::Category->value !== $category->post_type ) {
			return new WP_Error( 'awardflow_category_not_found', __( 'Category not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		$pool = $this->pool->get( $category_id );

		if ( array() === $pool ) {
			return new WP_Error( 'awardflow_empty_pool', __( 'Choose the judges for this category first, in its Judges box.', 'awardflow' ), array( 'status' => 409 ) );
		}

		/**
		 * Filters how many judges auto-assignment gives each entry.
		 *
		 * @param int $judges_per_entry From the category settings.
		 * @param int $category_id      Category post ID.
		 */
		$per_entry = (int) apply_filters( 'awardflow_judges_per_entry', $this->settings->get( $category_id )->judges_per_entry, $category_id );
		$targets   = $this->entries->ids_in_category( $category_id, array( EntryStatus::Eligible, EntryStatus::Shortlist ) );

		if ( null !== $entry_ids ) {
			$targets = array_values( array_intersect( $targets, $entry_ids ) );
		}

		$taken  = array_fill_keys( $targets, array() );
		$active = array_fill_keys( $targets, 0 );
		$loads  = array_fill_keys( $pool, 0 );

		foreach ( $this->assignments->for_category( $category_id ) as $assignment ) {
			$conflicted = AssignmentStatus::Conflicted === $assignment->status;

			if ( isset( $loads[ $assignment->judge_id ] ) && ! $conflicted ) {
				++$loads[ $assignment->judge_id ];
			}

			if ( isset( $taken[ $assignment->entry_id ] ) ) {
				$taken[ $assignment->entry_id ][] = $assignment->judge_id;
				$active[ $assignment->entry_id ] += $conflicted ? 0 : 1;
			}
		}

		$plan     = LoadBalancer::plan( $taken, $active, $loads, max( 1, $per_entry ) );
		$assigned = 0;

		foreach ( $plan['assign'] as $pair ) {
			$assignment_id = $this->assignments->create( $pair['entry_id'], $pair['judge_id'], $category_id, get_current_user_id() );

			if ( $assignment_id > 0 ) {
				++$assigned;
				$this->assigned( $assignment_id, $pair['entry_id'], $pair['judge_id'], false );
			}
		}

		$this->audit->log(
			'assignments.balanced',
			'category',
			$category_id,
			array(
				'assigned' => $assigned,
				'short'    => count( $plan['short'] ),
			)
		);

		return array(
			'assigned' => $assigned,
			'short'    => $plan['short'],
		);
	}

	/**
	 * Logs a new assignment and fires the hook.
	 *
	 * @param int  $assignment_id Assignment ID.
	 * @param int  $entry_id      Entry post ID.
	 * @param int  $judge_id      Judge user ID.
	 * @param bool $log           Whether to write an audit record for this one assignment.
	 */
	private function assigned( int $assignment_id, int $entry_id, int $judge_id, bool $log = true ): void {
		if ( $log ) {
			$this->audit->log(
				'assignment.created',
				'entry',
				$entry_id,
				array(
					'assignment_id' => $assignment_id,
					'judge_id'      => $judge_id,
				)
			);
		}

		/**
		 * Fires after a judge is assigned to an entry.
		 *
		 * @param int $assignment_id Assignment ID.
		 * @param int $entry_id      Entry post ID.
		 * @param int $judge_id      Judge user ID.
		 */
		do_action( 'awardflow_judge_assigned', $assignment_id, $entry_id, $judge_id );
	}

	/**
	 * An entry that judges can be assigned to, or an error.
	 *
	 * @param int $entry_id Entry post ID.
	 */
	private function judgeable_entry( int $entry_id ): WP_Post|WP_Error {
		$entry = $entry_id > 0 ? get_post( $entry_id ) : null;

		if ( ! $entry instanceof WP_Post || PostType::Entry->value !== $entry->post_type ) {
			return new WP_Error( 'awardflow_entry_not_found', __( 'Entry not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		$status = EntryStatus::tryFrom( $entry->post_status );

		if ( null === $status || ! $status->is_judgeable() ) {
			return new WP_Error( 'awardflow_not_in_judging', __( 'Only eligible or shortlisted entries can be judged. Mark the entry eligible first.', 'awardflow' ), array( 'status' => 409 ) );
		}

		return $entry;
	}

	/**
	 * The error for a missing capability.
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to assign judges.', 'awardflow' ), array( 'status' => 403 ) );
	}
}
