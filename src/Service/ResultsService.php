<?php
/**
 * Category results, shortlisting and winners.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\EntryResult;
use AwardFlow\Domain\ResultsCalculator;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Repository\ScoreRepository;
use Generator;
use WP_Error;
use WP_Post;

/**
 * Calculates, caches and acts on a category's results.
 *
 * Results are cached in a transient, which WordPress keeps in the object
 * cache when the site has one, and in the options table otherwise. The cache
 * is cleared whenever something that changes the results happens: scores
 * submitted or reopened, an entry's status changed, or the category saved.
 */
final class ResultsService {

	/**
	 * Entry statuses that appear in results.
	 */
	public const RESULT_STATUSES = array( EntryStatus::Eligible, EntryStatus::Shortlist, EntryStatus::Winner );

	private const CACHE_PREFIX = 'awardflow_results_';
	private const EXPORT_BATCH = 500;

	/**
	 * Sets the dependencies.
	 *
	 * @param ScoreRepository       $scores   Score storage.
	 * @param CriteriaRepository    $criteria Criteria storage.
	 * @param EntryRepository       $entries  Entry storage.
	 * @param CategorySettingsStore $settings Category settings.
	 * @param EntryStatusService    $status   Status changes.
	 * @param AuditLogger           $audit    Audit log.
	 */
	public function __construct(
		private readonly ScoreRepository $scores,
		private readonly CriteriaRepository $criteria,
		private readonly EntryRepository $entries,
		private readonly CategorySettingsStore $settings,
		private readonly EntryStatusService $status,
		private readonly AuditLogger $audit,
	) {}

	/**
	 * Clears cached results when they change.
	 */
	public function register(): void {
		add_action( 'awardflow_scores_submitted', fn ( int $assignment_id, int $entry_id, int $category_id ) => $this->flush( $category_id ), 10, 3 );
		add_action( 'awardflow_assignment_reopened', fn ( int $assignment_id, int $entry_id ) => $this->flush_for_entry( $entry_id ), 10, 2 );
		add_action( 'awardflow_entry_status_changed', fn ( int $entry_id ) => $this->flush_for_entry( $entry_id ) );
		add_action( 'save_post_' . PostType::Category->value, fn ( int $category_id ) => $this->flush( $category_id ) );
	}

	/**
	 * A category's results, ranked entries first.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<EntryResult>|WP_Error
	 */
	public function for_category( int $category_id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::VIEW_RESULTS ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to see results.', 'awardflow' ), array( 'status' => 403 ) );
		}

		if ( ! self::is_category( $category_id ) ) {
			return new WP_Error( 'awardflow_category_not_found', __( 'Category not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		$cached = get_transient( self::CACHE_PREFIX . $category_id );

		if ( is_array( $cached ) ) {
			return array_values( array_map( static fn ( array $row ): EntryResult => EntryResult::from_array( $row ), array_filter( $cached, 'is_array' ) ) );
		}

		$results = $this->calculate( $category_id );
		set_transient( self::CACHE_PREFIX . $category_id, array_map( static fn ( EntryResult $result ): array => $result->to_array(), $results ), DAY_IN_SECONDS );

		return $results;
	}

	/**
	 * Clears a category's cached results.
	 *
	 * @param int $category_id Category post ID.
	 */
	public function flush( int $category_id ): void {
		delete_transient( self::CACHE_PREFIX . $category_id );
	}

	/**
	 * The entries "Shortlist top N" would shortlist: the top N ranked entries, by the category's shortlist size.
	 *
	 * @param int $category_id Category post ID.
	 * @return array{entries: list<EntryResult>, size: int}|WP_Error A tie across the cut-off is an error, for a manager to resolve.
	 */
	public function shortlist_candidates( int $category_id ): array|WP_Error {
		$results = $this->for_category( $category_id );

		if ( is_wp_error( $results ) ) {
			return $results;
		}

		$size   = $this->settings->get( $category_id )->shortlist_size;
		$ranked = array_values( array_filter( $results, static fn ( EntryResult $result ): bool => null !== $result->rank ) );
		$top    = array_values( array_filter( $ranked, static fn ( EntryResult $result ): bool => $result->rank <= $size ) );

		if ( array() === $top ) {
			return new WP_Error( 'awardflow_nothing_ranked', __( 'No entry has enough submitted scores to be ranked yet.', 'awardflow' ), array( 'status' => 409 ) );
		}

		// Ranks are shared on a tie, so more than N entries within the top N ranks means a tie straddles the cut-off.
		if ( count( $top ) > $size ) {
			return new WP_Error(
				'awardflow_tie_at_cutoff',
				sprintf(
					/* translators: %d: shortlist size. */
					__( 'Entries are tied across the shortlist cut-off of %d. Resolve the tie by changing entry statuses yourself.', 'awardflow' ),
					$size
				),
				array(
					'status'  => 409,
					'entries' => array_map( static fn ( EntryResult $result ): int => $result->entry_id, array_filter( $top, static fn ( EntryResult $result ): bool => $result->tied ) ),
				)
			);
		}

		return array(
			'entries' => $top,
			'size'    => $size,
		);
	}

	/**
	 * Moves the top N eligible entries to the shortlist.
	 *
	 * @param int $category_id Category post ID.
	 * @return array{shortlisted: int, unchanged: int}|WP_Error Unchanged counts entries already shortlisted or winners.
	 */
	public function shortlist( int $category_id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_AWARDS ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'Only awards managers can shortlist entries.', 'awardflow' ), array( 'status' => 403 ) );
		}

