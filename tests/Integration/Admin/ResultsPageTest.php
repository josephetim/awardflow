<?php
/**
 * Tests for the results screen and its exports.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Admin;

use AwardFlow\Admin\ResultsCsv;
use AwardFlow\Admin\ResultsPage;
use AwardFlow\Domain\Criterion;
use AwardFlow\Domain\EntryResult;
use AwardFlow\Install\Tables;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Admin\ResultsPage and ResultsCsv.
 */
final class ResultsPageTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	private const FORMULA_NAME    = '=HYPERLINK("https://example.com","Click")';
	private const FORMULA_COMMENT = "+cmd|' /C calc'!A0";

	/**
	 * A category with one fully scored entry whose nominee name and comment look like formulas.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * The entry.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * Scores one entry with hostile text, and logs in a manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category( array( 'min_judges' => 1 ) );
		$this->entry    = $this->eligible_entry( $this->category, array( 'nominee_name' => self::FORMULA_NAME ) );
		$criteria       = $this->criteria_ids( $this->category );
		$judge          = $this->judge( '@Judge' );
		$assignment     = $this->assign_directly( $this->entry, $judge );

		wp_set_current_user( $judge );
		$this->assertTrue(
			Plugin::scoring()->save(
				$assignment,
				array(
					$criteria[0] => '7',
					$criteria[1] => '3',
				),
				array( $criteria[0] => self::FORMULA_COMMENT ),
				true
			)
		);

		wp_set_current_user( $this->manager() );
	}

	/**
	 * The audit export neutralises formulas in names, judges and comments.
	 */
	public function test_scores_export_is_safe_against_formulas(): void {
		$csv = $this->capture( fn ( $handle ) => $this->page()->write_scores( $handle, $this->category ) );

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		$rows = $this->rows( $csv );
		$this->assertCount( 3, $rows, 'A heading and two scores.' );
		$this->assertSame( "'" . self::FORMULA_NAME, $rows[1][1] );
		$this->assertSame( "'@Judge", $rows[1][2] );
		$this->assertSame( "'" . self::FORMULA_COMMENT, $rows[1][6] );
		$this->assertSame( 'submitted', $rows[1][7] );
	}

	/**
	 * The results export neutralises formulas and reports the score and criterion averages.
	 */
	public function test_results_export_is_safe_against_formulas(): void {
		$results = Plugin::results()->for_category( $this->category );
		$this->assertIsArray( $results );

		$csv  = $this->capture(
			fn ( $handle ) => ResultsCsv::write_results(
				$handle,
				$results,
				$this->criteria()->for_category( $this->category ),
				array(
					$this->entry => array(
						'name'    => self::FORMULA_NAME,
						'company' => '-2+3',
						'status'  => 'Eligible',
					),
				)
			)
		);
		$rows = $this->rows( $csv );

		$this->assertSame( 'Impact (average %)', $rows[0][10] );
		$this->assertSame( array( '1', (string) $this->entry, "'" . self::FORMULA_NAME, "'-2+3", 'Eligible' ), array_slice( $rows[1], 0, 5 ) );
		// (7/10 × 2 + 3/5) ÷ 3 = 66.67.
		$this->assertSame( '66.67', $rows[1][5] );
		$this->assertSame( '70.00', $rows[1][10] );
	}

	/**
	 * Incomplete and tied entries are explained in the export.
	 */
	public function test_results_export_notes(): void {
		$csv  = $this->capture(
			static fn ( $handle ) => ResultsCsv::write_results(
				$handle,
				array(
					new EntryResult( 1, 2, 50.0, 50.0, 0.0, array(), 1, true, false ),
					new EntryResult( 2, 0, null, null, null, array(), null, false, true ),
				),
				array( new Criterion( 9, 1, 'Impact', '', 1.0, 10, 1 ) ),
				array()
			)
		);
		$rows = $this->rows( $csv );

		$this->assertStringStartsWith( 'Tied', (string) $rows[1][9] );
		$this->assertSame( '', $rows[2][0] );
		$this->assertSame( '', $rows[2][5] );
		$this->assertStringStartsWith( 'Incomplete', (string) $rows[2][9] );
	}

	/**
	 * The results screen lists the entry, escaped, with the manager's actions.
	 */
	public function test_results_screen(): void {
		$_GET['category'] = (string) $this->category;

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		unset( $_GET['category'] );

		$this->assertStringContainsString( esc_html( self::FORMULA_NAME ), $html );
		$this->assertStringContainsString( 'Shortlist top 5', $html );
		$this->assertStringContainsString( 'action=awardflow_export_scores', $html );
		$this->assertStringContainsString( '66.67', $html );
	}

	/**
	 * The shortlist confirmation lists what will change before anything does.
	 */
	public function test_shortlist_confirmation(): void {
		$_GET['category'] = (string) $this->category;
		$_GET['confirm']  = 'shortlist';

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		unset( $_GET['category'], $_GET['confirm'] );

		$this->assertStringContainsString( 'Confirm shortlist', $html );
		$this->assertStringContainsString( 'name="action" value="awardflow_shortlist"', $html );
		$this->assertSame( 'awardflow_eligible', get_post_status( $this->entry ), 'Nothing changes until confirmed.' );
	}

	/**
	 * Captures what a writer sends to a stream.
	 *
	 * @param callable(resource): void $write Writer.
	 */
	private function capture( callable $write ): string {
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream.
		$this->assertIsResource( $handle );

		$write( $handle );
		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		return $csv;
	}

	/**
	 * Parses CSV text into rows.
	 *
	 * @param string $csv CSV with a byte order mark.
	 * @return list<array<int, string|null>>
	 */
	private function rows( string $csv ): array {
		$lines = array_filter( explode( "\n", substr( $csv, 3 ) ), static fn ( string $line ): bool => '' !== $line );

		return array_values( array_map( static fn ( string $line ): array => str_getcsv( $line, ',', '"', '' ), $lines ) );
	}

	/**
	 * The page under test.
	 */
	private function page(): ResultsPage {
		global $wpdb;

		return new ResultsPage( Plugin::results(), new EntryRepository( $wpdb, new Tables( $wpdb ) ), $this->criteria(), new CategorySettingsStore() );
	}

	/**
	 * Criteria storage.
	 */
	private function criteria(): CriteriaRepository {
		global $wpdb;

		return new CriteriaRepository( $wpdb, new Tables( $wpdb ) );
	}
}
