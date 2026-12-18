<?php
/**
 * Tests for the results calculator.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\Criterion;
use AwardFlow\Domain\EntryResult;
use AwardFlow\Domain\ResultsCalculator;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\ResultsCalculator and EntryResult.
 */
final class ResultsCalculatorTest extends TestCase {

	/**
	 * Impact (weight 2, out of 10) and Innovation (weight 1, out of 5).
	 *
	 * @return array<int, Criterion>
	 */
	private static function criteria(): array {
		return array(
			new Criterion( 1, 9, 'Impact', '', 2.0, 10, 1 ),
			new Criterion( 2, 9, 'Innovation', '', 1.0, 5, 2 ),
		);
	}

	/**
	 * One criterion out of 100, so a judge's weighted score equals the score they gave.
	 *
	 * @return array<int, Criterion>
	 */
	private static function percent(): array {
		return array( new Criterion( 1, 9, 'Overall', '', 1.0, 100, 1 ) );
	}

	/**
	 * Weighted score = Σ(score ÷ max × weight) ÷ Σ(weight) × 100.
	 */
	public function test_weighted_score_formula(): void {
		// (8/10 × 2 + 4/5 × 1) ÷ 3 × 100 = 80.
		$this->assertEqualsWithDelta(
			80.0,
			ResultsCalculator::weighted(
				self::criteria(),
				array(
					1 => 8,
					2 => 4,
				)
			),
			0.0001
		);
		// (10/10 × 2 + 0) ÷ 3 × 100 = 66.67.
		$this->assertEqualsWithDelta(
			200 / 3,
			ResultsCalculator::weighted(
				self::criteria(),
				array(
					1 => 10,
					2 => 0,
				)
			),
			0.0001
		);
		// Only Innovation scored: 3/5 = 60.
		$this->assertEqualsWithDelta( 60.0, ResultsCalculator::weighted( self::criteria(), array( 2 => 3 ) ), 0.0001 );
		$this->assertNull( ResultsCalculator::weighted( self::criteria(), array() ) );
	}

	/**
	 * The entry score is the mean of its judges' scores, with the population standard deviation and judge count.
	 */
	public function test_mean_and_standard_deviation(): void {
		$results = ResultsCalculator::calculate(
			self::percent(),
			array( 100 ),
			array( self::submission( 100, 1, 80 ), self::submission( 100, 2, 60 ) ),
			2,
			false
		);

		$this->assertCount( 1, $results );
		$this->assertSame( 2, $results[0]->judges );
		$this->assertEqualsWithDelta( 70.0, $results[0]->score, 0.0001 );
		$this->assertEqualsWithDelta( 70.0, $results[0]->raw_score, 0.0001 );
		$this->assertEqualsWithDelta( 10.0, $results[0]->std_dev, 0.0001 );
		$this->assertSame( 1, $results[0]->rank );
		$this->assertFalse( $results[0]->incomplete );
	}

	/**
	 * Entries are ranked best first, with criterion means as percentages.
	 */
	public function test_ranking_and_criterion_means(): void {
		$results = ResultsCalculator::calculate(
			self::criteria(),
			array( 100, 101 ),
			array(
				array(
					'entry_id' => 100,
					'judge_id' => 1,
					'scores'   => array(
						1 => 5,
						2 => 5,
					),
				),
				array(
					'entry_id' => 101,
					'judge_id' => 1,
					'scores'   => array(
						1 => 9,
						2 => 4,
					),
				),
			),
			1,
			false
		);

		$this->assertSame( array( 101, 100 ), self::ids( $results ) );
		$this->assertSame( array( 1, 2 ), array_map( static fn ( EntryResult $r ): ?int => $r->rank, $results ) );
		$this->assertEqualsWithDelta( 90.0, $results[0]->criteria[1], 0.0001 );
		$this->assertEqualsWithDelta( 80.0, $results[0]->criteria[2], 0.0001 );
	}

	/**
	 * Entries short of the minimum number of judges are incomplete, unranked, and listed last.
	 */
	public function test_incomplete_entries_are_never_ranked(): void {
		$results = ResultsCalculator::calculate(
			self::percent(),
			array( 102, 100, 101 ),
			array(
				self::submission( 100, 1, 95 ),
				self::submission( 101, 1, 50 ),
				self::submission( 101, 2, 60 ),
			),
			2,
			false
		);

		$this->assertSame( array( 101, 100, 102 ), self::ids( $results ) );
		$this->assertSame( 1, $results[0]->rank );
		$this->assertTrue( $results[1]->incomplete, 'One judge is not enough, however high the score.' );
		$this->assertNull( $results[1]->rank );
		$this->assertSame( 0, $results[2]->judges );
		$this->assertNull( $results[2]->score );
		$this->assertTrue( $results[2]->incomplete );
	}

	/**
	 * Scores for entries that aren't listed, such as withdrawn ones, are ignored.
	 */
	public function test_unlisted_entries_are_ignored(): void {
		$results = ResultsCalculator::calculate( self::percent(), array( 100 ), array( self::submission( 100, 1, 50 ), self::submission( 999, 1, 99 ) ), 1, false );

		$this->assertSame( array( 100 ), self::ids( $results ) );
	}