		$candidates = $this->shortlist_candidates( $category_id );

		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}

		$counts = array(
			'shortlisted' => 0,
			'unchanged'   => 0,
		);

		foreach ( $candidates['entries'] as $result ) {
			if ( EntryStatus::Eligible->value !== get_post_status( $result->entry_id ) ) {
				++$counts['unchanged'];
				continue;
			}

			$changed = $this->status->change( $result->entry_id, EntryStatus::Shortlist );

			if ( is_wp_error( $changed ) ) {
				return $changed;
			}

			++$counts['shortlisted'];
		}

		$this->audit->log(
			'results.shortlisted',
			'category',
			$category_id,
			array(
				'size'        => $candidates['size'],
				'shortlisted' => $counts['shortlisted'],
			)
		);

		return $counts;
	}

	/**
	 * Marks a shortlisted entry as a winner.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return true|WP_Error
	 */
	public function mark_winner( int $entry_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_AWARDS ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'Only awards managers can choose winners.', 'awardflow' ), array( 'status' => 403 ) );
		}

		if ( EntryStatus::Shortlist->value !== get_post_status( $entry_id ) || PostType::Entry->value !== get_post_type( $entry_id ) ) {
			return new WP_Error( 'awardflow_not_shortlisted', __( 'Only shortlisted entries can win.', 'awardflow' ), array( 'status' => 409 ) );
		}

		return $this->status->change( $entry_id, EntryStatus::Winner );
	}

	/**
	 * A category's individual scores for the audit export, read in batches so memory use stays flat.
	 *
	 * @param int $category_id Category post ID.
	 * @return Generator<int, array{id: int, entry_id: int, judge_id: int, criterion: string, max_score: int, score: int, comment: string, status: string, submitted_at: string|null}>
	 */
	public function score_rows( int $category_id ): Generator {
		$after = 0;

		do {
			$batch = $this->scores->export_batch( $category_id, $after, self::EXPORT_BATCH );
			$read  = count( $batch );

			foreach ( $batch as $row ) {
				yield $row;
				$after = $row['id'];
			}
		} while ( self::EXPORT_BATCH === $read );
	}

	/**
	 * Calculates a category's results from the database.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<EntryResult>
	 */
	private function calculate( int $category_id ): array {
		$settings = $this->settings->get( $category_id );
		$criteria = $this->criteria->for_category( $category_id );
		$default  = ResultsCalculator::default_tiebreak( $criteria );

		/**
		 * Filters how results with equal scores are ordered.
		 *
		 * The callable receives two EntryResult objects and returns a negative
		 * number to put the first ahead, a positive number to put the second
		 * ahead, or 0 to leave them tied for a manager to decide.
		 *
		 * @param callable(EntryResult, EntryResult): int $tiebreak    The default: the higher mean on the highest-weighted criterion.
		 * @param int                                     $category_id Category post ID.
		 */
		$tiebreak = apply_filters( 'awardflow_results_tiebreak', $default, $category_id );

		return ResultsCalculator::calculate(
			$criteria,
			$this->entries->ids_in_category( $category_id, self::RESULT_STATUSES ),
			$this->scores->submitted_for_category( $category_id ),
			$settings->min_judges,
			$settings->normalise_scores,
			// A filter can return anything, so fall back to the default rather than fail.
			is_callable( $tiebreak ) ? $tiebreak : $default // @phpstan-ignore function.alreadyNarrowedType
		);
	}

	/**
	 * Clears the results of an entry's category.
	 *
	 * @param int $entry_id Entry post ID.
	 */
	private function flush_for_entry( int $entry_id ): void {
		$category_id = (int) wp_get_post_parent_id( $entry_id );

		if ( $category_id > 0 ) {
			$this->flush( $category_id );
		}
	}

	/**
	 * Whether a post ID is an award category.
	 *
	 * @param int $category_id Post ID.
	 */
	private static function is_category( int $category_id ): bool {
		$post = $category_id > 0 ? get_post( $category_id ) : null;

		return $post instanceof WP_Post && PostType::Category->value === $post->post_type;
	}
}
