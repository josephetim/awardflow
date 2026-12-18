<?php
/**
 * What a judge may see.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Capabilities;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Repository\ScoreRepository;
use WP_Error;

/**
 * Builds the data for a judge's dashboard and scoring form.
 *
 * Blind judging is enforced here, not in templates: with blind judging on,
 * the nominee's name, company, job title and supporting link are never read
 * from the database for a judge, so no template, theme override or API
 * response can leak them. Judges never receive email addresses or nominator
 * details, blind or not.
 */
final class JudgingView {

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentRepository  $assignments Assignment storage.
	 * @param EntryRepository       $entries     Entry storage.
	 * @param CriteriaRepository    $criteria    Criteria storage.
	 * @param ScoreRepository       $scores      Score storage.
	 * @param CategorySettingsStore $settings    Category settings.
	 */
	public function __construct(
		private readonly AssignmentRepository $assignments,
		private readonly EntryRepository $entries,
		private readonly CriteriaRepository $criteria,
		private readonly ScoreRepository $scores,
		private readonly CategorySettingsStore $settings,
	) {}

	/**
	 * A judge's assignments, grouped by category, with progress and deadlines.
	 *
	 * Conflicted assignments, and entries no longer being judged, are left out.
	 *
	 * @param int      $judge_id Judge user ID.
	 * @param int|null $now      Current time, for tests.
	 * @return list<array{category_id: int, category: string, judging_opens: int|null, judging_closes: int|null, open: bool, total: int, scored: int, items: list<array{assignment_id: int, entry_id: int, label: string, status: string}>}>
	 */
	public function dashboard( int $judge_id, ?int $now = null ): array {
		$now    = $now ?? time();
		$groups = array();

		foreach ( $this->assignments->for_judge( $judge_id ) as $assignment ) {
			if ( AssignmentStatus::Conflicted === $assignment->status ) {
				continue;
			}

			$status = EntryStatus::tryFrom( (string) get_post_status( $assignment->entry_id ) );

			if ( null === $status || ! $status->is_judgeable() ) {
				continue;
			}

			$category = $assignment->category_id;

			if ( ! isset( $groups[ $category ] ) ) {
				$settings            = $this->settings->get( $category );
				$groups[ $category ] = array(
					'category_id'    => $category,
					'category'       => (string) get_the_title( $category ),
					'judging_opens'  => $settings->judging_opens,
					'judging_closes' => $settings->judging_closes,
					'open'           => $settings->judging_open_at( $now ),
					'blind'          => $settings->blind_judging,
					'total'          => 0,
					'scored'         => 0,
					'items'          => array(),
				);
			}

			++$groups[ $category ]['total'];
			if ( AssignmentStatus::Submitted === $assignment->status ) {
				++$groups[ $category ]['scored'];
			}

			$groups[ $category ]['items'][] = array(
				'assignment_id' => $assignment->id,
				'entry_id'      => $assignment->entry_id,
				'label'         => $this->label( $assignment->entry_id, $groups[ $category ]['blind'] ),
				'status'        => $assignment->status->value,
			);
		}

		return array_values(
			array_map(
				static function ( array $group ): array {
					unset( $group['blind'] );
					return $group;
				},
				$groups
			)
		);
	}

	/**
	 * Everything the scoring form needs for one assignment, if it belongs to the judge.
	 *
	 * @param int      $assignment_id Assignment ID.
	 * @param int      $judge_id      Judge user ID.
	 * @param int|null $now           Current time, for tests.
	 * @return array{assignment_id: int, status: string, category_id: int, category: string, open: bool, judging_closes: int|null, blind: bool, entry: array<string, string|int>, criteria: list<\AwardFlow\Domain\Criterion>, scores: array<int, array{score: int, comment: string}>}|WP_Error
	 */
	public function scoring( int $assignment_id, int $judge_id, ?int $now = null ): array|WP_Error {
		$assignment = $this->assignments->find( $assignment_id );

		if ( null === $assignment || $assignment->judge_id !== $judge_id || ! user_can( $judge_id, Capabilities::SCORE_ENTRY, $assignment->entry_id ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to score this entry.', 'awardflow' ), array( 'status' => 403 ) );
		}

		$status = EntryStatus::tryFrom( (string) get_post_status( $assignment->entry_id ) );

		if ( null === $status || ! $status->is_judgeable() ) {
			return new WP_Error( 'awardflow_not_in_judging', __( 'This entry is no longer being judged.', 'awardflow' ), array( 'status' => 409 ) );
		}

		$settings = $this->settings->get( $assignment->category_id );

		return array(
			'assignment_id'  => $assignment->id,
			'status'         => $assignment->status->value,
			'category_id'    => $assignment->category_id,
			'category'       => (string) get_the_title( $assignment->category_id ),
			'open'           => $settings->judging_open_at( $now ?? time() ),
			'judging_closes' => $settings->judging_closes,
			'blind'          => $settings->blind_judging,
			'entry'          => $this->entry( $assignment->entry_id, $settings->blind_judging ),
			'criteria'       => $this->criteria->for_category( $assignment->category_id ),
			'scores'         => $this->scores->for_assignment( $assignment->id ),
		);
	}

	/**
	 * The entry details a judge may see.
	 *
	 * @param int  $entry_id Entry post ID.
	 * @param bool $blind    Whether blind judging is on.
	 * @return array<string, string|int>
	 */
	private function entry( int $entry_id, bool $blind ): array {
		$details = array(
			'id'        => $entry_id,
			'reference' => self::reference( $entry_id ),
			'statement' => (string) get_post_field( 'post_content', $entry_id, 'raw' ),
		);

		if ( $blind ) {
			return $details;
		}

		$entry = $this->entries->find( $entry_id );

		return $details + array(
			'nominee_name'    => (string) ( $entry['nominee_name'] ?? '' ),
			'nominee_company' => (string) ( $entry['nominee_company'] ?? '' ),
			'nominee_role'    => (string) ( $entry['nominee_role'] ?? '' ),
			'supporting_url'  => (string) ( $entry['supporting_url'] ?? '' ),
		);
	}

	/**
	 * How an entry is named in a judge's list.
	 *
	 * @param int  $entry_id Entry post ID.
	 * @param bool $blind    Whether blind judging is on.
	 */
	private function label( int $entry_id, bool $blind ): string {
		if ( $blind ) {
			return self::reference( $entry_id );
		}

		$entry = $this->entries->find( $entry_id );

		return null !== $entry ? (string) $entry['nominee_name'] : self::reference( $entry_id );
	}

	/**
	 * The neutral reference shown instead of a name, such as "Entry 42".
	 *
	 * @param int $entry_id Entry post ID.
	 */
	public static function reference( int $entry_id ): string {
		/* translators: %d: entry number. */
		return sprintf( __( 'Entry %d', 'awardflow' ), $entry_id );
	}
}