	/**
	 * Normalisation stops a lenient judge's entries beating a harsh judge's.
	 *
	 * Harsh judge: A 60, B 40. Lenient judge: B 90, C 80.
	 * Raw: C 80, B 65, A 60. As z-scores per judge: A +1, B (−1 + 1) ÷ 2 = 0, C −1.
	 */
	public function test_normalisation_evens_out_harsh_and_lenient_judges(): void {
		$entries     = array( 1, 2, 3 );
		$submissions = array(
			self::submission( 1, 10, 60 ),
			self::submission( 2, 10, 40 ),
			self::submission( 2, 20, 90 ),
			self::submission( 3, 20, 80 ),
		);

		$raw        = ResultsCalculator::calculate( self::percent(), $entries, $submissions, 1, false );
		$normalised = ResultsCalculator::calculate( self::percent(), $entries, $submissions, 1, true );

		$this->assertSame( array( 3, 2, 1 ), self::ids( $raw ) );
		$this->assertSame( array( 1, 2, 3 ), self::ids( $normalised ) );

		// Back on the category's scale: overall mean 67.5 plus z × overall standard deviation √368.75.
		$this->assertEqualsWithDelta( 67.5 + sqrt( 368.75 ), $normalised[0]->score, 0.0001 );
		$this->assertEqualsWithDelta( 67.5, $normalised[1]->score, 0.0001 );
		$this->assertEqualsWithDelta( 60.0, $normalised[0]->raw_score, 0.0001, 'The raw score is still reported.' );
	}

	/**
	 * A judge who scored only one entry, or gave every entry the same score, adds nothing to the normalised score.
	 */
	public function test_normalisation_with_no_spread(): void {
		$results = ResultsCalculator::calculate(
			self::percent(),
			array( 1, 2 ),
			array(
				self::submission( 1, 10, 70 ),
				self::submission( 2, 10, 70 ),
				self::submission( 1, 20, 90 ),
			),
			1,
			true
		);

		// Both judges add z = 0 everywhere, so both entries sit at the overall mean, (70 + 70 + 90) ÷ 3.
		$this->assertEqualsWithDelta( 230 / 3, $results[0]->score, 0.0001 );
		$this->assertEqualsWithDelta( 230 / 3, $results[1]->score, 0.0001 );
		// The tie-break then uses the raw criterion means: entry 1 averages 80, entry 2 averages 70.
		$this->assertSame( array( 1, 2 ), self::ids( $results ) );
		$this->assertFalse( $results[0]->tied );
	}

	/**
	 * Equal scores are separated by the higher mean on the highest-weighted criterion.
	 *
	 * Entry 1: Impact 8, Innovation 2 → (0.8 × 2 + 0.4) ÷ 3 = 66.67.
	 * Entry 2: Impact 6, Innovation 4 → (0.6 × 2 + 0.8) ÷ 3 = 66.67, but lower on Impact.
	 */
	public function test_default_tiebreak_uses_the_highest_weighted_criterion(): void {
		$results = ResultsCalculator::calculate(
			self::criteria(),
			array( 2, 1 ),
			array(
				array(
					'entry_id' => 1,
					'judge_id' => 1,
					'scores'   => array(
						1 => 8,
						2 => 2,
					),
				),
				array(
					'entry_id' => 2,
					'judge_id' => 1,
					'scores'   => array(
						1 => 6,
						2 => 4,
					),
				),
			),
			1,
			false
		);

		$this->assertEqualsWithDelta( $results[0]->score, $results[1]->score, 0.0001 );
		$this->assertSame( array( 1, 2 ), self::ids( $results ) );
		$this->assertSame( array( 1, 2 ), array_map( static fn ( EntryResult $r ): ?int => $r->rank, $results ) );
		$this->assertFalse( $results[0]->tied );
	}

	/**
	 * A tie the tie-break can't separate is shared and flagged, and the next rank is skipped.
	 */
	public function test_unresolved_ties_share_a_rank(): void {
		$results = ResultsCalculator::calculate(
			self::percent(),
			array( 1, 2, 3 ),
			array( self::submission( 1, 1, 70 ), self::submission( 2, 1, 70 ), self::submission( 3, 1, 50 ) ),
			1,
			false
		);

		$this->assertSame( array( 1, 1, 3 ), array_map( static fn ( EntryResult $r ): ?int => $r->rank, $results ) );
		$this->assertSame( array( true, true, false ), array_map( static fn ( EntryResult $r ): bool => $r->tied, $results ) );
	}

	/**
	 * A custom tie-break replaces the default.
	 */
	public function test_custom_tiebreak(): void {
		$results = ResultsCalculator::calculate(
			self::percent(),
			array( 1, 2 ),
			array( self::submission( 1, 1, 70 ), self::submission( 2, 1, 70 ) ),
			1,
			false,
			static fn ( EntryResult $a, EntryResult $b ): int => $b->entry_id <=> $a->entry_id
		);

		$this->assertSame( array( 2, 1 ), self::ids( $results ) );
		$this->assertFalse( $results[0]->tied );
	}

	/**
	 * Results survive a round trip through the cache format.
	 */
	public function test_results_round_trip_through_arrays(): void {
		$result = new EntryResult( 5, 3, 71.5, 70.25, 4.5, array( 1 => 80.0 ), 2, true, false );

		$this->assertEquals( $result, EntryResult::from_array( $result->to_array() ) );
	}

	/**
	 * One judge's submission for a single-criterion category.
	 *
	 * @param int $entry Entry ID.
	 * @param int $judge Judge ID.
	 * @param int $score Score out of 100.
	 * @return array{entry_id: int, judge_id: int, scores: array<int, int>}
	 */
	private static function submission( int $entry, int $judge, int $score ): array {
		return array(
			'entry_id' => $entry,
			'judge_id' => $judge,
			'scores'   => array( 1 => $score ),
		);
	}

	/**
	 * Entry IDs in result order.
	 *
	 * @param array<int, EntryResult> $results Results.
	 * @return array<int, int>
	 */
	private static function ids( array $results ): array {
		return array_map( static fn ( EntryResult $r ): int => $r->entry_id, $results );
	}
}
