<?php
/**
 * Tests for post type, status and meta registration.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\PostTypes;

use AwardFlow\PostTypes\CategoryMeta;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\PostTypes\Registrar.
 */
final class RegistrarTest extends TestCase {

	/**
	 * Every registered name comes from the enums, so the name length test covers them all.
	 */
	public function test_registered_names_match_the_enums(): void {
		$ours   = static function ( array $names ): array {
			$names = array_values( array_filter( $names, static fn ( string $name ): bool => str_starts_with( $name, 'awardflow_' ) ) );
			sort( $names );
			return $names;
		};
		$values = static function ( array $cases ): array {
			$names = array_map( static fn ( \BackedEnum $item ): string => (string) $item->value, $cases );
			sort( $names );
			return $names;
		};

		$this->assertSame( $values( PostType::cases() ), $ours( get_post_types() ) );
		$this->assertSame( $values( EntryStatus::cases() ), $ours( get_post_stati() ) );
	}

	/**
	 * Entries contain personal data, so WordPress must never serve them publicly.
	 */
	public function test_entries_are_never_public(): void {
		$type = get_post_type_object( PostType::Entry->value );

		$this->assertNotNull( $type );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->publicly_queryable );
		$this->assertTrue( $type->exclude_from_search );
		$this->assertFalse( $type->show_in_rest );
		$this->assertFalse( $type->query_var );

		foreach ( EntryStatus::cases() as $status ) {
			$this->assertFalse( (bool) get_post_status_object( $status->value )?->public, "{$status->value} is not public" );
		}
	}

	/**
	 * A new category gets the documented defaults before anyone edits it.
	 */
	public function test_new_categories_get_default_settings(): void {
		$category = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );

		$this->assertSame( 3, (int) get_post_meta( $category, CategoryMeta::JUDGES_PER_ENTRY, true ) );
		$this->assertSame( 2, (int) get_post_meta( $category, CategoryMeta::MIN_JUDGES, true ) );
		$this->assertSame( 5, (int) get_post_meta( $category, CategoryMeta::SHORTLIST_SIZE, true ) );
		$this->assertTrue( (bool) get_post_meta( $category, CategoryMeta::BLIND_JUDGING, true ) );
		$this->assertFalse( (bool) get_post_meta( $category, CategoryMeta::ALLOW_SELF_NOMINATION, true ) );
		$this->assertFalse( (bool) get_post_meta( $category, CategoryMeta::NORMALISE_SCORES, true ) );
	}

	/**
	 * An entry is linked to its category through post_parent.
	 */
	public function test_an_entry_belongs_to_its_category_through_post_parent(): void {
		$category = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );
		$entry    = self::factory()->post->create(
			array(
				'post_type'   => PostType::Entry->value,
				'post_status' => EntryStatus::Submitted->value,
				'post_parent' => $category,
			)
		);

		$this->assertSame( $category, wp_get_post_parent_id( $entry ) );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $entry ) );
	}
}
