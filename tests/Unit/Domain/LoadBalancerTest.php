<?php
/**
 * Tests for spreading judges across entries.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\LoadBalancer;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\LoadBalancer.
 */
final class LoadBalancerTest extends TestCase {

	/**
	 * Six entries, two judges each, from a pool of four: every judge gets three.
	 */
	public function test_work_is_spread_evenly(): void {
		$entries = array_fill_keys( range( 1, 6 ), array() );
		$plan    = LoadBalancer::plan( $entries, array(), array_fill_keys( array( 10, 11, 12, 13 ), 0 ), 2 );

		$this->assertCount( 12, $plan['assign'] );
		$this->assertSame( array(), $plan['short'] );
		$this->assertSame( array_fill_keys( array( 10, 11, 12, 13 ), 3 ), self::loads( $plan['assign'] ) );
	}

	/**
	 * No entry gets the same judge twice.
	 */
	public function test_an_entry_never_gets_a_judge_twice(): void {
		$plan = LoadBalancer::plan( array_fill_keys( range( 1, 5 ), array() ), array(), array_fill_keys( array( 10, 11, 12 ), 0 ), 3 );

		foreach ( range( 1, 5 ) as $entry ) {
			$judges = array_column( array_filter( $plan['assign'], static fn ( array $row ): bool => $entry === $row['entry_id'] ), 'judge_id' );
			$this->assertCount( 3, array_unique( $judges ) );
		}
	}

	/**
	 * A judge already on an entry, or who declared a conflict on it, isn't chosen for it.
	 */
	public function test_judges_already_on_the_entry_are_skipped(): void {
		$plan = LoadBalancer::plan(
			array( 1 => array( 10 ) ),
			array( 1 => 0 ),
			array(
				10 => 0,
				11 => 5,
			),
			1
		);

		$this->assertSame(
			array(
				array(
					'entry_id' => 1,
					'judge_id' => 11,
				),
			),
			$plan['assign']
		);
	}

	/**
	 * Existing work counts: the least-loaded judge goes first, the lowest ID on a tie.
	 */
	public function test_existing_loads_are_respected(): void {
		$plan = LoadBalancer::plan(
			array(
				1 => array(),
				2 => array(),
			),
			array(),
			array(
				10 => 4,
				11 => 1,
				12 => 1,
			),
			1
		);

		$this->assertSame(
			array(
				array(
					'entry_id' => 1,
					'judge_id' => 11,
				),
				array(
					'entry_id' => 2,
					'judge_id' => 12,
				),
			),
			$plan['assign']
		);
	}

	/**
	 * Entries that already have enough active judges get none.
	 */
	public function test_full_entries_are_left_alone(): void {
		$plan = LoadBalancer::plan(
			array(
				1 => array( 10, 11 ),
				2 => array( 10 ),
			),
			array(
				1 => 2,
				2 => 1,
			),
			array(
				10 => 2,
				11 => 1,
				12 => 0,
			),
			2
		);

		$this->assertSame(
			array(
				array(
					'entry_id' => 2,
					'judge_id' => 12,
				),
			),
			$plan['assign']
		);
	}

	/**
	 * When the pool is too small, entries say how many judges they still need.
	 */
	public function test_a_small_pool_reports_the_shortfall(): void {
		$plan = LoadBalancer::plan(
			array(
				1 => array(),
				2 => array( 10 ),
			),
			array( 2 => 0 ),
			array(
				10 => 0,
				11 => 0,
			),
			3
		);

		$this->assertSame(
			array(
				1 => 1,
				2 => 2,
			),
			$plan['short']
		);
		$this->assertCount( 3, $plan['assign'] );
	}

	/**
	 * An empty pool assigns nothing.
	 */
	public function test_an_empty_pool_assigns_nothing(): void {
		$plan = LoadBalancer::plan( array( 1 => array() ), array(), array(), 2 );

		$this->assertSame( array(), $plan['assign'] );
		$this->assertSame( array( 1 => 2 ), $plan['short'] );
	}

	/**
	 * Assignments per judge.
	 *
	 * @param array<int, array{entry_id: int, judge_id: int}> $assign Planned assignments.
	 * @return array<int, int>
	 */
	private static function loads( array $assign ): array {
		$loads = array_count_values( array_column( $assign, 'judge_id' ) );
		ksort( $loads );

		return $loads;
	}
}
