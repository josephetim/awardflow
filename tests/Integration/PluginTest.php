<?php
/**
 * Tests that the plugin loads correctly inside WordPress.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration;

use AwardFlow\Plugin;
use AwardFlow\Requirements;
use WP_UnitTestCase;

/**
 * Covers awardflow.php, AwardFlow\Plugin and the requirements notice.
 */
final class PluginTest extends WP_UnitTestCase {

	/**
	 * Keeps the version in the plugin header and the constant the same.
	 */
	public function test_version_constant_matches_plugin_header(): void {
		$header = get_file_data( AWARDFLOW_PLUGIN_FILE, array( 'version' => 'Version' ) );

		$this->assertSame( $header['version'], AWARDFLOW_VERSION );
	}

	/**
	 * Keeps the minimum versions in the header and in the runtime check the same.
	 */
	public function test_header_minimums_match_the_runtime_check(): void {
		$header = get_file_data(
			AWARDFLOW_PLUGIN_FILE,
			array(
				'php' => 'Requires PHP',
				'wp'  => 'Requires at least',
			)
		);

		$this->assertSame( $header['php'], AWARDFLOW_MIN_PHP );
		$this->assertSame( $header['wp'], AWARDFLOW_MIN_WP );
	}

	/**
	 * Booting again must not add the same hooks a second time.
	 */
	public function test_booting_twice_registers_hooks_once(): void {
		global $wp_filter;

		$plugin = Plugin::boot( AWARDFLOW_PLUGIN_FILE );
		$before = count( $wp_filter['init']->callbacks[10] );

		$this->assertSame( $plugin, Plugin::boot( AWARDFLOW_PLUGIN_FILE ) );
		$this->assertSame( 10, has_action( 'init', array( $plugin, 'load_textdomain' ) ) );
		$this->assertCount( $before, $wp_filter['init']->callbacks[10] );
	}

	/**
	 * Shows the requirements notice only to users who can manage plugins.
	 */
	public function test_requirements_notice_is_only_shown_to_administrators(): void {
		remove_all_actions( 'admin_notices' );
		Requirements::show_notice_on_admin( ( new Requirements( '8.1', '6.5' ) )->problems( '8.0.30', '7.2' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', get_echo( 'do_action', array( 'admin_notices' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'needs PHP 8.1 or later, and this site uses PHP 8.0.30', get_echo( 'do_action', array( 'admin_notices' ) ) );
	}

	/**
	 * Integration results only count if they come from real MySQL.
	 */
	public function test_database_is_mysql(): void {
		global $wpdb;

		$version = (string) $wpdb->get_var( 'SELECT VERSION()' );

		$this->assertStringNotContainsStringIgnoringCase( 'mariadb', $version );
		$this->assertTrue( version_compare( $version, '8.0', '>=' ), "Expected MySQL 8.0 or later, got {$version}." );
	}
}
