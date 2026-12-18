<?php
/**
 * Tests for entry status transitions.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\EntryStatusTransitions;
use AwardFlow\PostTypes\EntryStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\EntryStatusTransitions.
 */
final class EntryStatusTransitionsTest extends TestCase {

	/**
	 * Every status has a rule, and no status moves to itself.
	 */
	public function test_every_status_has_rules_and_none_loops(): void {
		foreach ( EntryStatus::cases() as $status ) {
			$this->assertArrayHasKey( $status->value, EntryStatusTransitions::map() );
			$this->assertFalse( EntryStatusTransitions::allowed( $status, $status ), $status->value );
		}
	}

	/**
	 * The main path through review works, and shortcuts don't.
	 */
	public function test_review_path(): void {
		$this->assertTrue( EntryStatusTransitions::allowed( EntryStatus::Submitted, EntryStatus::Eligible ) );
		$this->assertTrue( EntryStatusTransitions::allowed( EntryStatus::Eligible, EntryStatus::Shortlist ) );
		$this->assertTrue( EntryStatusTransitions::allowed( EntryStatus::Shortlist, EntryStatus::Winner ) );

		$this->assertFalse( EntryStatusTransitions::allowed( EntryStatus::Submitted, EntryStatus::Winner ) );
		$this->assertFalse( EntryStatusTransitions::allowed( EntryStatus::Submitted, EntryStatus::Shortlist ) );
		$this->assertFalse( EntryStatusTransitions::allowed( EntryStatus::Ineligible, EntryStatus::Shortlist ) );
	}

	/**
	 * Only marking ineligible needs a reason.
	 */
	public function test_only_ineligible_needs_a_reason(): void {
		foreach ( EntryStatus::cases() as $status ) {
			$this->assertSame( EntryStatus::Ineligible === $status, EntryStatusTransitions::needs_reason( $status ), $status->value );
		}
	}
}
