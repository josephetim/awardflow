<?php
/**
 * Tests for entry queries.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Repository;

use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Repository\EntryRepository, including hostile filter input.
 */
final class EntryRepositoryTest extends TestCase {

	use NominationFixtures;

	/**
	 * Repository under test.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Entry IDs keyed by nominee name.
	 *
	 * @var array<string, int>
	 */
	private array $ids = array();

	/**
	 * Category IDs.
	 *
	 * @var array{0: int, 1: int}
	 */
	private array $categories;

	/**
	 * Creates three entries in two categories.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$this->use_fresh_ip();
		add_filter( 'awardflow_nomination_rate_limit', static fn (): int => 100 );
		$this->entries    = new EntryRepository( $wpdb, new Tables( $wpdb ) );
		$this->categories = array(
			$this->open_category( array(), array( 'post_title' => 'Best Newcomer' ) ),
			$this->open_category( array(), array( 'post_title' => 'Site Manager of the Year' ) ),
		);

		foreach (
			array(
				array( 'Ada Example', 'Northgate Homes', 0 ),
				array( 'Ben O\'Brien', 'Brick & Co', 0 ),
				array( 'Cara 100% Smith', 'Cara_Build', 1 ),
			) as $i => list( $name, $company, $category )
		) {
			$this->ids[ $name ] = $this->nominate(
				$this->categories[ $category ],
				array(
					'nominee_name'    => $name,
					'nominee_company' => $company,
					'nominee_email'   => "nominee{$i}@example.com",
				)
			);
		}

		wp_update_post(
			array(
				'ID'          => $this->ids['Ben O\'Brien'],
				'post_status' => EntryStatus::Eligible->value,
			)
		);
	}

	/**
	 * Filters by category, status and search, and counts match.
	 */
	public function test_filters(): void {
		$this->assertSame( array( 'Ada Example', 'Ben O\'Brien' ), $this->names( array( 'category_id' => $this->categories[0] ) ) );
		$this->assertSame( array( 'Ben O\'Brien' ), $this->names( array( 'status' => EntryStatus::Eligible->value ) ) );
		$this->assertSame( array( 'Ben O\'Brien' ), $this->names( array( 'search' => 'brick' ) ) );
		$this->assertSame( 2, $this->entries->count( array( 'category_id' => $this->categories[0] ) ) );
		$this->assertSame( 3, $this->entries->count( array() ) );
	}

	/**
	 * Quotes, percent signs and underscores in a search are literal, not SQL or wildcards.
	 */
	public function test_search_characters_are_literal(): void {
		$this->assertSame( array( 'Ben O\'Brien' ), $this->names( array( 'search' => "O'Brien" ) ) );
		$this->assertSame( array( 'Cara 100% Smith' ), $this->names( array( 'search' => '100%' ) ) );
		$this->assertSame( array(), $this->names( array( 'search' => '%Z' ) ) );
		$this->assertSame( array( 'Cara 100% Smith' ), $this->names( array( 'search' => 'Cara_' ) ) );
		$this->assertSame( array(), $this->names( array( 'search' => 'Nor_hgate' ) ), 'An underscore must not match any character.' );
	}

	/**
	 * Hostile input in any filter returns safe results and leaves the tables intact.
	 *
	 * @dataProvider hostile_filters
	 *
	 * @param array<string, mixed> $filters  Filters.
	 * @param int                  $expected Expected number of results.
	 */
	public function test_hostile_input_is_harmless( array $filters, int $expected ): void {
		global $wpdb;

		$this->assertCount( $expected, $this->entries->search( $filters, 20, 1 ) );
		$this->assertSame( $expected, $this->entries->count( $filters ) );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( 3, $this->entries->count( array() ), 'No rows were changed or removed.' );
	}

	/**
	 * Filters an attacker might send.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: int}>
	 */
	public static function hostile_filters(): array {
		return array(
			'search breaks out of the string' => array( array( 'search' => "' OR 1=1 -- " ), 0 ),
			'search with a union'             => array( array( 'search' => "x' UNION SELECT user_pass FROM wp_users -- " ), 0 ),
			'unknown status'                  => array( array( 'status' => "awardflow_eligible' OR '1'='1" ), 3 ),
			'status of another post type'     => array( array( 'status' => 'publish' ), 3 ),
			'sort column injection'           => array(
				array(
					'orderby' => 'p.ID; DROP TABLE wp_posts',
					'order'   => 'DESC; DELETE FROM wp_posts',
				),
				3,
			),
			'category as text'                => array( array( 'category_id' => '1 OR 1=1' ), 0 ),
		);
	}

	/**
	 * Sorting and paging work together.
	 */
	public function test_sorting_and_paging(): void {
		$first  = $this->entries->search(
			array(
				'orderby' => 'nominee',
				'order'   => 'asc',
			),
			2,
			1
		);
		$second = $this->entries->search(
			array(
				'orderby' => 'nominee',
				'order'   => 'asc',
			),
			2,
			2
		);

		$this->assertSame( array( 'Ada Example', 'Ben O\'Brien' ), array_column( $first, 'nominee_name' ) );
		$this->assertSame( array( 'Cara 100% Smith' ), array_column( $second, 'nominee_name' ) );
		$this->assertSame( 'Best Newcomer', $first[0]['category'] );
	}

	/**
	 * Status counts, overall and per category.
	 */
	public function test_status_counts(): void {
		$this->assertSame(
			array(
				EntryStatus::Eligible->value  => 1,
				EntryStatus::Submitted->value => 2,
			),
			$this->sorted( $this->entries->status_counts() )
		);
		$this->assertSame( array( EntryStatus::Submitted->value => 1 ), $this->entries->status_counts( $this->categories[1] ) );
	}

	/**
	 * Several entries load in ID order, and junk IDs are ignored.
	 */
	public function test_find_many(): void {
		$rows = $this->entries->find_many( array( $this->ids['Cara 100% Smith'], $this->ids['Ada Example'], 0, -5, $this->ids['Ada Example'] ) );

		$this->assertSame( array( 'Ada Example', 'Cara 100% Smith' ), array_column( $rows, 'nominee_name' ) );
		$this->assertSame( array(), $this->entries->find_many( array() ) );
	}

	/**
	 * Nominee names matching filters, in the default order (newest first).
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @return list<string>
	 */
	private function names( array $filters ): array {
		$names = array_column( $this->entries->search( $filters, 20, 1 ), 'nominee_name' );
		sort( $names );

		return $names;
	}

	/**
	 * Sorts an array by key.
	 *
	 * @param array<string, int> $counts Counts.
	 * @return array<string, int>
	 */
	private function sorted( array $counts ): array {
		ksort( $counts );

		return $counts;
	}
}
