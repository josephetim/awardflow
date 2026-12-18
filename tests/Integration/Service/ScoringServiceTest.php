<?php
/**
 * Tests for scoring, conflicts and reopening.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Install\Tables;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Repository\ScoreRepository;
use AwardFlow\Service\ScoringService;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use MockPHPMailer;
use WP_Error;

/**
 * Covers AwardFlow\Service\ScoringService and the emails it triggers.
 */
final class ScoringServiceTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * The service under test.
	 *
	 * @var ScoringService
	 */
	private ScoringService $service;

	/**
	 * A category open for judging.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * An eligible entry.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * The judge assigned to it.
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
	 * Criteria IDs: out of 10, then out of 5.
	 *
	 * @var list<int>
	 */
	private array $criteria;

	/**
	 * Creates an assignment and logs in its judge.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category   = $this->judging_category();
		$this->criteria   = $this->criteria_ids( $this->category );
		$this->entry      = $this->eligible_entry( $this->category );
		$this->judge      = $this->judge( 'Jo Judge' );
		$this->assignment = $this->assign_directly( $this->entry, $this->judge );
		$this->service    = Plugin::scoring();

		wp_set_current_user( $this->judge );
		// Forget the nomination emails sent while building the fixtures.
		reset_phpmailer_instance();
	}

	/**
	 * A draft keeps partial scores; saving again updates them in place.
	 */
	public function test_a_draft_can_be_saved_and_updated(): void {
		[ $impact, $innovation ] = $this->criteria;

		$this->assertTrue( $this->service->save( $this->assignment, array( $impact => '7' ), array( $impact => 'Good' ), false ) );
		$this->assertTrue(
			$this->service->save(
				$this->assignment,
				array(
					$impact     => '8',
					$innovation => '3',
				),
				array(),
				false
			)
		);

		$scores = $this->scores();
		$this->assertSame( 8, $scores[ $impact ]['score'] );
		$this->assertSame( '', $scores[ $impact ]['comment'] );
		$this->assertSame( 3, $scores[ $innovation ]['score'] );
		$this->assertSame( AssignmentStatus::Assigned, $this->status() );
	}

	/**
	 * Out-of-range scores are refused with a code per criterion, and nothing is stored.
	 */
	public function test_out_of_range_scores_are_refused(): void {
		[ $impact, $innovation ] = $this->criteria;

		$result = $this->service->save(
			$this->assignment,
			array(
				$impact     => '11',
				$innovation => '-1',
			),
			array(),
			false
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'awardflow_invalid_scores', $result->get_error_code() );
		$this->assertSame(
			array(
				$impact     => 'score_range',
				$innovation => 'score_range',
			),
			$result->get_error_data()['errors']
		);
		$this->assertSame( array(), $this->scores() );
	}

	/**
	 * Submitting needs every criterion, then locks the scores until a manager reopens them.
	 */
	public function test_submitting_locks_scores_until_reopened(): void {
		[ $impact, $innovation ] = $this->criteria;
		$fired                   = 0;
		add_action(
			'awardflow_scores_submitted',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);

		$this->assertSame( 'awardflow_invalid_scores', $this->code( $this->service->save( $this->assignment, array( $impact => '7' ), array(), true ) ) );
		$this->assertTrue(
			$this->service->save(
				$this->assignment,
				array(
					$impact     => '7',
					$innovation => '4',
				),
				array(),
				true
			)
		);
		$this->assertSame( AssignmentStatus::Submitted, $this->status() );
		$this->assertSame( 1, $fired );

		$this->assertSame(
			'awardflow_scores_locked',
			$this->code(
				$this->service->save(
					$this->assignment,
					array(
						$impact     => '1',
						$innovation => '1',
					),
					array(),
					false
				)
			)
		);
		$this->assertSame( 7, $this->scores()[ $impact ]['score'] );

		// The judge can't reopen their own scores.
		$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->reopen( $this->assignment ) ) );

		wp_set_current_user( $this->manager() );
		$this->assertTrue( $this->service->reopen( $this->assignment ) );
		$this->assertSame( 'awardflow_not_submitted', $this->code( $this->service->reopen( $this->assignment ) ) );

		wp_set_current_user( $this->judge );
		$this->assertSame( AssignmentStatus::Reopened, $this->status() );
		$this->assertTrue(
			$this->service->save(
				$this->assignment,
				array(
					$impact     => '9',
					$innovation => '4',
				),
				array(),
				true
			)
		);
		$this->assertSame( 9, $this->scores()[ $impact ]['score'] );
	}

	/**
	 * Reopening emails the judge a link back to the scoring form.
	 */
	public function test_reopening_emails_the_judge(): void {
		$this->assignment_repository()->set_status( $this->assignment, AssignmentStatus::Submitted );
		wp_set_current_user( $this->manager() );

		$this->service->reopen( $this->assignment );

		$sent = $this->mailer()->mock_sent;
		$this->assertCount( 1, $sent );
		$this->assertSame( $this->email_of( $this->judge ), $sent[0]['to'][0][0] );
		$this->assertStringContainsString( 'awardflow_assignment=' . $this->assignment, $sent[0]['body'] );
	}

	/**
	 * Scores can only be written while the category's judging window is open.
	 */
	public function test_scores_need_the_judging_window(): void {
		$scores = array_fill_keys( $this->criteria, '3' );

		$this->assertSame( 'awardflow_judging_closed', $this->code( $this->service->save( $this->assignment, $scores, array(), false, time() + 2 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 'awardflow_judging_closed', $this->code( $this->service->save( $this->assignment, $scores, array(), false, time() - 2 * DAY_IN_SECONDS ) ) );
		$this->assertTrue( $this->service->save( $this->assignment, $scores, array(), false, time() ) );
	}

	/**
	 * An entry taken out of judging can't be scored.
	 */
	public function test_an_ineligible_entry_cannot_be_scored(): void {
		wp_update_post(
			array(
				'ID'          => $this->entry,
				'post_status' => EntryStatus::Ineligible->value,
			)
		);

		$this->assertSame( 'awardflow_not_in_judging', $this->code( $this->service->save( $this->assignment, array(), array(), false ) ) );
	}

	/**
	 * Who may write scores to this judge's assignment.
	 *
	 * @dataProvider writers
	 *
	 * @param string $who      Who is logged in.
	 * @param bool   $expected Whether the save is allowed.
	 */
	public function test_who_may_write_scores( string $who, bool $expected ): void {
		$user = match ( $who ) {
			'visitor'      => 0,
			'subscriber'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'other judge'  => $this->judge(),
			'manager'      => $this->manager(),
			'admin'        => self::factory()->user->create( array( 'role' => 'administrator' ) ),
			'judge'        => $this->judge,
			'former judge' => $this->judge,
			default        => -1,
		};

		if ( 'former judge' === $who ) {
			// Log out first: WordPress keeps the current user's capabilities until another user is chosen.
			wp_set_current_user( 0 );
			( new \WP_User( $this->judge ) )->set_role( 'subscriber' );
		}

		wp_set_current_user( $user );
		$result = $this->service->save( $this->assignment, array( $this->criteria[0] => '5' ), array(), false );

		$this->assertSame( $expected, true === $result, $this->code( $result ) );
		if ( ! $expected ) {
			$this->assertSame( 'awardflow_forbidden', $this->code( $result ) );
		}
	}

	/**
	 * Only the assigned judge may write their scores; not even an administrator may write them for them.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function writers(): array {
		return array(
			'visitor'      => array( 'visitor', false ),
			'subscriber'   => array( 'subscriber', false ),
			'other judge'  => array( 'other judge', false ),
			'manager'      => array( 'manager', false ),
			'admin'        => array( 'admin', false ),
			'former judge' => array( 'former judge', false ),
			'judge'        => array( 'judge', true ),
		);
	}

	/**
	 * A conflict deletes drafts, blocks scoring, and emails managers without naming the nominee.
	 */
	public function test_declaring_a_conflict(): void {
		global $wpdb;

		$manager = $this->manager();
		$this->service->save( $this->assignment, array( $this->criteria[0] => '5' ), array(), false );
		reset_phpmailer_instance();

		$this->assertSame( 'awardflow_reason_required', $this->code( $this->service->declare_conflict( $this->assignment, '  ' ) ) );
		$this->assertSame( 'awardflow_reason_too_long', $this->code( $this->service->declare_conflict( $this->assignment, str_repeat( 'a', 256 ) ) ) );
		$this->assertTrue( $this->service->declare_conflict( $this->assignment, 'I used to work with them.' ) );

		$this->assertSame( AssignmentStatus::Conflicted, $this->status() );
		$this->assertSame( 'I used to work with them.', $this->assignment_repository()->conflict_reason( $this->assignment ) );
		$this->assertSame( array(), $this->scores() );
		$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->save( $this->assignment, array( $this->criteria[0] => '5' ), array(), false ) ) );
		$this->assertSame( 'awardflow_scores_locked', $this->code( $this->service->declare_conflict( $this->assignment, 'Again' ) ) );

		$sent = $this->mailer()->mock_sent;
		$this->assertCount( 1, $sent );
		$this->assertContains( $this->email_of( $manager ), array_column( $sent[0]['to'], 0 ) );
		$this->assertStringContainsString( 'Jo Judge', $sent[0]['body'] );
		$details = ( new EntryRepository( $wpdb, new Tables( $wpdb ) ) )->find( $this->entry );
		$this->assertIsArray( $details );
		$this->assertStringNotContainsString( (string) $details['nominee_name'], $sent[0]['body'] . $sent[0]['subject'] );

		$audit = new AuditRepository( $wpdb, new Tables( $wpdb ) );
		$this->assertContains( 'assignment.conflicted', array_column( $audit->for_object( 'entry', $this->entry ), 'action' ) );
	}

	/**
	 * Only the assigned judge can declare a conflict.
	 */
	public function test_only_the_judge_can_declare_a_conflict(): void {
		wp_set_current_user( $this->judge() );

		$this->assertSame( 'awardflow_forbidden', $this->code( $this->service->declare_conflict( $this->assignment, 'Not mine' ) ) );
		$this->assertSame( AssignmentStatus::Assigned, $this->status() );
	}

	/**
	 * Comments are stored as plain text.
	 */
	public function test_comments_are_stored_as_plain_text(): void {
		$this->service->save( $this->assignment, array( $this->criteria[0] => '5' ), array( $this->criteria[0] => '<script>alert(1)</script>Solid' ), false );

		$this->assertSame( 'Solid', $this->scores()[ $this->criteria[0] ]['comment'] );
	}

	/**
	 * The assignment's current status.
	 */
	private function status(): ?AssignmentStatus {
		return $this->assignment_repository()->find( $this->assignment )?->status;
	}

	/**
	 * The assignment's stored scores.
	 *
	 * @return array<int, array{score: int, comment: string}>
	 */
	private function scores(): array {
		global $wpdb;

		return ( new ScoreRepository( $wpdb, new Tables( $wpdb ) ) )->for_assignment( $this->assignment );
	}

	/**
	 * The error code of a result, or an empty string when it isn't an error.
	 *
	 * @param mixed $result Service result.
	 */
	private function code( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}

	/**
	 * The mock mailer used by the test suite.
	 */
	private function mailer(): MockPHPMailer {
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( MockPHPMailer::class, $mailer );

		return $mailer;
	}
}
