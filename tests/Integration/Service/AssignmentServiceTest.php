<?php
/**
 * Tests for judge assignment.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_Error;

/**
 * Covers AwardFlow\Service\AssignmentService.
 */
final class AssignmentServiceTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * The service under test.
	 *
	 * @var AssignmentService
	 */
	private AssignmentService $service;

	/**
	 * A category open for judging.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Creates a category and logs in a manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category();
		$this->service  = Plugin::assignments();
		wp_set_current_user( $this->manager() );
	}

	/**
	 * A manager can assign a judge to an eligible entry, once.
	 */
	public function test_a_manager_assigns_a_judge(): void {
		$entry = $this->eligible_entry( $this->category );
		$judge = $this->judge();
		$fired = array();
		add_action(
			'awardflow_judge_assigned',
			static function ( int ...$args ) use ( &$fired ): void {
				$fired = $args;
			},
			10,
			3
		);

		$id = $this->service->assign( $entry, $judge );

		$this->assertIsInt( $id );
		$this->assertSame( array( $id, $entry, $judge ), $fired );
		$this->assertSame( AssignmentStatus::Assigned, $this->assignment_repository()->find( $id )?->status );
		$this->assertSame( 'awardflow_already_assigned', $this->code( $this->service->assign( $entry, $judge ) ) );
	}

	/**
	 * Only eligible or shortlisted entries, and only judges, can be assigned.
	 */
	public function test_assignment_needs_a_judgeable_entry_and_a_judge(): void {
		$this->use_fresh_ip();
		$submitted = $this->nominate( $this->category );
		$entry     = $this->eligible_entry( $this->category );

		$this->assertSame( 'awardflow_not_in_judging', $this->code( $this->service->assign( $submitted, $this->judge() ) ) );
		$this->assertSame( 'awardflow_not_a_judge', $this->code( $this->service->assign( $entry, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) ) );
		$this->assertSame( 'awardflow_entry_not_found', $this->code( $this->service->assign( $this->category, $this->judge() ) ) );
	}

	/**
	 * Judges and subscribers can't assign.
	 */
	public function test_only_assigners_may_assign(): void {
		$entry = $this->eligible_entry( $this->category );
		$judge = $this->judge();

		foreach ( array( $judge, self::factory()->user->create( array( 'role' => 'subscriber' ) ), 0 ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->assign( $entry, $judge ) ) );
			$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->auto_assign( $this->category ) ) );
		}
	}

	/**
	 * Removing a judge deletes drafts; submitted work can't be removed.
	 */
	public function test_unassign_refuses_submitted_work(): void {
		$entry = $this->eligible_entry( $this->category );
		$draft = $this->assign_directly( $entry, $this->judge() );
		$done  = $this->assign_directly( $entry, $this->judge() );
		$this->assignment_repository()->set_status( $done, AssignmentStatus::Submitted );

		$this->assertTrue( $this->service->unassign( $draft ) );
		$this->assertNull( $this->assignment_repository()->find( $draft ) );
		$this->assertSame( 'awardflow_scores_locked', $this->code( $this->service->unassign( $done ) ) );
	}

	/**
	 * Auto-assignment spreads work evenly across the pool.
	 */
	public function test_auto_assign_spreads_work_evenly(): void {
		$judges = array( $this->judge(), $this->judge(), $this->judge() );
		$this->pool( $this->category, $judges );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->eligible_entry( $this->category );
		}

		$result = $this->service->auto_assign( $this->category );

		$this->assertIsArray( $result );
		$this->assertSame( 12, $result['assigned'] );
		$this->assertSame( array(), $result['short'] );

		$loads = array_count_values( array_map( static fn ( $a ): int => $a->judge_id, $this->assignment_repository()->for_category( $this->category ) ) );
		$this->assertSame( array( 4, 4, 4 ), array_values( $loads ) );
	}

	/**
	 * Running it again changes nothing.
	 */
	public function test_auto_assign_is_idempotent(): void {
		$this->pool( $this->category, array( $this->judge(), $this->judge() ) );
		$this->eligible_entry( $this->category );
		$this->eligible_entry( $this->category );

		$this->service->auto_assign( $this->category );
		$again = $this->service->auto_assign( $this->category );

		$this->assertIsArray( $again );
		$this->assertSame( 0, $again['assigned'] );
		$this->assertCount( 4, $this->assignment_repository()->for_category( $this->category ) );
	}

	/**
	 * A judge with a conflict is never picked for that entry again; another judge fills the gap.
	 */
	public function test_auto_assign_skips_conflicts_and_backfills(): void {
		[ $a, $b, $c ] = array( $this->judge(), $this->judge(), $this->judge() );
		$entry         = $this->eligible_entry( $this->category );
		$this->pool( $this->category, array( $a, $b ) );
		$this->service->auto_assign( $this->category );

		$conflicted = $this->assignment_id( $entry, $a );
		$this->assignment_repository()->set_status( $conflicted, AssignmentStatus::Conflicted, 'Former colleague' );

		// With only a and b in the pool, the gap can't be filled.
		$short = $this->service->auto_assign( $this->category );
		$this->assertIsArray( $short );
		$this->assertSame( array( $entry => 1 ), $short['short'] );

		$this->pool( $this->category, array( $a, $b, $c ) );
		$filled = $this->service->auto_assign( $this->category );

		$this->assertIsArray( $filled );
		$this->assertSame( 1, $filled['assigned'] );
		$this->assertGreaterThan( 0, $this->assignment_id( $entry, $c ) );
		$this->assertSame( AssignmentStatus::Conflicted, $this->assignment_repository()->find( $conflicted )?->status );
	}

	/**
	 * Only eligible and shortlisted entries are given judges, and an ID list narrows the run.
	 */
	public function test_auto_assign_targets(): void {
		$this->pool( $this->category, array( $this->judge(), $this->judge() ) );
		$first  = $this->eligible_entry( $this->category );
		$second = $this->eligible_entry( $this->category );
		$this->use_fresh_ip();
		$submitted = $this->nominate( $this->category );
		wp_update_post(
			array(
				'ID'          => $second,
				'post_status' => EntryStatus::Shortlist->value,
			)
		);

		$this->service->auto_assign( $this->category, array( $first, $submitted ) );

		$this->assertCount( 2, $this->assignment_repository()->for_entry( $first ) );
		$this->assertCount( 0, $this->assignment_repository()->for_entry( $second ) );
		$this->assertCount( 0, $this->assignment_repository()->for_entry( $submitted ) );

		$this->service->auto_assign( $this->category );
		$this->assertCount( 2, $this->assignment_repository()->for_entry( $second ) );
	}

	/**
	 * The judges-per-entry filter overrides the category setting, and an empty pool is reported.
	 */
	public function test_judges_per_entry_filter_and_empty_pool(): void {
		$entry = $this->eligible_entry( $this->category );

		$this->assertSame( 'awardflow_empty_pool', $this->code( $this->service->auto_assign( $this->category ) ) );

		$this->pool( $this->category, array( $this->judge(), $this->judge(), $this->judge() ) );
		add_filter( 'awardflow_judges_per_entry', static fn (): int => 3 );
		$this->service->auto_assign( $this->category );

		$this->assertCount( 3, $this->assignment_repository()->for_entry( $entry ) );
	}

	/**
	 * The assignment of a judge to an entry, or 0.
	 *
	 * @param int $entry Entry ID.
	 * @param int $judge Judge ID.
	 */
	private function assignment_id( int $entry, int $judge ): int {
		foreach ( $this->assignment_repository()->for_entry( $entry ) as $assignment ) {
			if ( $judge === $assignment->judge_id ) {
				return $assignment->id;
			}
		}

		return 0;
	}

	/**
	 * The error code of a result, or an empty string when it isn't an error.
	 *
	 * @param mixed $result Service result.
	 */
	private function code( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}
}
