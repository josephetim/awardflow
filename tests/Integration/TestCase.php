<?php
/**
 * Base class for integration tests.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use AwardFlow\PostTypes\Registrar;
use WP_UnitTestCase;

/**
 * Gives every test the same starting state on every supported WordPress version.
 *
 * After each test, the WordPress test library unregisters every meta key.
 * Since WordPress 7.2 it restores them. Before that, registered meta and its
 * defaults would vanish after the first test.
 */
abstract class TestCase extends WP_UnitTestCase {

	/**
	 * Registers the category meta again.
	 */
	public function set_up(): void {
		parent::set_up();

		( new Registrar() )->register_category_meta();
	}
}
