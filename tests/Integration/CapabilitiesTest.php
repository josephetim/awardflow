<?php
/**
 * Tests for roles, capabilities and the scoring permission rule.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use AwardFlow\Capabilities;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AssignmentRepository;

/**
 * Covers AwardFlow\Capabilities and AwardFlow\Install\Roles.
 */
final class CapabilitiesTest extends TestCase {

	/**
	 * Assignments repository.
	 *
	 * @var AssignmentRepository
	 */
	private AssignmentRepository $assignments;

	/**
	 * Category post ID.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Entry post ID.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * Creates a category with one entry.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$this->assignments = new AssignmentRepository( $wpdb, new Tables( $wpdb ) );
		$this->category    = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );
		$this->entry       = $this->create_entry();
	}

	/**
	 * Each role has exactly the capabilities the specification lists.
	 */
	public function test_roles_have_exactly_the_specified_capabilities(): void {
		$caps = static function ( string $role ): array {
			$names = array_keys( array_filter( (array) get_role( $role )?->capabilities ) );
			sort( $names );
			return $names;
		};

		$manager = array_merge( array( 'read', 'upload_files' ), Capabilities::ALL );
		sort( $manager );

		$this->assertSame( array( Capabilities::JUDGE_ENTRIES, 'read' ), $caps( Roles::JUDGE ) );
		$this->assertSame( $manager, $caps( Roles::MANAGER ) );

		foreach ( Capabilities::ALL as $cap ) {
			$this->assertTrue( (bool) get_role( 'administrator' )?->has_cap( $cap ), "Administrators have {$cap}" );
		}
	}

	/**
	 * Only a judge with an assignment that is not conflicted may score.
	 *
	 * @dataProvider scoring_cases
	 *
	 * @param string                $role     Role of the user.
	 * @param AssignmentStatus|null $status   Their assignment to the entry, if any.
	 * @param bool                  $expected Whether they may score it.
	 */
	public function test_who_may_score_an_entry( string $role, ?AssignmentStatus $status, bool $expected ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );

		if ( null !== $status ) {
			$this->assign( $user, $status );
		}

