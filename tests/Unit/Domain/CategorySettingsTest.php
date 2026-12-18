<?php
/**
 * Tests for category settings rules.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\CategorySettings;
use PHPUnit\Framework\TestCase;

/**
 * Covers AwardFlow\Domain\CategorySettings.
 */
final class CategorySettingsTest extends TestCase {

	private const DAY = 86400;

	/**
	 * The defaults are valid, so a new category can always be saved.
	 */
	public function test_defaults_are_valid(): void {
		$this->assertSame( array(), ( new CategorySettings() )->validate() );
	}

	/**
	 * Reports exactly the rules that are broken.
	 *
	 * @dataProvider invalid_settings
	 *
	 * @param CategorySettings $settings Settings to check.
	 * @param string[]         $expected Expected problem codes.
	 */
	public function test_it_reports_broken_rules( CategorySettings $settings, array $expected ): void {
		$this->assertSame( $expected, $settings->validate() );
	}

	/**
	 * Settings that break one or more rules.
	 *
	 * @return array<string, array{CategorySettings, list<string>}>
	 */
	public static function invalid_settings(): array {
		return array(
			'nominations close before they open' => array(
				new CategorySettings( nomination_opens: 2000, nomination_closes: 1000 ),
				array( 'nomination_window_order' ),
			),
			'nominations close as they open'     => array(
				new CategorySettings( nomination_opens: 1000, nomination_closes: 1000 ),
				array( 'nomination_window_order' ),
			),
			'judging closes before it opens'     => array(
				new CategorySettings( judging_opens: 5000, judging_closes: 4000 ),
				array( 'judging_window_order' ),
			),
			'judging opens during nominations'   => array(
				new CategorySettings( nomination_opens: 1000, nomination_closes: 3000, judging_opens: 2000, judging_closes: 4000 ),
				array( 'judging_before_nominations_close' ),
			),
			'eligibility ends before it starts'  => array(
				new CategorySettings( eligibility_from: '2026-06-01', eligibility_to: '2026-05-31' ),
				array( 'eligibility_order' ),
			),
			'no judges'                          => array(
				new CategorySettings( judges_per_entry: 0, min_judges: 0 ),
				array( 'judges_per_entry_range', 'min_judges_range' ),
			),
			'too many judges'                    => array(
				new CategorySettings( judges_per_entry: 21 ),
				array( 'judges_per_entry_range' ),
			),
			'minimum above judges per entry'     => array(
				new CategorySettings( judges_per_entry: 3, min_judges: 4 ),
				array( 'min_judges_range' ),
			),
			'empty shortlist'                    => array(
				new CategorySettings( shortlist_size: 0 ),
				array( 'shortlist_size_range' ),
			),
			'shortlist too long'                 => array(
				new CategorySettings( shortlist_size: 101 ),
				array( 'shortlist_size_range' ),
			),
		);
	}

	/**
	 * Judging may open at the moment nominations close, and the eligibility period may be one day.
	 */
	public function test_boundaries_that_are_allowed(): void {
		$settings = new CategorySettings(
			nomination_opens: 1000,
			nomination_closes: 2000,
			judging_opens: 2000,
			judging_closes: 3000,
			eligibility_from: '2026-01-01',
			eligibility_to: '2026-01-01',
			judges_per_entry: 20,
			min_judges: 20,
			shortlist_size: 100
		);

		$this->assertSame( array(), $settings->validate() );
	}

	/**
	 * A window includes its first second and excludes its closing second.
	 */
	public function test_windows_include_the_start_and_exclude_the_end(): void {
		$settings = new CategorySettings( nomination_opens: 10 * self::DAY, nomination_closes: 20 * self::DAY, judging_opens: 20 * self::DAY, judging_closes: 30 * self::DAY );

		$this->assertFalse( $settings->nominations_open_at( 10 * self::DAY - 1 ) );
		$this->assertTrue( $settings->nominations_open_at( 10 * self::DAY ) );
		$this->assertTrue( $settings->nominations_open_at( 20 * self::DAY - 1 ) );
		$this->assertFalse( $settings->nominations_open_at( 20 * self::DAY ) );

		$this->assertTrue( $settings->judging_open_at( 20 * self::DAY ) );
		$this->assertFalse( $settings->judging_open_at( 30 * self::DAY ) );
	}

	/**
	 * A window without both ends is closed, so a half-configured category never accepts anything.
	 */
	public function test_an_incomplete_window_is_closed(): void {
		$this->assertFalse( ( new CategorySettings( nomination_opens: 0 ) )->nominations_open_at( 100 ) );
		$this->assertFalse( ( new CategorySettings( judging_closes: 1000 ) )->judging_open_at( 100 ) );
		$this->assertFalse( ( new CategorySettings() )->nominations_open_at( 100 ) );
	}
}
