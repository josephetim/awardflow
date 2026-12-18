<?php
/**
 * Helpers for tests that need judges, criteria and assignments.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use AwardFlow\Domain\Criterion;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\CriteriaRepository;

/**
 * Builds a category that is open for judging, with criteria, judges and eligible entries.
 *
 * Classes using it must also use NominationFixtures.
 */
trait JudgingFixtures {

	/**
	 * A category open for judging from a day ago until a day from now, with two criteria (out of 10 and 5).
	 *
	 * @param array<string, mixed> $settings CategorySettings arguments to change.
	 */
	protected function judging_category( array $settings = array() ): int {
		global $wpdb;

		$category = $this->open_category(
			array_merge(
				array(
					'judging_opens'    => time() - DAY_IN_SECONDS,
					'judging_closes'   => time() + DAY_IN_SECONDS,
					'judges_per_entry' => 2,
				),
				$settings
			)
		);

		( new CriteriaRepository( $wpdb, new Tables( $wpdb ) ) )->replace(
			$category,
			array(
				new Criterion( 0, $category, 'Impact', 'Results for customers.', 2.0, 10, 1 ),
				new Criterion( 0, $category, 'Innovation', '', 1.0, 5, 2 ),
			)
		);

		return $category;
	}

	/**
	 * The category's criteria IDs, in order.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<int>
	 */
	protected function criteria_ids( int $category_id ): array {
		global $wpdb;

		return array_map( static fn ( Criterion $criterion ): int => $criterion->id, ( new CriteriaRepository( $wpdb, new Tables( $wpdb ) ) )->for_category( $category_id ) );
	}

	/**
	 * A nomination marked eligible, so it can be judged.
	 *
	 * @param int                   $category_id Category post ID.
	 * @param array<string, string> $changes     Form values to change.
	 */
	protected function eligible_entry( int $category_id, array $changes = array() ): int {
		static $count = 0;
		++$count;

		// Each nominee needs their own email: the same person can only be nominated once per category.
		$unique = $count . wp_generate_password( 6, false, false );
		$this->use_fresh_ip();
		$entry = $this->nominate(
			$category_id,
			$changes + array(
				'nominee_name'  => 'Nominee ' . $unique,
				'nominee_email' => 'nominee-' . strtolower( $unique ) . '@example.com',
			)
		);
		wp_update_post(
			array(
				'ID'          => $entry,
				'post_status' => EntryStatus::Eligible->value,
			)
		);

		return $entry;
	}

	/**
	 * A user with the judge role.
	 *
	 * @param string $name Display name.
	 */
	protected function judge( string $name = 'Judge' ): int {
		return self::factory()->user->create(
			array(
				'role'         => Roles::JUDGE,
				'display_name' => $name,
			)
		);
	}

	/**
	 * A user with the awards manager role.
	 */
	protected function manager(): int {
		return self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
	}

	/**
	 * Puts judges in a category's pool.
	 *
	 * @param int             $category_id Category post ID.
	 * @param array<int, int> $judges      Judge user IDs.
	 */
	protected function pool( int $category_id, array $judges ): void {
		( new JudgePool() )->set( $category_id, $judges );
	}

	/**
	 * Assigns a judge directly, without permission checks.
	 *
	 * @param int $entry_id Entry post ID.
	 * @param int $judge_id Judge user ID.
	 */
	protected function assign_directly( int $entry_id, int $judge_id ): int {
		return $this->assignment_repository()->create( $entry_id, $judge_id, (int) wp_get_post_parent_id( $entry_id ), 1 );
	}

	/**
	 * A user's email address.
	 *
	 * @param int $user_id User ID.
	 */
	protected function email_of( int $user_id ): string {
		$user = get_userdata( $user_id );
		$this->assertInstanceOf( \WP_User::class, $user );

		return $user->user_email;
	}

	/**
	 * Assignment storage.
	 */
	protected function assignment_repository(): AssignmentRepository {
		global $wpdb;

		return new AssignmentRepository( $wpdb, new Tables( $wpdb ) );
	}
}
