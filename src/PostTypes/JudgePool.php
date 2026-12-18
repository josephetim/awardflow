<?php
/**
 * The judges available to a category.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

use AwardFlow\Capabilities;
use WP_User;

/**
 * Stores each category's judge pool as one post meta row per judge.
 *
 * Auto-assignment draws judges from the pool. One row per judge, rather than
 * a serialised list, means "which categories is this judge in?" is a simple
 * meta query if it is ever needed.
 */
final class JudgePool {

	public const META_KEY = 'awardflow_judge';

	/**
	 * The judge IDs in a category's pool, lowest first. Users who are no longer judges are left out.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<int>
	 */
	public function get( int $category_id ): array {
		$meta = get_post_meta( $category_id, self::META_KEY, false );
		$ids  = array_map( 'intval', is_array( $meta ) ? $meta : array() );
		$ids  = array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 && user_can( $id, Capabilities::JUDGE_ENTRIES ) ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Replaces a category's pool. IDs of users who can't judge are ignored.
	 *
	 * @param int             $category_id Category post ID.
	 * @param array<int, int> $judge_ids   Judge user IDs.
	 */
	public function set( int $category_id, array $judge_ids ): void {
		if ( $category_id < 1 ) {
			return;
		}

		delete_post_meta( $category_id, self::META_KEY );

		foreach ( array_unique( $judge_ids ) as $judge_id ) {
			if ( $judge_id > 0 && user_can( $judge_id, Capabilities::JUDGE_ENTRIES ) ) {
				add_post_meta( $category_id, self::META_KEY, $judge_id );
			}
		}
	}

	/**
	 * Every user who can judge, by name.
	 *
	 * @return list<WP_User>
	 */
	public static function all_judges(): array {
		return array_values(
			get_users(
				array(
					'capability' => Capabilities::JUDGE_ENTRIES,
					'orderby'    => 'display_name',
					'number'     => 500,
				)
			)
		);
	}
}