		$this->assertSame( $expected, user_can( $user, Capabilities::SCORE_ENTRY, $this->entry ) );
	}

	/**
	 * Roles and assignment states.
	 *
	 * @return array<string, array{string, AssignmentStatus|null, bool}>
	 */
	public static function scoring_cases(): array {
		return array(
			'judge, assigned'              => array( Roles::JUDGE, AssignmentStatus::Assigned, true ),
			'judge, reopened'              => array( Roles::JUDGE, AssignmentStatus::Reopened, true ),
			'judge, submitted'             => array( Roles::JUDGE, AssignmentStatus::Submitted, true ),
			'judge, conflicted'            => array( Roles::JUDGE, AssignmentStatus::Conflicted, false ),
			'judge, not assigned'          => array( Roles::JUDGE, null, false ),
			'manager, not assigned'        => array( Roles::MANAGER, null, false ),
			'manager, assigned'            => array( Roles::MANAGER, AssignmentStatus::Assigned, true ),
			'administrator, not assigned'  => array( 'administrator', null, false ),
			'administrator, assigned'      => array( 'administrator', AssignmentStatus::Assigned, true ),
			'subscriber with a stray row'  => array( 'subscriber', AssignmentStatus::Assigned, false ),
			'editor with a stray row'      => array( 'editor', AssignmentStatus::Assigned, false ),
			'subscriber, not assigned'     => array( 'subscriber', null, false ),
			'administrator, conflicted'    => array( 'administrator', AssignmentStatus::Conflicted, false ),
			'manager, conflicted'          => array( Roles::MANAGER, AssignmentStatus::Conflicted, false ),
			'contributor with a stray row' => array( 'contributor', AssignmentStatus::Assigned, false ),
			'author, not assigned'         => array( 'author', null, false ),
			'manager, submitted'           => array( Roles::MANAGER, AssignmentStatus::Submitted, true ),
			'administrator, reopened'      => array( 'administrator', AssignmentStatus::Reopened, true ),
		);
	}

	/**
	 * Visitors who are not logged in can never score.
	 */
	public function test_a_visitor_may_not_score(): void {
		wp_set_current_user( 0 );

		$this->assertFalse( current_user_can( Capabilities::SCORE_ENTRY, $this->entry ) );
		$this->assertFalse( user_can( 0, Capabilities::SCORE_ENTRY, $this->entry ) );
	}

	/**
	 * An assignment to one entry gives no right to score another.
	 */
	public function test_an_assignment_only_covers_its_own_entry(): void {
		$judge = self::factory()->user->create( array( 'role' => Roles::JUDGE ) );
		$this->assign( $judge, AssignmentStatus::Assigned );

		$this->assertFalse( user_can( $judge, Capabilities::SCORE_ENTRY, $this->create_entry() ) );
	}

	/**
	 * A judge who loses the role loses the right to score, even with an assignment.
	 */
	public function test_removing_the_role_removes_the_right_to_score(): void {
		$judge = self::factory()->user->create( array( 'role' => Roles::JUDGE ) );
		$this->assign( $judge, AssignmentStatus::Assigned );

		( new \WP_User( $judge ) )->set_role( 'subscriber' );

		$this->assertFalse( user_can( $judge, Capabilities::SCORE_ENTRY, $this->entry ) );
	}

	/**
	 * Declaring a conflict takes effect immediately.
	 */
	public function test_declaring_a_conflict_removes_the_right_to_score(): void {
		$judge      = self::factory()->user->create( array( 'role' => Roles::JUDGE ) );
		$assignment = $this->assign( $judge, AssignmentStatus::Assigned );
		$this->assertTrue( user_can( $judge, Capabilities::SCORE_ENTRY, $this->entry ) );

		$this->assignments->set_status( $assignment, AssignmentStatus::Conflicted );

		$this->assertFalse( user_can( $judge, Capabilities::SCORE_ENTRY, $this->entry ) );
	}

	/**
	 * Checks without a valid entry are refused rather than guessed.
	 *
	 * @dataProvider invalid_targets
	 *
	 * @param string $target Which kind of invalid target to check.
	 */
	public function test_it_refuses_checks_without_a_valid_entry( string $target ): void {
		$judge = self::factory()->user->create( array( 'role' => Roles::JUDGE ) );
		$this->assign( $judge, AssignmentStatus::Assigned );

		$args = match ( $target ) {
			'no entry ID'     => array(),
			'missing post'    => array( PHP_INT_MAX ),
			'zero'            => array( 0 ),
			'not a number'    => array( 'abc' ),
			'a category'      => array( $this->category ),
			'an ordinary post' => array( self::factory()->post->create() ),
			default           => array( $this->entry ),
		};

		$this->assertFalse( user_can( $judge, Capabilities::SCORE_ENTRY, ...$args ) );
	}

	/**
	 * Invalid targets.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_targets(): array {
		return array(
			'no entry ID'      => array( 'no entry ID' ),
			'missing post'     => array( 'missing post' ),
			'zero'             => array( 'zero' ),
			'not a number'     => array( 'not a number' ),
			'a category'       => array( 'a category' ),
			'an ordinary post' => array( 'an ordinary post' ),
		);
	}

	/**
	 * Managers edit categories and review entries. Judges and editors do neither,
	 * and nobody can add an entry in the admin, because entries come from nominations.
	 */
	public function test_post_type_capabilities(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$judge   = self::factory()->user->create( array( 'role' => Roles::JUDGE ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );

		$create_entries = (string) get_post_type_object( PostType::Entry->value )?->cap->create_posts;

		foreach ( array( $admin, $manager ) as $user ) {
			$this->assertTrue( user_can( $user, 'edit_post', $this->category ) );
			$this->assertTrue( user_can( $user, 'edit_post', $this->entry ) );
			$this->assertFalse( user_can( $user, $create_entries ) );
		}

		foreach ( array( $judge, $editor ) as $user ) {
			$this->assertFalse( user_can( $user, 'edit_post', $this->category ) );
			$this->assertFalse( user_can( $user, 'edit_post', $this->entry ) );
			$this->assertFalse( user_can( $user, 'delete_post', $this->category ) );
		}
	}

	/**
	 * Creates an entry in the category.
	 */
	private function create_entry(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => PostType::Entry->value,
				'post_status' => EntryStatus::Submitted->value,
				'post_parent' => $this->category,
			)
		);
	}

	/**
	 * Assigns a user to the entry with the given status.
	 *
	 * @param int              $user   User ID.
	 * @param AssignmentStatus $status Status to set.
	 * @return int Assignment ID.
	 */
	private function assign( int $user, AssignmentStatus $status ): int {
		$assignment = $this->assignments->create( $this->entry, $user, $this->category, 1 );
		$this->assertGreaterThan( 0, $assignment );
		$this->assignments->set_status( $assignment, $status );

		return $assignment;
	}
}
