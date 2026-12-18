<?php
/**
 * Tests for the judges section of the entry screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Admin;

use AwardFlow\Admin\EntriesPage;
use AwardFlow\Admin\EntryJudgesPanel;
use AwardFlow\Audit\AuditLogger;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Install\Tables;
use AwardFlow\Plugin;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_Error;

/**
 * Covers AwardFlow\Admin\EntryJudgesPanel and the bulk auto-assign action.
 */
final class EntryJudgesPanelTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * The panel under test.
	 *
	 * @var EntryJudgesPanel
	 */
	private EntryJudgesPanel $panel;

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
	 * Builds the panel and logs in a manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category();
		$this->entry    = $this->eligible_entry( $this->category );
		$this->panel    = new EntryJudgesPanel( $this->assignment_repository(), Plugin::assignments(), Plugin::scoring() );
		wp_set_current_user( $this->manager() );
	}

	/**
	 * A manager adds a judge, then removes them.
	 */
	public function test_assign_and_remove(): void {
		$judge = $this->judge();

		$this->assertTrue( $this->panel->handle( $this->form( EntryJudgesPanel::ASSIGN_ACTION, $this->entry, $judge ) ) );
		$assignment = $this->assignment_repository()->for_entry( $this->entry )[0];
		$this->assertSame( $judge, $assignment->judge_id );

		$this->assertTrue( $this->panel->handle( $this->form( EntryJudgesPanel::UNASSIGN_ACTION, $this->entry, $assignment->id ) ) );
		$this->assertSame( array(), $this->assignment_repository()->for_entry( $this->entry ) );
	}

	/**
	 * A manager reopens submitted scores.
	 */
	public function test_reopen(): void {
		$assignment = $this->assign_directly( $this->entry, $this->judge() );
		$this->assignment_repository()->set_status( $assignment, AssignmentStatus::Submitted );

		$this->assertTrue( $this->panel->handle( $this->form( EntryJudgesPanel::REOPEN_ACTION, $this->entry, $assignment ) ) );
		$this->assertSame( AssignmentStatus::Reopened, $this->assignment_repository()->find( $assignment )?->status );
	}

	/**
	 * An assignment ID from a different entry is refused, even with a valid nonce for this entry.
	 */
	public function test_assignment_must_belong_to_the_entry(): void {
		$other      = $this->eligible_entry( $this->category );
		$assignment = $this->assign_directly( $other, $this->judge() );

		$result = $this->panel->handle( $this->form( EntryJudgesPanel::UNASSIGN_ACTION, $this->entry, $assignment ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'awardflow_assignment_not_found', $result->get_error_code() );
		$this->assertNotNull( $this->assignment_repository()->find( $assignment ) );
	}

	/**
	 * A forged nonce, or a user who can't assign, changes nothing.
	 */
	public function test_nonce_and_permission(): void {
		$judge            = $this->judge();
		$form             = $this->form( EntryJudgesPanel::ASSIGN_ACTION, $this->entry, $judge );
		$form['_wpnonce'] = 'forged';

		$this->assertSame( 'awardflow_expired', $this->code( $this->panel->handle( $form ) ) );

		wp_set_current_user( $judge );
		$this->assertSame( 'awardflow_forbidden', $this->code( $this->panel->handle( $this->form( EntryJudgesPanel::ASSIGN_ACTION, $this->entry, $judge ) ) ) );
		$this->assertSame( array(), $this->assignment_repository()->for_entry( $this->entry ) );
	}

	/**
	 * The judges section lists judges and conflict reasons to managers.
	 */
	public function test_render_shows_conflict_reasons(): void {
		$assignment = $this->assign_directly( $this->entry, $this->judge( 'Casey Conflict' ) );
		$this->assignment_repository()->set_status( $assignment, AssignmentStatus::Conflicted, 'Shares an office' );

		ob_start();
		$this->panel->render( $this->entry );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Casey Conflict', $html );
		$this->assertStringContainsString( 'Shares an office', $html );
		$this->assertStringContainsString( 'Conflict declared', $html );
	}

	/**
	 * The bulk action auto-assigns judges to the selected entries only.
	 */
	public function test_bulk_auto_assign(): void {
		global $wpdb;

		$skipped = $this->eligible_entry( $this->category );
		$this->pool( $this->category, array( $this->judge(), $this->judge() ) );
		$tables = new Tables( $wpdb );
		$audit  = new AuditRepository( $wpdb, $tables );
		$logger = new AuditLogger( $audit );
		$page   = new EntriesPage( new EntryRepository( $wpdb, $tables ), $audit, new EntryStatusService( $logger ), $logger, $this->panel, Plugin::assignments(), $this->assignment_repository() );

		$result = $page->bulk_assign( array( $this->entry ) );

		$this->assertSame(
			array(
				'done'   => 2,
				'failed' => 0,
				'error'  => '',
			),
			$result
		);
		$this->assertCount( 0, $this->assignment_repository()->for_entry( $skipped ) );
		$this->assertSame( 'awardflow_nothing_selected', $page->bulk_assign( array() )['error'] );
	}

	/**
	 * A panel form submission.
	 *
	 * @param string $action Form action.
	 * @param int    $entry  Entry ID.
	 * @param int    $target Judge ID to assign, or assignment ID.
	 * @return array<string, mixed>
	 */
	private function form( string $action, int $entry, int $target ): array {
		return array(
			'action'   => $action,
			'entry_id' => (string) $entry,
			'target'   => (string) $target,
			'_wpnonce' => wp_create_nonce( $action . '_' . $entry ),
		);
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
