<?php
/**
 * Tests for criteria validation.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\CriteriaRules;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\CriteriaRules.
 */
final class CriteriaRulesTest extends TestCase {

	/**
	 * Valid rows become criteria in order, keeping their IDs; blank rows are skipped.
	 */
	public function test_valid_rows_become_criteria(): void {
		$result = CriteriaRules::parse(
			7,
			array(
				self::row( 'Impact', '2', '10', '4' ),
				self::row( '', '', '' ),
				self::row( ' Innovation ', '1.5', '5' ),
			)
		);

		$this->assertSame( array(), $result['errors'] );
		$this->assertCount( 2, $result['criteria'] );

		[ $impact, $innovation ] = $result['criteria'];
		$this->assertSame( 4, $impact->id );
		$this->assertSame( 7, $impact->category_id );
		$this->assertSame( 2.0, $impact->weight );
		$this->assertSame( 10, $impact->max_score );
		$this->assertSame( 1, $impact->sort_order );
		$this->assertSame( 0, $innovation->id );
		$this->assertSame( 'Innovation', $innovation->label );
		$this->assertSame( 1.5, $innovation->weight );
		$this->assertSame( 2, $innovation->sort_order );
	}

	/**
	 * Each bad row is reported by its number, and nothing is returned to save.
	 *
	 * @dataProvider bad_rows
	 *
	 * @param array<string, string> $row  Submitted row.
	 * @param string                $code Expected problem.
	 */
	public function test_bad_rows_are_reported( array $row, string $code ): void {
		$result = CriteriaRules::parse( 7, array( self::row( 'Impact', '1', '10' ), $row ) );

		$this->assertSame( array( 2 => $code ), $result['errors'] );
		$this->assertSame( array(), $result['criteria'] );
	}

	/**
	 * Rows with one problem each.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function bad_rows(): array {
		return array(
			'missing label'  => array( self::row( '', '1', '10' ), 'label_required' ),
			'long label'     => array( self::row( str_repeat( 'a', 192 ), '1', '10' ), 'label_too_long' ),
			'zero weight'    => array( self::row( 'Impact', '0', '10' ), 'weight_range' ),
			'huge weight'    => array( self::row( 'Impact', '101', '10' ), 'weight_range' ),
			'text weight'    => array( self::row( 'Impact', 'lots', '10' ), 'weight_range' ),
			'zero max'       => array( self::row( 'Impact', '1', '0' ), 'max_score_range' ),
			'huge max'       => array( self::row( 'Impact', '1', '101' ), 'max_score_range' ),
			'fractional max' => array( self::row( 'Impact', '1', '7.5' ), 'max_score_range' ),
		);
	}

	/**
	 * A category can't have more than the maximum number of criteria.
	 */
	public function test_too_many_criteria_are_refused(): void {
		$rows   = array_map( static fn ( int $i ): array => self::row( 'Criterion ' . $i, '1', '10' ), range( 1, CriteriaRules::MAX_CRITERIA + 1 ) );
		$result = CriteriaRules::parse( 7, $rows );

		$this->assertSame( array( 0 => 'too_many' ), $result['errors'] );
	}

	/**
	 * A form row.
	 *
	 * @param string $label  Label.
	 * @param string $weight Weight.
	 * @param string $max    Maximum score.
	 * @param string $id     Existing criterion ID.
	 * @return array<string, string>
	 */
	private static function row( string $label, string $weight, string $max, string $id = '' ): array {
		return array(
			'id'          => $id,
			'label'       => $label,
			'description' => '',
			'weight'      => $weight,
			'max_score'   => $max,
		);
	}
}
