<?php
/**
 * Tests for the judge dashboard and scoring form.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Frontend;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Frontend\JudgeDashboard;
use AwardFlow\Frontend\TemplateLoader;
use AwardFlow\Plugin;
use AwardFlow\Service\JudgingView;
use AwardFlow\Tests\Integration\HtmlAssertions;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Frontend\JudgeDashboard and its templates.
 */
final class JudgeDashboardTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;
	use HtmlAssertions;

	private const BASE = 'https://example.com/judging/';

	/**
	 * The dashboard under test.
	 *
	 * @var JudgeDashboard
	 */
	private JudgeDashboard $dashboard;

	/**
	 * A blind-judged entry.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * Its judge.
	 *
	 * @var int
	 */
	private int $judge;

	/**
	 * The judge's assignment.
	 *
	 * @var int
	 */
	private int $assignment;

	/**
	 * Criteria IDs.
	 *
	 * @var list<int>
	 */
	private array $criteria;

	/**
	 * Builds the dashboard with the plugin's own templates and logs in a judge.
	 */
	public function set_up(): void {
		parent::set_up();

		$category         = $this->judging_category( array( 'blind_judging' => true ) );
		$this->criteria   = $this->criteria_ids( $category );
		$this->entry      = $this->eligible_entry( $category, array( 'nominee_name' => 'Hidden Person' ) );
		$this->judge      = $this->judge();
		$this->assignment = $this->assign_directly( $this->entry, $this->judge );
		$this->dashboard  = new JudgeDashboard( Plugin::judging_view(), Plugin::scoring(), new TemplateLoader( dirname( __DIR__, 3 ) . '/' ), 'https://example.com/assets/', '1' );

		wp_set_current_user( $this->judge );
		unset( $_GET[ JudgeDashboard::ASSIGNMENT_ARG ], $_GET[ JudgeDashboard::NOTICE_ARG ] );
	}

	/**
	 * Clears request globals.
	 */
	public function tear_down(): void {
		unset( $_GET[ JudgeDashboard::ASSIGNMENT_ARG ], $_GET[ JudgeDashboard::NOTICE_ARG ] );

		parent::tear_down();
	}

	/**
	 * Visitors are asked to log in; users who can't judge are told the page isn't for them.
	 */
	public function test_shortcode_for_visitors_and_non_judges(): void {
		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'log in', $this->dashboard->render_shortcode() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertStringContainsString( 'This page is for awards judges.', $this->dashboard->render_shortcode() );
	}

	/**
	 * The dashboard lists the entry by its reference, not the nominee's name.
	 */
	public function test_dashboard_lists_entries_by_reference(): void {
		$html = $this->dashboard->render_for( $this->judge, self::BASE );

		$this->assertStringContainsString( JudgingView::reference( $this->entry ), $html );
		$this->assertStringNotContainsString( 'Hidden Person', $html );
		$this->assertStringContainsString( JudgeDashboard::ASSIGNMENT_ARG . '=' . $this->assignment, $html );
	}

	/**
	 * The scoring form labels every control and limits each score to its criterion's maximum.
	 */
	public function test_scoring_form_is_accessible(): void {
		$_GET[ JudgeDashboard::ASSIGNMENT_ARG ] = (string) $this->assignment;

		$xpath = $this->dom( $this->dashboard->render_for( $this->judge, self::BASE ) );

		$this->assert_every_control_is_labelled( $xpath );
		$scores = $this->all( $xpath, '//input[@type="number"]' );
		$this->assertCount( 2, $scores );
		$this->assertSame( array( '10', '5' ), array_map( static fn ( $input ): string => $input->getAttribute( 'max' ), $scores ) );
		$this->assertCount( 1, $this->all( $xpath, '//textarea[@name="reason"]' ) );
	}

	/**
	 * Saving a draft returns to the form; submitting returns to the dashboard and locks the form.
	 */
	public function test_saving_and_submitting(): void {
		[ $impact, $innovation ] = $this->criteria;

		$draft = $this->dashboard->handle( $this->post( array( 'scores' => array( $impact => '6' ) ), 'draft' ), self::BASE );
		$this->assertSame( self::BASE . '?' . JudgeDashboard::NOTICE_ARG . '=saved&' . JudgeDashboard::ASSIGNMENT_ARG . '=' . $this->assignment, $draft );

		$submit = $this->dashboard->handle(
			$this->post(
				array(
					'scores' => array(
						$impact     => '6',
						$innovation => '2',
					),
				),
				'submit'
			),
			self::BASE
		);
		$this->assertSame( self::BASE . '?' . JudgeDashboard::NOTICE_ARG . '=submitted', $submit );
		$this->assertSame( AssignmentStatus::Submitted, $this->assignment_repository()->find( $this->assignment )?->status );

		$_GET[ JudgeDashboard::ASSIGNMENT_ARG ] = (string) $this->assignment;
		$xpath                                  = $this->dom( $this->dashboard->render_for( $this->judge, self::BASE ) );
		$this->assertCount( 2, $this->all( $xpath, '//input[@type="number" and @disabled]' ) );
	}

	/**
	 * Invalid scores show the form again with an error summary and the judge's input.
	 */
	public function test_invalid_scores_are_explained(): void {
		[ $impact ] = $this->criteria;

		$this->assertNull( $this->dashboard->handle( $this->post( array( 'scores' => array( $impact => '42' ) ), 'draft' ), self::BASE ) );

		$_GET[ JudgeDashboard::ASSIGNMENT_ARG ] = (string) $this->assignment;
		$xpath                                  = $this->dom( $this->dashboard->render_for( $this->judge, self::BASE ) );

		$this->assertCount( 1, $this->all( $xpath, '//*[@role="alert"]' ) );
		$input = $this->all( $xpath, '//input[@name="scores[' . $impact . ']"]' )[0];
		$this->assertSame( '42', $input->getAttribute( 'value' ) );
		$this->assertSame( 'true', $input->getAttribute( 'aria-invalid' ) );
	}

	/**
	 * A forged or expired nonce changes nothing.
	 */
	public function test_bad_nonce_is_refused(): void {
		$post             = $this->post( array( 'scores' => array( $this->criteria[0] => '6' ) ), 'draft' );
		$post['_wpnonce'] = 'forged';

		$this->assertNull( $this->dashboard->handle( $post, self::BASE ) );
		$data = Plugin::judging_view()->scoring( $this->assignment, $this->judge );
		$this->assertIsArray( $data );
		$this->assertSame( array(), $data['scores'] );
	}

	/**
	 * Another judge with a valid nonce of their own still can't score this assignment.
	 */
	public function test_another_judge_cannot_score(): void {
		wp_set_current_user( $this->judge() );

		$this->assertNull( $this->dashboard->handle( $this->post( array( 'scores' => array( $this->criteria[0] => '6' ) ), 'draft' ), self::BASE ) );

		wp_set_current_user( $this->judge );
		$data = Plugin::judging_view()->scoring( $this->assignment, $this->judge );
		$this->assertIsArray( $data );
		$this->assertSame( array(), $data['scores'] );
	}

	/**
	 * The conflict form declares a conflict and returns to the dashboard.
	 */
	public function test_declaring_a_conflict(): void {
		$post                     = $this->post( array( 'reason' => 'My cousin' ), 'draft' );
		$post['awardflow_action'] = JudgeDashboard::ACTION_CONFLICT;

		$this->assertSame( self::BASE . '?' . JudgeDashboard::NOTICE_ARG . '=conflict', $this->dashboard->handle( $post, self::BASE ) );
		$this->assertSame( AssignmentStatus::Conflicted, $this->assignment_repository()->find( $this->assignment )?->status );
	}

	/**
	 * A scoring form submission for the current user.
	 *
	 * @param array<string, mixed> $values Form values.
	 * @param string               $button draft or submit.
	 * @return array<string, mixed>
	 */
	private function post( array $values, string $button ): array {
		return $values + array(
			'awardflow_action' => JudgeDashboard::ACTION_SCORES,
			'assignment_id'    => (string) $this->assignment,
			'_wpnonce'         => wp_create_nonce( JudgeDashboard::nonce_action( $this->assignment ) ),
			'awardflow_submit' => $button,
		);
	}
}
