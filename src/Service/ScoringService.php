<?php
/**
 * Scoring.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\Assignment;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Domain\ScoreRules;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\ScoreRepository;
use WP_Error;

/**
 * Saves and submits scores, declares conflicts and reopens assignments.
 *
 * Every write path (the judge form, the REST API, WP-CLI) goes through here,
 * so the permission, the judging window and the locks are checked once.
 */
final class ScoringService {

	public const MAX_REASON_LENGTH = 255;

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentRepository  $assignments Assignment storage.
	 * @param ScoreRepository       $scores      Score storage.
	 * @param CriteriaRepository    $criteria    Criteria storage.
	 * @param CategorySettingsStore $settings    Category settings.
	 * @param AuditLogger           $audit       Audit log.
	 */
	public function __construct(
		private readonly AssignmentRepository $assignments,
		private readonly ScoreRepository $scores,
		private readonly CriteriaRepository $criteria,
		private readonly CategorySettingsStore $settings,
		private readonly AuditLogger $audit,
	) {}

	/**
	 * Saves the current judge's scores as a draft, or submits them.
	 *
	 * @param int                      $assignment_id Assignment ID.
	 * @param array<int|string, mixed> $scores        Scores keyed by criterion ID.
	 * @param array<int|string, mixed> $comments      Comments keyed by criterion ID.
	 * @param bool                     $submit        Whether to submit. Submitted scores are locked.
	 * @param int|null                 $now           Current time, for tests.
	 * @return true|WP_Error On invalid scores, the error data holds the codes under "errors", keyed by criterion ID.
	 */
	public function save( int $assignment_id, array $scores, array $comments, bool $submit, ?int $now = null ): bool|WP_Error {
		$assignment = $this->writable( $assignment_id, $now ?? time() );

		if ( is_wp_error( $assignment ) ) {
			return $assignment;
		}

		$criteria = $this->criteria->for_category( $assignment->category_id );

		if ( array() === $criteria ) {
			return new WP_Error( 'awardflow_no_criteria', __( 'This category has no scoring criteria yet. Please contact the awards team.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$result = ScoreRules::validate( $criteria, $scores, $comments, $submit );

		if ( array() !== $result['errors'] ) {
			return new WP_Error(
				'awardflow_invalid_scores',
				__( 'Some scores need correcting.', 'awardflow' ),
				array(
					'status' => 422,
					'errors' => $result['errors'],
				)
			);
		}

		$comments = array_map( 'sanitize_textarea_field', $result['comments'] );
		$this->scores->save( $assignment, $result['scores'], $comments );

		if ( ! $submit ) {
			return true;
		}

		$this->assignments->set_status( $assignment->id, AssignmentStatus::Submitted );
		$this->audit->log(
			'scores.submitted',
			'entry',
			$assignment->entry_id,
			array(
				'assignment_id' => $assignment->id,
				'judge_id'      => $assignment->judge_id,
			)
		);

		/**
		 * Fires after a judge submits their scores for an entry.
		 *
		 * @param int $assignment_id Assignment ID.
		 * @param int $entry_id      Entry post ID.
		 * @param int $category_id   Category post ID.
		 */
		do_action( 'awardflow_scores_submitted', $assignment->id, $assignment->entry_id, $assignment->category_id );

		return true;
	}

	/**
	 * Declares that the current judge has a conflict of interest with an entry.
	 *
	 * Any draft scores are deleted, and the judge can no longer score the entry.
	 *
	 * @param int    $assignment_id Assignment ID.
	 * @param string $reason        Why, shown to awards managers.
	 * @return true|WP_Error
	 */
	public function declare_conflict( int $assignment_id, string $reason ): bool|WP_Error {
		$assignment = $this->assignments->find( $assignment_id );

		if ( null === $assignment || get_current_user_id() !== $assignment->judge_id || ! current_user_can( Capabilities::JUDGE_ENTRIES ) ) {
			return self::forbidden();
		}

		if ( ! $assignment->status->is_open() ) {
			return new WP_Error( 'awardflow_scores_locked', __( 'You can only declare a conflict before submitting your scores.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$reason = trim( sanitize_textarea_field( $reason ) );

		if ( '' === $reason ) {
			return new WP_Error( 'awardflow_reason_required', __( 'Tell the awards team briefly why you have a conflict.', 'awardflow' ), array( 'status' => 400 ) );
		}

		if ( mb_strlen( $reason ) > self::MAX_REASON_LENGTH ) {
			/* translators: %d: maximum number of characters. */
			return new WP_Error( 'awardflow_reason_too_long', sprintf( __( 'The reason must be %d characters or fewer.', 'awardflow' ), self::MAX_REASON_LENGTH ), array( 'status' => 400 ) );
		}

		$this->scores->delete_for_assignment( $assignment->id );
		$this->assignments->set_status( $assignment->id, AssignmentStatus::Conflicted, $reason );
		$this->audit->log(
			'assignment.conflicted',
			'entry',
			$assignment->entry_id,
			array(
				'assignment_id' => $assignment->id,
				'judge_id'      => $assignment->judge_id,
			)
		);

		/**
		 * Fires after a judge declares a conflict of interest.
		 *
		 * @param int $assignment_id Assignment ID.
		 * @param int $entry_id      Entry post ID.
		 * @param int $judge_id      Judge user ID.
		 */
		do_action( 'awardflow_conflict_declared', $assignment->id, $assignment->entry_id, $assignment->judge_id );

		return true;
	}

	/**
	 * Unlocks submitted scores so the judge can change them. Managers only.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @return true|WP_Error
	 */
	public function reopen( int $assignment_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_AWARDS ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'Only awards managers can reopen scores.', 'awardflow' ), array( 'status' => 403 ) );
		}

		$assignment = $this->assignments->find( $assignment_id );

		if ( null === $assignment ) {
			return new WP_Error( 'awardflow_assignment_not_found', __( 'Assignment not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		if ( AssignmentStatus::Submitted !== $assignment->status ) {
			return new WP_Error( 'awardflow_not_submitted', __( 'Only submitted scores can be reopened.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$this->assignments->set_status( $assignment->id, AssignmentStatus::Reopened );
		$this->audit->log(
			'assignment.reopened',
			'entry',
			$assignment->entry_id,
			array(
				'assignment_id' => $assignment->id,
				'judge_id'      => $assignment->judge_id,
			)
		);

		/**
		 * Fires after a manager reopens a judge's submitted scores.
		 *
		 * @param int $assignment_id Assignment ID.
		 * @param int $entry_id      Entry post ID.
		 * @param int $judge_id      Judge user ID.
		 */
		do_action( 'awardflow_assignment_reopened', $assignment->id, $assignment->entry_id, $assignment->judge_id );

		return true;
	}

	/**
	 * The assignment, if the current judge may write scores to it now.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @param int $now           Current time.
	 */
	private function writable( int $assignment_id, int $now ): Assignment|WP_Error {
		$assignment = $this->assignments->find( $assignment_id );

		// The judge must own the assignment, and the scoring permission must allow it (not conflicted, still a judge).
		if ( null === $assignment || get_current_user_id() !== $assignment->judge_id || ! current_user_can( Capabilities::SCORE_ENTRY, $assignment->entry_id ) ) {
			return self::forbidden();
		}

		if ( ! $assignment->status->is_open() ) {
			return new WP_Error( 'awardflow_scores_locked', __( 'Your scores for this entry are submitted and locked. Ask the awards team to reopen them if you need to make a change.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$status = EntryStatus::tryFrom( (string) get_post_status( $assignment->entry_id ) );

		if ( null === $status || ! $status->is_judgeable() ) {
			return new WP_Error( 'awardflow_not_in_judging', __( 'This entry is no longer being judged.', 'awardflow' ), array( 'status' => 409 ) );
		}

		if ( ! $this->settings->get( $assignment->category_id )->judging_open_at( $now ) ) {
			return new WP_Error( 'awardflow_judging_closed', __( 'Judging is not open for this category.', 'awardflow' ), array( 'status' => 409 ) );
		}

		return $assignment;
	}

	/**
	 * The error for scoring someone else's assignment.
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to score this entry.', 'awardflow' ), array( 'status' => 403 ) );
	}
}
