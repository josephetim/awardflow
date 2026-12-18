<?php
/**
 * Tests for score validation.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\Criterion;
use AwardFlow\Domain\ScoreRules;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\ScoreRules.
 */
final class ScoreRulesTest extends TestCase {

	/**
	 * Two criteria, scored out of 10 and 5.
	 *
	 * @return array<int, Criterion>
	 */
	private static function criteria(): array {
		return array(
			new Criterion( 1, 7, 'Impact', '', 2.0, 10, 1 ),
			new Criterion( 2, 7, 'Innovation', '', 1.0, 5, 2 ),
		);
	}

	/**
	 * Scores within range are accepted as integers, with trimmed comments.
	 */
	public function test_valid_scores_are_accepted(): void {
		$result = ScoreRules::validate(
			self::criteria(),
			array(
				1 => '10',
				2 => ' 0 ',
			),
			array( 1 => ' Strong ' ),
			true
		);

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame(
			array(
				1 => 10,
				2 => 0,
			),
			$result['scores']
		);
		$this->assertSame(
			array(
				1 => 'Strong',
				2 => '',
			),
			$result['comments']
		);
	}

	/**
	 * A draft may leave criteria blank; a submission may not.
	 */
	public function test_blank_scores_are_allowed_only_in_drafts(): void {
		$draft  = ScoreRules::validate( self::criteria(), array( 1 => '6' ), array(), false );
		$submit = ScoreRules::validate( self::criteria(), array( 1 => '6' ), array(), true );

		$this->assertSame( array(), $draft['errors'] );
		$this->assertSame( array( 1 => 6 ), $draft['scores'] );
		$this->assertSame( array( 2 => 'score_required' ), $submit['errors'] );
	}

	/**
	 * Scores outside 0 to the maximum, or not whole numbers, are refused.
	 *
	 * @dataProvider bad_scores
	 *
	 * @param mixed $score Submitted score for the criterion out of 5.
	 */
	public function test_bad_scores_are_refused( mixed $score ): void {
		$result = ScoreRules::validate(
			self::criteria(),
			array(
				1 => '5',
				2 => $score,
			),
			array(),
			false
		);

		$this->assertSame( array( 2 => 'score_range' ), $result['errors'] );
		$this->assertArrayNotHasKey( 2, $result['scores'] );
	}

	/**
	 * Values that aren't a whole number from 0 to 5.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_scores(): array {
		return array(
			'above maximum' => array( '6' ),
			'negative'      => array( '-1' ),
			'fraction'      => array( '2.5' ),
			'text'          => array( 'five' ),
			'array'         => array( array( '3' ) ),
			'exponent'      => array( '1e1' ),
		);
	}

	/**
	 * A draft comment needs a score, because comments are stored with their score.
	 */
	public function test_a_comment_needs_a_score(): void {
		$result = ScoreRules::validate( self::criteria(), array( 1 => '5' ), array( 2 => 'Promising' ), false );

		$this->assertSame( array( 2 => 'comment_needs_score' ), $result['errors'] );
	}

	/**
	 * Comments over the limit are refused.
	 */
	public function test_long_comments_are_refused(): void {
		$result = ScoreRules::validate(
			self::criteria(),
			array(
				1 => '5',
				2 => '5',
			),
			array( 1 => str_repeat( 'a', ScoreRules::MAX_COMMENT_LENGTH + 1 ) ),
			false
		);

		$this->assertSame( array( 1 => 'comment_too_long' ), $result['errors'] );
	}

	/**
	 * Scores for criteria that aren't in the category are ignored.
	 */
	public function test_unknown_criteria_are_ignored(): void {
		$result = ScoreRules::validate(
			self::criteria(),
			array(
				1  => '5',
				2  => '5',
				99 => '3',
			),
			array( 99 => 'x' ),
			true
		);

		$this->assertSame(
			array(
				1 => 5,
				2 => 5,
			),
			$result['scores']
		);
	}
}
