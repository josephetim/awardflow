<?php
/**
 * Tests for results, shortlisting and winners.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Domain\EntryResult;
use AwardFlow\Install\Tables;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Service\ResultsService;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_Error;

/**
 * Covers AwardFlow\Service\ResultsService against the database.
 */
final class ResultsServiceTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * The service under test.
	 *
	 * @var ResultsService
	 */
	private ResultsService $service;

	/**
	 * A category needing 2 judges per entry, with a shortlist of 1.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Entries: a (70), b (96.67), c (one judge only).
	 *
	 * @var array<string, int>
	 */
	private array $entries;

	/**
	 * Two judges.
	 *
	 * @var array<int, int>
	 */
	private array $judges;

	/**
	 * Criteria IDs: Impact (weight 2, out of 10), Innovation (weight 1, out of 5).
	 *
	 * @var list<int>
	 */
	private array $criteria;

	/**
	 * A manager.
	 *
	 * @var int
	 */
	private int $manager;

	/**
	 * Scores three entries.
	 *
	 * Entry a: judge 1 gives 8 and 4 (80), judge 2 gives 6 and 3 (60): 70.
	 * Entry b: judge 1 gives 10 and 5 (100), judge 2 gives 9 and 5 (93.33): 96.67.
	 * Entry c: only judge 1, 5 and 5 (66.67): incomplete.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category(
			array(
				'min_judges'     => 2,
				'shortlist_size' => 1,
			)
		);
		$this->criteria = $this->criteria_ids( $this->category );
		$this->judges   = array( $this->judge( 'Judge One' ), $this->judge( 'Judge Two' ) );
		$this->manager  = $this->manager();
		$this->service  = Plugin::results();
		$this->entries  = array(
			'a' => $this->eligible_entry( $this->category ),
			'b' => $this->eligible_entry( $this->category ),
			'c' => $this->eligible_entry( $this->category ),
		);

		$this->score( 'a', 0, 8, 4 );
		$this->score( 'a', 1, 6, 3 );
		$this->score( 'b', 0, 10, 5 );
		$this->score( 'b', 1, 9, 5 );
		$this->score( 'c', 0, 5, 5 );

		wp_set_current_user( $this->manager );
		$this->service->flush( $this->category );
	}

	/**
	 * Results are ranked from submitted scores, and incomplete entries come last.
	 */
	public function test_results_are_ranked(): void {
		$results = $this->results();

		$this->assertSame( array( $this->entries['b'], $this->entries['a'], $this->entries['c'] ), $this->ids( $results ) );
		$this->assertEqualsWithDelta( ( 100 + 280 / 3 ) / 2, $results[0]->score, 0.0001 );
		$this->assertEqualsWithDelta( 70.0, $results[1]->score, 0.0001 );
		$this->assertSame( 2, $results[1]->rank );
		$this->assertTrue( $results[2]->incomplete );
		$this->assertNull( $results[2]->rank );
	}

	/**
	 * A draft doesn't count: the entry stays incomplete until the judge submits.
	 */
	public function test_drafts_do_not_count(): void {
		$this->score( 'c', 1, 10, 5, false );
		wp_set_current_user( $this->manager );

		$this->assertTrue( $this->result( 'c' )->incomplete );

		$this->score( 'c', 1, 10, 5 );
		wp_set_current_user( $this->manager );

		$this->assertFalse( $this->result( 'c' )->incomplete );
	}

	/**
	 * Results are cached, and submitting or reopening scores clears the cache.
	 */
	public function test_cache_is_cleared_by_submitting_and_reopening(): void {
		$this->results();
		$this->assertIsArray( get_transient( 'awardflow_results_' . $this->category ) );

		$this->score( 'c', 1, 10, 5 );
		$this->assertFalse( get_transient( 'awardflow_results_' . $this->category ), 'Submitting scores clears the cache.' );

		wp_set_current_user( $this->manager );
		$this->results();
		$assignment = $this->assignment_for( 'a', 0 );
		$this->assertTrue( Plugin::scoring()->reopen( $assignment ) );
		$this->assertFalse( get_transient( 'awardflow_results_' . $this->category ), 'Reopening clears the cache.' );
		$this->assertTrue( $this->result( 'a' )->incomplete, 'Reopened scores no longer count.' );
	}

	/**
	 * Entries taken out of judging drop out of the results straight away.
	 */
	public function test_status_changes_clear_the_cache(): void {
		$this->results();

		$status = new EntryStatusService( new AuditLogger( $this->audit() ) );
		$this->assertTrue( $status->change( $this->entries['b'], EntryStatus::Ineligible, 'Outside the eligibility period' ) );

		$this->assertNotContains( $this->entries['b'], $this->ids( $this->results() ) );
		$this->assertSame( 1, $this->result( 'a' )->rank );
	}

	/**
	 * Saving the category, for example to turn on normalisation, clears its results.
	 */
	public function test_saving_the_category_clears_the_cache(): void {
		$this->results();

		wp_update_post(
			array(
				'ID'         => $this->category,
				'post_title' => 'Best Newcomer 2027',
			)
		);

		$this->assertFalse( get_transient( 'awardflow_results_' . $this->category ) );
	}

	/**
	 * Only people who can view results see them.
	 */
	public function test_results_need_permission(): void {
		foreach ( array( $this->judges[0], self::factory()->user->create( array( 'role' => 'subscriber' ) ), 0 ) as $user ) {
			wp_set_current_user( $user );
			$result = $this->service->for_category( $this->category );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'awardflow_forbidden', $result->get_error_code() );
		}
	}

	/**
	 * "Shortlist top N" moves the top entries to the shortlist once, and logs it.
	 */
	public function test_shortlist_top_entries(): void {
		$first = $this->service->shortlist( $this->category );

		$this->assertSame(
			array(
				'shortlisted' => 1,
				'unchanged'   => 0,
			),
			$first
		);
		$this->assertSame( EntryStatus::Shortlist->value, get_post_status( $this->entries['b'] ) );
		$this->assertSame( EntryStatus::Eligible->value, get_post_status( $this->entries['a'] ) );
		$this->assertContains( 'results.shortlisted', array_column( $this->audit()->for_object( 'category', $this->category ), 'action' ) );

		$this->assertSame(
			array(
				'shortlisted' => 0,
				'unchanged'   => 1,
			),
			$this->service->shortlist( $this->category )
		);
	}

	/**
	 * A tie across the cut-off isn't settled silently.
	 */
	public function test_tie_at_the_cutoff_is_refused(): void {
		// Give entry c exactly entry b's scores, so they tie for first place with a shortlist of one.
		$this->score_replace( 'c', 0, 10, 5 );
		$this->score( 'c', 1, 9, 5 );
		wp_set_current_user( $this->manager );

		$result = $this->service->shortlist( $this->category );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'awardflow_tie_at_cutoff', $result->get_error_code() );
		$this->assertSame( EntryStatus::Eligible->value, get_post_status( $this->entries['b'] ) );
	}

	/**
	 * Only managers can shortlist and choose winners, and only shortlisted entries can win.
	 */
	public function test_winners(): void {
		wp_set_current_user( $this->judges[0] );
		$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->shortlist( $this->category ) ) );

		wp_set_current_user( $this->manager );
		$this->assertSame( 'awardflow_not_shortlisted', $this->code( $this->service->mark_winner( $this->entries['a'] ) ) );

		$this->service->shortlist( $this->category );
		$this->assertTrue( $this->service->mark_winner( $this->entries['b'] ) );
		$this->assertSame( EntryStatus::Winner->value, get_post_status( $this->entries['b'] ) );
		$this->assertSame( $this->entries['b'], $this->results()[0]->entry_id, 'Winners stay in the results.' );
	}

	/**
	 * The tie-break filter can replace the default.
	 */
	public function test_tiebreak_filter(): void {
		// Give entry c exactly entry a's scores, so they share second place.
		$this->score_replace( 'c', 0, 8, 4 );
		$this->score( 'c', 1, 6, 3 );
		wp_set_current_user( $this->manager );

		$tied = $this->result( 'a' );
		$this->assertTrue( $tied->tied );

		// Prefer the later entry.
		add_filter( 'awardflow_results_tiebreak', static fn (): callable => static fn ( EntryResult $x, EntryResult $y ): int => $y->entry_id <=> $x->entry_id );
		$this->service->flush( $this->category );

		$this->assertFalse( $this->result( 'c' )->tied );
		$this->assertSame( 2, $this->result( 'c' )->rank );
		$this->assertSame( 3, $this->result( 'a' )->rank );
	}

	/**
	 * The audit export reads every individual score, drafts included, with the assignment status.
	 */
	public function test_score_rows(): void {
		$this->score( 'c', 1, 2, 1, false );

		$rows = iterator_to_array( $this->service->score_rows( $this->category ), false );

		$this->assertCount( 12, $rows );
		$this->assertSame(
			array(
				'submitted' => 10,
				'assigned'  => 2,
			),
			array_count_values( array_column( $rows, 'status' ) )
		);
		$this->assertSame( array( 'Impact', 'Innovation' ), array_values( array_unique( array_column( $rows, 'criterion' ) ) ) );
	}

	/**
	 * Scores an entry as one of the judges.
	 *
	 * @param string $entry      Entry key.
	 * @param int    $judge      Judge index.
	 * @param int    $impact     Impact score, out of 10.
	 * @param int    $innovation Innovation score, out of 5.
	 * @param bool   $submit     Whether to submit.
	 */
	private function score( string $entry, int $judge, int $impact, int $innovation, bool $submit = true ): void {
		$assignment = $this->assignment_for( $entry, $judge );

		if ( 0 === $assignment ) {
			$assignment = $this->assign_directly( $this->entries[ $entry ], $this->judges[ $judge ] );
		}

		wp_set_current_user( $this->judges[ $judge ] );
		$saved = Plugin::scoring()->save(
			$assignment,
			array(
				$this->criteria[0] => (string) $impact,
				$this->criteria[1] => (string) $innovation,
			),
			array(),
			$submit
		);

		$this->assertTrue( $saved, $saved instanceof WP_Error ? (string) $saved->get_error_code() : '' );
	}

	/**
	 * Replaces a judge's submitted scores: a manager reopens them and the judge submits again.
	 *
	 * @param string $entry      Entry key.
	 * @param int    $judge      Judge index.
	 * @param int    $impact     Impact score.
	 * @param int    $innovation Innovation score.
	 */
	private function score_replace( string $entry, int $judge, int $impact, int $innovation ): void {
		wp_set_current_user( $this->manager );
		$this->assertTrue( Plugin::scoring()->reopen( $this->assignment_for( $entry, $judge ) ) );
		$this->score( $entry, $judge, $impact, $innovation );
		wp_set_current_user( $this->manager );
	}

	/**
	 * The assignment of a judge to an entry, or 0.
	 *
	 * @param string $entry Entry key.
	 * @param int    $judge Judge index.
	 */
	private function assignment_for( string $entry, int $judge ): int {
		foreach ( $this->assignment_repository()->for_entry( $this->entries[ $entry ] ) as $assignment ) {
			if ( $this->judges[ $judge ] === $assignment->judge_id ) {
				return $assignment->id;
			}
		}

		return 0;
	}

	/**
	 * The category's results.
	 *
	 * @return list<EntryResult>
	 */
	private function results(): array {
		$results = $this->service->for_category( $this->category );
		$this->assertIsArray( $results );

		return $results;
	}

	/**
	 * One entry's result.
	 *
	 * @param string $entry Entry key.
	 */
	private function result( string $entry ): EntryResult {
		foreach ( $this->results() as $result ) {
			if ( $this->entries[ $entry ] === $result->entry_id ) {
				return $result;
			}
		}

		$this->fail( 'No result for entry ' . $entry );
	}

	/**
	 * Entry IDs in result order.
	 *
	 * @param array<int, EntryResult> $results Results.
	 * @return array<int, int>
	 */
	private function ids( array $results ): array {
		return array_map( static fn ( EntryResult $result ): int => $result->entry_id, $results );
	}

	/**
	 * Audit storage.
	 */
	private function audit(): AuditRepository {
		global $wpdb;

		return new AuditRepository( $wpdb, new Tables( $wpdb ) );
	}

	/**
	 * The error code of a result, or an empty string.
	 *
	 * @param mixed $result Result.
	 */
	private function code( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}
}
