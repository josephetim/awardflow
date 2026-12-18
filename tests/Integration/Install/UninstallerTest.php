<?php
/**
 * Tests for uninstalling.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Install;

use AwardFlow\Capabilities;
use AwardFlow\Install\Installer;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\Install\Uninstaller;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Install\Uninstaller.
 */
final class UninstallerTest extends TestCase {

	use SchemaHelpers;

	/**
	 * Throwaway tables for this test.
	 *
	 * @var Tables
	 */
	private Tables $tables;

	/**
	 * Installs the throwaway tables.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$this->tables = $this->throwaway_tables();
		$this->drop_tables( $this->tables );
		delete_option( Installer::VERSION_OPTION );
		( new Installer( $wpdb, $this->tables, new Roles() ) )->maybe_upgrade();
	}

	/**
	 * Puts the roles back for the next test, and removes the throwaway tables.
	 */
	public function tear_down(): void {
		( new Roles() )->install();
		$this->drop_tables( $this->tables );

		parent::tear_down();
	}

	/**
	 * By default, uninstalling removes roles and capabilities but keeps all data.
	 */
	public function test_data_is_kept_unless_the_setting_is_on(): void {
		$category = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );

		$this->uninstaller()->uninstall();

		$this->assert_roles_and_capabilities_removed();
		$this->assertNotNull( get_post( $category ) );
		$this->assertNotFalse( get_option( Installer::VERSION_OPTION ) );

		foreach ( $this->tables->all() as $table ) {
			$this->assertTrue( $this->table_exists( $table ), "{$table} is kept" );
		}
	}

	/**
	 * With the setting on, uninstalling also deletes posts, tables, options and transients.
	 */
	public function test_everything_is_deleted_when_the_setting_is_on(): void {
		$category = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );
		$entry    = self::factory()->post->create(
			array(
				'post_type'   => PostType::Entry->value,
				'post_status' => EntryStatus::Submitted->value,
				'post_parent' => $category,
			)
		);
		add_post_meta( $entry, 'awardflow_example', 'value' );
		$unrelated = self::factory()->post->create();

		update_option( Uninstaller::SETTINGS_OPTION, array( 'delete_data_on_uninstall' => true ) );
		set_transient( 'awardflow_example', 'value' );
		update_option( 'awardflow_unrelated_plugin_option', 'value' );

		$this->uninstaller()->uninstall();

		$this->assert_roles_and_capabilities_removed();
		$this->assertNull( get_post( $category ) );
		$this->assertNull( get_post( $entry ) );
		$this->assertSame( array(), get_post_meta( $entry ) );
		$this->assertNotNull( get_post( $unrelated ), 'Other posts are not touched.' );
		$this->assertFalse( get_option( Installer::VERSION_OPTION ) );
		$this->assertFalse( get_option( Uninstaller::SETTINGS_OPTION ) );
		$this->assertFalse( get_transient( 'awardflow_example' ) );

		global $wpdb;
		$this->assertNotFalse( get_option( $wpdb->prefix . 'user_roles' ), 'The site keeps its roles, even when its table prefix starts with awardflow_.' );
		$this->assertSame( 'value', get_option( 'awardflow_unrelated_plugin_option' ), 'Options are deleted by name, not by pattern.' );

		foreach ( $this->tables->all() as $table ) {
			$this->assertFalse( $this->table_exists( $table ), "{$table} is dropped" );
		}
	}

	/**
	 * Checks that no role is left with a plugin capability.
	 */
	private function assert_roles_and_capabilities_removed(): void {
		$this->assertNull( get_role( Roles::JUDGE ) );
		$this->assertNull( get_role( Roles::MANAGER ) );

		foreach ( wp_roles()->role_objects as $name => $role ) {
			foreach ( Capabilities::ALL as $cap ) {
				$this->assertFalse( $role->has_cap( $cap ), "{$name} no longer has {$cap}" );
			}
		}
	}

	/**
	 * An uninstaller for the throwaway tables.
	 */
	private function uninstaller(): Uninstaller {
		global $wpdb;

		return new Uninstaller( $wpdb, $this->tables, new Roles() );
	}
}
