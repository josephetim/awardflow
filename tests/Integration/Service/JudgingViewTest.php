<?php
/**
 * Tests for what judges can see.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Plugin;
use AwardFlow\Service\JudgingView;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_Error;

/**
 * Covers AwardFlow\Service\JudgingView.
 */
final class JudgingViewTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * Nominee and nominator details that must stay hidden under blind judging.
	 */
	private const PRIVATE_VALUES = array(
		'nominee_name'    => 'Rosalind Hidden',
		'nominee_company' => 'Secret Builders Ltd',
		'nominee_role'    => 'Chief surveyor',
		'nominee_email'   => 'rosalind@example.com',
		'nominator_name'  => 'Nadia Nominator',
		'nominator_email' => 'nadia@example.com',
		'supporting_url'  => 'https://example.com/rosalind-hidden',
	);

	/**
	 * Under blind judging, the dashboard and scoring data hold no nominee or nominator details.
	 */
	public function test_blind_judging_hides_every_personal_detail(): void {
		[ $judge, $assignment, $entry ] = $this->scenario( true );
		$view                           = Plugin::judging_view();

		$dashboard = $view->dashboard( $judge );
		$scoring   = $view->scoring( $assignment, $judge );

		$this->assertIsArray( $scoring );
		$this->assertTrue( $scoring['blind'] );
		$this->assertSame( array( 'id', 'reference', 'statement' ), array_keys( $scoring['entry'] ) );
		$this->assertSame( JudgingView::reference( $entry ), $dashboard[0]['items'][0]['label'] );

		$everything = (string) wp_json_encode( array( $dashboard, $scoring ) );
		foreach ( self::PRIVATE_VALUES as $field => $value ) {
			$this->assertStringNotContainsString( $value, $everything, $field . ' leaked to the judge.' );
		}
	}

	/**
	 * Without blind judging, judges see the nominee but never emails or who nominated them.
	 */
	public function test_open_judging_shows_the_nominee_only(): void {
		[ $judge, $assignment ] = $this->scenario( false );
		$view                   = Plugin::judging_view();

		$scoring    = $view->scoring( $assignment, $judge );
		$everything = (string) wp_json_encode( array( $view->dashboard( $judge ), $scoring ) );

		$this->assertIsArray( $scoring );
		$this->assertSame( 'Rosalind Hidden', $scoring['entry']['nominee_name'] );
		$this->assertSame( 'Secret Builders Ltd', $scoring['entry']['nominee_company'] );
		foreach ( array( 'nominee_email', 'nominator_name', 'nominator_email' ) as $field ) {
			$this->assertStringNotContainsString( self::PRIVATE_VALUES[ $field ], $everything, $field . ' leaked to the judge.' );
		}
	}

	/**
	 * A judge can't open another judge's assignment, or one they have a conflict on.
	 */
	public function test_scoring_data_is_only_for_the_assigned_judge(): void {
		[ $judge, $assignment ] = $this->scenario( true );
		$view                   = Plugin::judging_view();

		$this->assertInstanceOf( WP_Error::class, $view->scoring( $assignment, $this->judge() ) );

		$this->assignment_repository()->set_status( $assignment, AssignmentStatus::Conflicted, 'Knows them' );
		$this->assertInstanceOf( WP_Error::class, $view->scoring( $assignment, $judge ) );
	}

	/**
	 * The dashboard counts submitted entries and says whether judging is open.
	 */
	public function test_dashboard_progress_and_window(): void {
		$category = $this->judging_category(
			array(
				'judging_opens'  => time() + DAY_IN_SECONDS,
				'judging_closes' => time() + 2 * DAY_IN_SECONDS,
			)
		);
		$judge    = $this->judge();
		$first    = $this->assign_directly( $this->eligible_entry( $category ), $judge );
		$this->assign_directly( $this->eligible_entry( $category ), $judge );
		$this->assignment_repository()->set_status( $first, AssignmentStatus::Submitted );

		$group = Plugin::judging_view()->dashboard( $judge )[0];

		$this->assertSame( 2, $group['total'] );
		$this->assertSame( 1, $group['scored'] );
		$this->assertFalse( $group['open'] );
		$this->assertTrue( Plugin::judging_view()->dashboard( $judge, time() + DAY_IN_SECONDS + 60 )[0]['open'] );
	}

	/**
	 * A category with one assigned entry whose nominee has distinctive details.
	 *
	 * @param bool $blind Blind judging.
	 * @return array{0: int, 1: int, 2: int} Judge, assignment and entry IDs.
	 */
	private function scenario( bool $blind ): array {
		$category   = $this->judging_category( array( 'blind_judging' => $blind ) );
		$entry      = $this->eligible_entry( $category, self::PRIVATE_VALUES );
		$judge      = $this->judge();
		$assignment = $this->assign_directly( $entry, $judge );

		wp_set_current_user( $judge );

		return array( $judge, $assignment, $entry );
	}
}
