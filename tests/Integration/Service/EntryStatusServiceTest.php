<?php
/**
 * Tests for entry status changes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_Error;

/**
 * Covers AwardFlow\Service\EntryStatusService.
 */
final class EntryStatusServiceTest extends TestCase {

	use NominationFixtures;

	/**
	 * The service under test.
	 *
	 * @var EntryStatusService
	 */
	private EntryStatusService $service;

	/**
	 * Audit storage.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $audit;

	/**
	 * A submitted entry.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * Creates an entry and logs in a manager.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$this->use_fresh_ip();
		$this->entry   = $this->nominate( $this->open_category() );
		$this->audit   = new AuditRepository( $wpdb, new Tables( $wpdb ) );
		$this->service = new EntryStatusService( new AuditLogger( $this->audit ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * An allowed change updates the post, logs who did it, and fires the hook.
	 */
	public function test_allowed_change_is_logged(): void {
		$fired = array();
		add_action(
			'awardflow_entry_status_changed',
			static function ( int $entry_id, EntryStatus $to, EntryStatus $from ) use ( &$fired ): void {
				$fired[] = array( $entry_id, $to, $from );
			},
			10,
			3
		);

		$this->assertTrue( $this->service->change( $this->entry, EntryStatus::Eligible ) );

		$this->assertSame( EntryStatus::Eligible->value, get_post_status( $this->entry ) );
		$latest = $this->audit->for_object( 'entry', $this->entry )[0];
		$this->assertSame( AuditLogger::ENTRY_STATUS_CHANGED, $latest['action'] );
		$this->assertSame( get_current_user_id(), $latest['actor_id'] );
		$this->assertSame(
			array(
				'from'       => EntryStatus::Submitted->value,
				'to'         => EntryStatus::Eligible->value,
				'has_reason' => false,
			),
			$latest['context']
		);
		$this->assertSame( array( array( $this->entry, EntryStatus::Eligible, EntryStatus::Submitted ) ), $fired );
	}

	/**
	 * Marking ineligible needs a reason, which is kept on the entry but not in the log.
	 */
	public function test_ineligible_needs_a_reason(): void {
		$refused = $this->service->change( $this->entry, EntryStatus::Ineligible, '   ' );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'awardflow_reason_required', $refused->get_error_code() );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $this->entry ) );

		$this->assertTrue( $this->service->change( $this->entry, EntryStatus::Ineligible, 'Started trading after the cut-off date.' ) );
		$this->assertSame( 'Started trading after the cut-off date.', get_post_meta( $this->entry, EntryStatusService::REASON_META, true ) );
		$this->assertStringNotContainsString( 'cut-off', (string) wp_json_encode( $this->audit->for_object( 'entry', $this->entry ) ) );
	}

	/**
	 * Moving back to eligible clears the old reason.
	 */
	public function test_reason_is_cleared_when_no_longer_relevant(): void {
		$this->service->change( $this->entry, EntryStatus::Ineligible, 'Wrong category.' );
		$this->service->change( $this->entry, EntryStatus::Eligible );

		$this->assertSame( '', get_post_meta( $this->entry, EntryStatusService::REASON_META, true ) );
	}

	/**
	 * Skipping stages is refused, and nothing is logged.
	 */
	public function test_disallowed_change_is_refused(): void {
		$before = count( $this->audit->for_object( 'entry', $this->entry ) );

		$refused = $this->service->change( $this->entry, EntryStatus::Winner );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'awardflow_invalid_transition', $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] ?? null );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $this->entry ) );
		$this->assertCount( $before, $this->audit->for_object( 'entry', $this->entry ) );
	}

	/**
	 * Judges, editors and visitors can't change statuses.
	 */
	public function test_users_without_permission_are_refused(): void {
		foreach ( array( Roles::JUDGE, 'editor', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$refused = $this->service->change( $this->entry, EntryStatus::Eligible );
			$this->assertInstanceOf( WP_Error::class, $refused, $role );
			$this->assertSame( 'awardflow_forbidden', $refused->get_error_code(), $role );
		}

		wp_set_current_user( 0 );
		$this->assertInstanceOf( WP_Error::class, $this->service->change( $this->entry, EntryStatus::Eligible ) );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $this->entry ) );
	}

	/**
	 * Other posts can't be changed through the service.
	 */
	public function test_only_entries_can_be_changed(): void {
		$post = self::factory()->post->create();

		$refused = $this->service->change( $post, EntryStatus::Eligible );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'awardflow_entry_not_found', $refused->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $post ) );
	}
}
