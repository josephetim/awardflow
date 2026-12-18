<?php
/**
 * Judging progress and reminders.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AssignmentRepository;
use WP_Error;

/**
 * Completion per category and per judge, overdue judges, and reminder emails.
 */
final class ProgressService {

	/**
	 * A judge is overdue when the window closes within this time and they still have entries to score.
	 */
	public const OVERDUE_WINDOW = 3 * DAY_IN_SECONDS;

	public const REMINDER_TYPE = 'judge_reminder';

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentRepository  $assignments Assignment storage.
	 * @param CategorySettingsStore $settings    Category settings.
	 * @param RateLimiter           $limiter     Rate limiter.
	 * @param Mailer                $mailer      Email sending.
	 * @param AuditLogger           $audit       Audit log.
	 */
	public function __construct(
		private readonly AssignmentRepository $assignments,
		private readonly CategorySettingsStore $settings,
		private readonly RateLimiter $limiter,
		private readonly Mailer $mailer,
		private readonly AuditLogger $audit,
	) {}

	/**
	 * Completion for every category, by title.
	 *
	 * @return list<array{category_id: int, category: string, judging_closes: int|null, active: int, submitted: int, conflicted: int}>
	 */
	public function categories(): array {
		$counts     = $this->assignments->category_counts();
		$categories = get_posts(
			array(
				'post_type'      => PostType::Category->value,
				'post_status'    => array( 'publish', 'draft', 'future', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$rows = array();
		foreach ( $categories as $category ) {
			$by_status = $counts[ $category->ID ] ?? array();
			$rows[]    = array(
				'category_id'    => $category->ID,
				'category'       => get_the_title( $category ),
				'judging_closes' => $this->settings->get( $category->ID )->judging_closes,
				'active'         => self::active( $by_status ),
				'submitted'      => $by_status[ AssignmentStatus::Submitted->value ] ?? 0,
				'conflicted'     => $by_status[ AssignmentStatus::Conflicted->value ] ?? 0,
			);
		}

		return $rows;
	}

	/**
	 * Completion per judge in a category.
	 *
	 * @param int      $category_id Category post ID.
	 * @param int|null $now         Current time, for tests.
	 * @return list<array{judge_id: int, name: string, active: int, submitted: int, remaining: int, overdue: bool}>
	 */
	public function judges( int $category_id, ?int $now = null ): array {
		$now     = $now ?? time();
		$closes  = $this->settings->get( $category_id )->judging_closes;
		$closing = null !== $closes && $closes - $now <= self::OVERDUE_WINDOW;
		$rows    = array();

		foreach ( $this->assignments->judge_counts( $category_id ) as $judge_id => $by_status ) {
			$active = self::active( $by_status );

			// A judge whose only assignments here are conflicts has no work in the category.
			if ( 0 === $active ) {
				continue;
			}

			$user      = get_userdata( $judge_id );
			$submitted = $by_status[ AssignmentStatus::Submitted->value ] ?? 0;
			$rows[]    = array(
				'judge_id'  => $judge_id,
				/* translators: %d: user ID. */
				'name'      => false !== $user ? $user->display_name : sprintf( __( 'Deleted user #%d', 'awardflow' ), $judge_id ),
				'active'    => $active,
				'submitted' => $submitted,
				'remaining' => $active - $submitted,
				'overdue'   => $closing && $active > $submitted,
			);
		}

		usort( $rows, static fn ( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		return $rows;
	}

	/**
	 * Emails a judge about the entries they still have to score. At most once a day per judge and category.
	 *
	 * @param int $category_id Category post ID.
	 * @param int $judge_id    Judge user ID.
	 * @return true|WP_Error
	 */
	public function remind( int $category_id, int $judge_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to send reminders.', 'awardflow' ), array( 'status' => 403 ) );
		}

		$counts    = $this->assignments->judge_counts( $category_id )[ $judge_id ] ?? array();
		$remaining = self::active( $counts ) - ( $counts[ AssignmentStatus::Submitted->value ] ?? 0 );
		$judge     = get_userdata( $judge_id );

		if ( false === $judge || $remaining < 1 ) {
			return new WP_Error( 'awardflow_nothing_to_remind', __( 'This judge has nothing left to score in this category.', 'awardflow' ), array( 'status' => 409 ) );
		}

		if ( ! $this->limiter->attempt( 'reminder', $category_id . '|' . $judge_id, 1, DAY_IN_SECONDS ) ) {
			return new WP_Error( 'awardflow_reminder_rate_limited', __( 'A reminder was already sent to this judge in the last 24 hours.', 'awardflow' ), array( 'status' => 429 ) );
		}

		$closes = $this->settings->get( $category_id )->judging_closes;

		$this->mailer->send(
			self::REMINDER_TYPE,
			array( $judge->user_email ),
			array(
				/* translators: %s: award category name. */
				'subject' => sprintf( __( 'Reminder: entries to score for %s', 'awardflow' ), get_the_title( $category_id ) ),
				'body'    => sprintf(
					/* translators: 1: judge name, 2: number of entries, 3: award category name, 4: closing date, 5: link to the judge's dashboard, 6: site name. */
					__( "Hello %1\$s,\n\nYou have %2\$d entries left to score for %3\$s. Judging closes on %4\$s.\n\nScore them here:\n%5\$s\n\nThank you,\n%6\$s", 'awardflow' ),
					$judge->display_name,
					$remaining,
					get_the_title( $category_id ),
					null !== $closes ? wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $closes ) : __( 'a date to be confirmed', 'awardflow' ),
					admin_url( 'admin.php?page=awardflow-my-judging' ),
					Mailer::site_name()
				),
			),
			$category_id
		);

		$this->audit->log( 'judge.reminded', 'category', $category_id, array( 'judge_id' => $judge_id ) );

		return true;
	}

	/**
	 * Assignments that count towards a judge's work: everything except conflicts.
	 *
	 * @param array<string, int> $by_status Counts keyed by status.
	 */
	private static function active( array $by_status ): int {
		return array_sum( $by_status ) - ( $by_status[ AssignmentStatus::Conflicted->value ] ?? 0 );
	}
}
