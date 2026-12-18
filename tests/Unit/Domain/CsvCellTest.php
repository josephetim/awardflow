<?php
/**
 * Tests for safe CSV cells.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\CsvCell;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\CsvCell.
 */
final class CsvCellTest extends TestCase {

	/**
	 * Text that a spreadsheet would run as a formula gets a leading apostrophe.
	 *
	 * @dataProvider formulas
	 *
	 * @param string $value Dangerous value.
	 */
	public function test_formulas_are_neutralised( string $value ): void {
		$this->assertSame( "'" . $value, CsvCell::safe( $value ) );
	}

	/**
	 * Values that start a formula.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function formulas(): array {
		return array(
			'equals'          => array( '=HYPERLINK("http://example.com","Click")' ),
			'plus'            => array( '+1+1' ),
			'minus'           => array( '-2+3' ),
			'at'              => array( '@SUM(A1:A2)' ),
			'tab'             => array( "\t=1+1" ),
			'carriage return' => array( "\r=1+1" ),
		);
	}

	/**
	 * Ordinary values, and real numbers, are unchanged.
	 */
	public function test_ordinary_values_are_unchanged(): void {
		$this->assertSame( 'Ada Example', CsvCell::safe( 'Ada Example' ) );
		$this->assertSame( 'a=b', CsvCell::safe( 'a=b' ) );
		$this->assertSame( '-3', CsvCell::safe( -3 ) );
		$this->assertSame( '4.5', CsvCell::safe( 4.5 ) );
		$this->assertSame( '', CsvCell::safe( null ) );
		$this->assertSame( '1', CsvCell::safe( true ) );
	}

	/**
	 * A whole row is protected.
	 */
	public function test_row(): void {
		$this->assertSame( array( '7', "'=1", 'ok' ), CsvCell::row( array( 7, '=1', 'ok' ) ) );
	}
}
