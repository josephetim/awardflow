<?php
/**
 * Judging emails.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

/**
 * Tells managers about conflicts of interest, and judges about reopened scores.
 *
 * Like the other emails, these name no nominee: only the entry number and a link.
 */
final class JudgingNotifier {

	public const CONFLICT_DECLARED   = 'conflict_declared';
	public const ASSIGNMENT_REOPENED = 'assignment_reopened';

	/**
	 * Sets the dependencies.
	 *
	 * @param Mailer $mailer Email sending.
	 */
	public function __construct( private readonly Mailer $mailer ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'awardflow_conflict_declared', array( $this, 'conflict_declared' ), 10, 3 );
		add_action( 'awardflow_assignment_reopened', array( $this, 'assignment_reopened' ), 10, 3 );
	}

	/**
	 * Emails managers when a judge declares a conflict, so they can assign someone else.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @param int $entry_id      Entry post ID.
	 * @param int $judge_id      Judge user ID.
	 */
	public function conflict_declared( int $assignment_id, int $entry_id, int $judge_id ): void {
		$judge = get_userdata( $judge_id );

		$this->mailer->send(
			self::CONFLICT_DECLARED,
			Mailer::manager_addresses(),
			array(
				/* translators: %s: entry reference, such as "Entry 42". */
				'subject' => sprintf( __( 'Conflict of interest declared: %s', 'awardflow' ), JudgingView::reference( $entry_id ) ),
				'body'    => sprintf(
					/* translators: 1: judge name, 2: entry reference, 3: link to the entry in the admin. */
					__( "%1\$s has declared a conflict of interest with %2\$s and will not score it.\n\nAssign another judge here:\n%3\$s", 'awardflow' ),
					false !== $judge ? $judge->display_name : __( 'A judge', 'awardflow' ),
					JudgingView::reference( $entry_id ),
					admin_url( 'admin.php?page=awardflow&entry=' . $entry_id )
				),
			),
			$assignment_id
		);
	}

	/**
	 * Emails the judge when a manager reopens their scores.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @param int $entry_id      Entry post ID.
	 * @param int $judge_id      Judge user ID.
	 */
	public function assignment_reopened( int $assignment_id, int $entry_id, int $judge_id ): void {
		$judge = get_userdata( $judge_id );

		if ( false === $judge ) {
			return;
		}

		$this->mailer->send(
			self::ASSIGNMENT_REOPENED,
			array( $judge->user_email ),
			array(
				/* translators: %s: entry reference, such as "Entry 42". */
				'subject' => sprintf( __( 'Your scores for %s have been reopened', 'awardflow' ), JudgingView::reference( $entry_id ) ),
				'body'    => sprintf(
					/* translators: 1: judge name, 2: entry reference, 3: link to the judge's dashboard. */
					__( "Hello %1\$s,\n\nThe awards team has reopened your scores for %2\$s, so you can change them. Please review and submit them again:\n%3\$s", 'awardflow' ),
					$judge->display_name,
					JudgingView::reference( $entry_id ),
					admin_url( 'admin.php?page=awardflow-my-judging&awardflow_assignment=' . $assignment_id )
				),
			),
			$assignment_id
		);
	}
}
