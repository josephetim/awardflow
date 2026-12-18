<?php
/**
 * Tests for criteria, assignment and score storage.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Repository;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Domain\Criterion;
use AwardFlow\Install\Tables;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\ScoreRepository;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers CriteriaRepository, AssignmentRepository and ScoreRepository.
 */
final class JudgingRepositoriesTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * Replacing criteria keeps the IDs of rows that stay, so scores still point at them.
	 */
	public function test_replacing_criteria_keeps_ids(): void {
		global $wpdb;

		$category                = $this->judging_category();
		$repository              = new CriteriaRepository( $wpdb, new Tables( $wpdb ) );
		[ $impact, $innovation ] = $repository->for_category( $category );

		$repository->replace(
			$category,
			array(
				new Criterion( $innovation->id, $category, 'Originality', '', 3.0, 5, 1 ),
				new Criterion( 0, $category, 'Teamwork', '', 1.0, 10, 2 ),
			)
		);

		$after = $repository->for_category( $category );
		$this->assertCount( 2, $after );
		$this->assertSame( $innovation->id, $after[0]->id );
		$this->assertSame( 'Originality', $after[0]->label );
		$this->assertSame( 3.0, $after[0]->weight );
		$this->assertNotContains( $impact->id, array_map( static fn ( Criterion $c ): int => $c->id, $after ), 'Removed criteria are deleted.' );
		$this->assertSame( 'Teamwork', $after[1]->label );
	}

	/**
	 * A criterion ID from another category is treated as new, not moved.
	 */
	public function test_criteria_from_another_category_are_not_taken_over(): void {
		global $wpdb;

		$repository = new CriteriaRepository( $wpdb, new Tables( $wpdb ) );
		$first      = $this->judging_category();
		$second     = $this->judging_category();
		$foreign    = $repository->for_category( $first )[0];

		$repository->replace( $second, array( new Criterion( $foreign->id, $second, 'Stolen', '', 1.0, 5, 1 ) ) );

		$this->assertSame( 'Impact', $repository->for_category( $first )[0]->label );
		$this->assertNotSame( $foreign->id, $repository->for_category( $second )[0]->id );
	}

	/**
	 * Assigning the same judge twice is a no-op that reports 0.
	 */
	public function test_duplicate_assignments_are_ignored(): void {
		$entry = $this->eligible_entry( $this->judging_category() );
		$judge = $this->judge();

		$this->assertGreaterThan( 0, $this->assign_directly( $entry, $judge ) );
		$this->assertSame( 0, $this->assign_directly( $entry, $judge ) );
		$this->assertCount( 1, $this->assignment_repository()->for_entry( $entry ) );
	}

	/**
	 * Judge counts for the entries list come from one query, with conflicts left out.
	 */
	public function test_counts_for_entries(): void {
		$category = $this->judging_category();
		$entry    = $this->eligible_entry( $category );
		$other    = $this->eligible_entry( $category );
		$done     = $this->assign_directly( $entry, $this->judge() );
		$conflict = $this->assign_directly( $entry, $this->judge() );
		$this->assign_directly( $entry, $this->judge() );
		$this->assignment_repository()->set_status( $done, AssignmentStatus::Submitted );
		$this->assignment_repository()->set_status( $conflict, AssignmentStatus::Conflicted, 'Friend' );

		$counts = $this->assignment_repository()->counts_for_entries( array( $entry, $other, 0 ) );

		$this->assertSame(
			array(
				$entry => array(
					'active'    => 2,
					'submitted' => 1,
				),
			),
			$counts
		);
		$this->assertSame( array(), $this->assignment_repository()->counts_for_entries( array() ) );
	}

	/**
	 * Saving scores again updates them in place, and submission time is recorded.
	 */
	public function test_scores_are_upserted(): void {
		global $wpdb;

		$category   = $this->judging_category();
		$criteria   = $this->criteria_ids( $category );
		$id         = $this->assign_directly( $this->eligible_entry( $category ), $this->judge() );
		$assignment = $this->assignment_repository()->find( $id );
		$scores     = new ScoreRepository( $wpdb, new Tables( $wpdb ) );
		$this->assertNotNull( $assignment );

		$scores->save( $assignment, array( $criteria[0] => 4 ), array( $criteria[0] => 'First' ) );
		$scores->save(
			$assignment,
			array(
				$criteria[0] => 9,
				$criteria[1] => 2,
			),
			array(
				$criteria[0] => 'Second',
				$criteria[1] => '',
			)
		);

		$this->assertSame(
			array(
				$criteria[0] => array(
					'score'   => 9,
					'comment' => 'Second',
				),
				$criteria[1] => array(
					'score'   => 2,
					'comment' => '',
				),
			),
			$scores->for_assignment( $id )
		);
		$this->assertTrue( $scores->category_has_scores( $category ) );

		$this->assignment_repository()->set_status( $id, AssignmentStatus::Submitted );
		$this->assertNotNull( $this->assignment_repository()->find( $id )?->submitted_at );
	}
}
