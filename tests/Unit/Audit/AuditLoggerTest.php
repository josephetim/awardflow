<?php
/**
 * Tests for audit context cleaning.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Audit;

use AwardFlow\Audit\AuditLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Audit\AuditLogger::safe_context().
 */
final class AuditLoggerTest extends TestCase {

	/**
	 * IDs and codes are kept. Names, emails, free text and arrays are dropped.
	 */
	public function test_only_ids_and_codes_are_kept(): void {
		$context = AuditLogger::safe_context(
			array(
				'category_id' => 12,
				'from'        => 'awardflow_submitted',
				'has_reason'  => true,
				'judge_id'    => null,
				'email'       => 'ada@example.com',
				'name'        => 'Ada Example',
				'reason'      => 'Not eligible because of their start date',
				'nested'      => array( 'a' => 1 ),
				'too_long'    => str_repeat( 'a', 65 ),
			)
		);

		$this->assertSame(
			array(
				'category_id' => 12,
				'from'        => 'awardflow_submitted',
				'has_reason'  => true,
				'judge_id'    => null,
			),
			$context
		);
	}
}
