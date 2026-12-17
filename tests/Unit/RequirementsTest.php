<?php
/**
 * Tests for the minimum version checks.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit;

use AwardFlow\Requirements;
use PHPUnit\Framework\TestCase;

/**
 * Covers AwardFlow\Requirements.
 */
final class RequirementsTest extends TestCase {

	/**
	 * Reports exactly the requirements that are not met.
	 *
	 * @dataProvider versions
	 *
	 * @param string   $php      Current PHP version.
	 * @param string   $wp       Current WordPress version.
	 * @param string[] $expected Names of the unmet requirements.
	 */
	public function test_it_reports_unmet_requirements( string $php, string $wp, array $expected ): void {
		$problems = ( new Requirements( '8.1', '6.5' ) )->problems( $php, $wp );

		$this->assertSame( $expected, array_column( $problems, 'name' ) );
	}

	/**
	 * Version combinations and the problems they should produce.
	 *
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function versions(): array {
		return array(
			'exact minimums'           => array( '8.1.0', '6.5', array() ),
			'newer versions'           => array( '8.5.1', '7.2', array() ),
			'two-digit minor versions' => array( '8.10.0', '6.10', array() ),
			'old PHP'                  => array( '8.0.30', '7.2', array( 'php' ) ),
			'old WordPress'            => array( '8.1.0', '6.4.5', array( 'wp' ) ),
			'both too old'             => array( '7.4.33', '5.9', array( 'php', 'wp' ) ),
			'pre-release of minimum'   => array( '8.1.0', '6.5-RC1', array() ),
			'pre-release below it'     => array( '8.1.0', '6.4-beta2', array( 'wp' ) ),
		);
	}

	/**
	 * Includes both versions, so the notice can tell the administrator what to change.
	 */
	public function test_a_problem_names_the_required_and_current_versions(): void {
		$problems = ( new Requirements( '8.1', '6.5' ) )->problems( '8.0.30', '7.2' );

		$this->assertSame(
			array(
				array(
					'name'     => 'php',
					'required' => '8.1',
					'current'  => '8.0.30',
				),
			),
			$problems
		);
	}
}
