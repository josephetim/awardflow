<?php
/**
 * Tests that post type and status names fit in the WordPress database.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\PostTypes;

use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use PHPUnit\Framework\TestCase;

/**
 * Covers the names in PostType and EntryStatus.
 */
final class NameLengthTest extends TestCase {

	/**
	 * Size of the post_type and post_status columns in wp_posts.
	 */
	private const MAX_LENGTH = 20;

	/**
	 * Names that are too long can't be stored.
	 *
	 * @dataProvider names
	 *
	 * @param string $name Post type or status name.
	 */
	public function test_name_fits_in_its_database_column( string $name ): void {
		$length = strlen( $name );

		$this->assertLessThanOrEqual( self::MAX_LENGTH, $length, "{$name} has {$length} characters." );
	}

	/**
	 * Every post type and status name. New cases are picked up automatically.
	 *
	 * @return array<string, array{string}>
	 */
	public static function names(): array {
		$names = array();

		foreach ( array( ...PostType::cases(), ...EntryStatus::cases() ) as $name ) {
			$names[ $name->value ] = array( $name->value );
		}

		return $names;
	}
}
