<?php
/**
 * Helpers for tests that need categories and entries.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use AwardFlow\Domain\CategorySettings;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\PostType;

/**
 * Creates categories and nominations.
 */
trait NominationFixtures {

	/**
	 * Gives each test its own IP address, so rate limits from other tests don't apply.
	 */
	protected function use_fresh_ip(): void {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.' . wp_rand( 1, 254 );
		// Different tests may pick the same address, so also clear any stored limit for it.
		delete_transient( 'awardflow_rl_' . md5( 'nomination|' . \AwardFlow\Support\ClientIp::hash() ) );
	}

	/**
	 * A published category, open for nominations from a day ago until a day from now.
	 *
	 * @param array<string, mixed> $settings CategorySettings arguments to change.
	 * @param array<string, mixed> $post     Post fields to change.
	 */
	protected function open_category( array $settings = array(), array $post = array() ): int {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => PostType::Category->value,
					'post_status' => 'publish',
					'post_title'  => 'Best Newcomer',
				),
				$post
			)
		);

		( new CategorySettingsStore() )->save(
			$id,
			new CategorySettings(
				...array_merge(
					array(
						'nomination_opens'  => time() - DAY_IN_SECONDS,
						'nomination_closes' => time() + DAY_IN_SECONDS,
					),
					$settings
				)
			)
		);

		return $id;
	}

	/**
	 * Valid form values for a category.
	 *
	 * @param int                   $category_id Category post ID.
	 * @param array<string, string> $changes     Values to change.
	 * @return array<string, string>
	 */
	protected function valid_input( int $category_id, array $changes = array() ): array {
		return array_merge(
			array(
				'category_id'            => (string) $category_id,
				'nominee_name'           => 'Ada Example',
				'nominee_company'        => 'Example Homes Ltd',
				'nominee_role'           => 'Site manager',
				'nominee_email'          => 'ada@example.com',
				'nominator_name'         => 'Grace Example',
				'nominator_email'        => 'grace@example.com',
				'nominator_relationship' => 'Colleague',
				'statement'              => 'Delivered 40 homes ahead of schedule.',
				'supporting_url'         => 'https://example.com/ada',
				'consent'                => '1',
				'website'                => '',
			),
			$changes
		);
	}

	/**
	 * Submits a valid nomination and returns the entry ID.
	 *
	 * @param int                   $category_id Category post ID.
	 * @param array<string, string> $changes     Values to change.
	 */
	protected function nominate( int $category_id, array $changes = array() ): int {
		$result = Plugin::nominations()->submit( $this->valid_input( $category_id, $changes ) );

		$this->assertTrue( $result->is_created(), (string) wp_json_encode( $result->errors ) );

		return $result->entry_id;
	}
}
