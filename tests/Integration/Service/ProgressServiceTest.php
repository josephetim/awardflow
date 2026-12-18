<?php
/**
 * Tests for judging progress and reminders.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Plugin;
use AwardFlow\Service\ProgressService;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use MockPHPMailer;
use WP_Error;

/**
 * Covers AwardFlow\Service\ProgressService.
 */
final class ProgressServiceTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * Clears sent emails and stored reminder limits.
	 */
	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
	}

	/**
	 * Completion per category and per judge, with conflicts kept apart.
	 */
	public function test_progress_counts(): void {
		$category  = $this->judging_category();
		[ $a, $b ] = array( $this->judge( 'Alex' ), $this->judge( 'Blake' ) );
		$entry_one = $this->eligible_entry( $category );
		$entry_two = $this->eligible_entry( $category );
		$done      = $this->assign_directly( $entry_one, $a );
		$this->assign_directly( $entry_two, $a );
		$conflict = $this->assign_directly( $entry_one, $b );
		$this->assignment_repository()->set_status( $done, AssignmentStatus::Submitted );
		$this->assignment_repository()->set_status( $conflict, AssignmentStatus::Conflicted, 'Relative' );

		$row = current( array_filter( Plugin::progress()->categories(), static fn ( array $row ): bool => $category === $row['category_id'] ) );
		$this->assertIsArray( $row );
		$this->assertSame( 2, $row['active'] );
		$this->assertSame( 1, $row['submitted'] );
		$this->assertSame( 1, $row['conflicted'] );

		$judges = array_column( Plugin::progress()->judges( $category ), null, 'judge_id' );
		$this->assertSame( 1, $judges[ $a ]['remaining'] );
		$this->assertSame( 'Alex', $judges[ $a ]['name'] );
		$this->assertArrayNotHasKey( $b, $judges, 'A judge with only conflicts has nothing to do.' );
	}

	/**
	 * A judge with work left is overdue within three days of the close.
	 */
	public function test_overdue_within_three_days_of_closing(): void {
		$category = $this->judging_category( array( 'judging_closes' => time() + 2 * DAY_IN_SECONDS ) );
		$judge    = $this->judge();
		$this->assign_directly( $this->eligible_entry( $category ), $judge );

		$this->assertTrue( Plugin::progress()->judges( $category )[0]['overdue'] );
		$this->assertFalse( Plugin::progress()->judges( $category, time() - ProgressService::OVERDUE_WINDOW )[0]['overdue'] );
	}

	/**
	 * A reminder emails the judge once a day at most, and is logged.
	 */
	public function test_reminders_are_limited_to_one_a_day(): void {
		$category = $this->judging_category();
		$judge    = $this->judge( 'Riley' );
		$this->assign_directly( $this->eligible_entry( $category ), $judge );
		delete_transient( 'awardflow_rl_' . md5( 'reminder|' . $category . '|' . $judge ) );
		wp_set_current_user( $this->manager() );
		reset_phpmailer_instance();

		$this->assertTrue( Plugin::progress()->remind( $category, $judge ) );
		$second = Plugin::progress()->remind( $category, $judge );

		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'awardflow_reminder_rate_limited', $second->get_error_code() );

		$sent = $this->mailer()->mock_sent;
		$this->assertCount( 1, $sent );
		$this->assertSame( $this->email_of( $judge ), $sent[0]['to'][0][0] );
		$this->assertStringContainsString( 'page=awardflow-my-judging', $sent[0]['body'] );
		$this->assertStringContainsString( '1 entries left', $sent[0]['body'] );
	}

	/**
	 * Judges with nothing left aren't reminded, and only assigners may send reminders.
	 */
	public function test_reminder_guards(): void {
		$category = $this->judging_category();
		$judge    = $this->judge();
		$done     = $this->assign_directly( $this->eligible_entry( $category ), $judge );
		$this->assignment_repository()->set_status( $done, AssignmentStatus::Submitted );
		reset_phpmailer_instance();

		wp_set_current_user( $judge );
		$this->assertSame( 'awardflow_forbidden', $this->code( Plugin::progress()->remind( $category, $judge ) ) );

		wp_set_current_user( $this->manager() );
		$this->assertSame( 'awardflow_nothing_to_remind', $this->code( Plugin::progress()->remind( $category, $judge ) ) );
		$this->assertCount( 0, $this->mailer()->mock_sent );
	}

	/**
	 * The error code of a result, or an empty string.
	 *
	 * @param mixed $result Result.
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
