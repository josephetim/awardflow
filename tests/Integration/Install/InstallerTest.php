<?php
/**
 * Tests for installing and upgrading the database.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Install;

use AwardFlow\Install\Installer;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Schema;
use AwardFlow\Install\Tables;
use AwardFlow\Tests\Integration\TestCase;
use wpdb;

/**
 * Covers AwardFlow\Install\Installer and AwardFlow\Install\Schema.
 */
final class InstallerTest extends TestCase {

	use SchemaHelpers;

	/**
	 * Throwaway tables for this test.
	 *
	 * @var Tables
	 */
	private Tables $tables;

	/**
	 * Starts every test with no tables and no stored version.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->tables = $this->throwaway_tables();
		$this->drop_tables( $this->tables );
		delete_option( Installer::VERSION_OPTION );
		delete_option( Installer::ERROR_OPTION );
		delete_option( Installer::LOCK_OPTION );
	}

	/**
	 * Removes the throwaway tables.
	 */
	public function tear_down(): void {
		$this->drop_tables( $this->tables );

		parent::tear_down();
	}

	/**
	 * A fresh install creates every table with the indexes the queries depend on.
	 */
	public function test_fresh_install_creates_every_table_with_its_indexes(): void {
		$this->installer()->maybe_upgrade();

		$this->assertSame( Schema::VERSION, (int) get_option( Installer::VERSION_OPTION ) );

		$expected = array(
			$this->tables->entries()     => array(
				'PRIMARY'         => array( 'entry_id' ),
				'nominator_email' => array( 'nominator_email' ),
				'nominee_email'   => array( 'nominee_email' ),
			),
			$this->tables->criteria()    => array(
				'PRIMARY'       => array( 'id' ),
				'category_sort' => array( 'category_id', 'sort_order' ),
			),
			$this->tables->assignments() => array(
				'PRIMARY'            => array( 'id' ),
				'category_status'    => array( 'category_id', 'status' ),
				'judge_status'       => array( 'judge_id', 'status' ),
				'unique:entry_judge' => array( 'entry_id', 'judge_id' ),
			),
			$this->tables->scores()      => array(
				'PRIMARY'                     => array( 'id' ),
				'entry'                       => array( 'entry_id' ),
				'judge'                       => array( 'judge_id' ),
				'unique:assignment_criterion' => array( 'assignment_id', 'criterion_id' ),
			),
			$this->tables->audit_log()   => array(
				'PRIMARY' => array( 'id' ),
				'created' => array( 'created_at' ),
				'object'  => array( 'object_type', 'object_id' ),
			),
		);

		foreach ( $expected as $table => $indexes ) {
			ksort( $indexes );
			$this->assertSame( $indexes, $this->indexes( $table ), "Indexes of {$table}" );
		}
	}

	/**
	 * Running the schema again changes nothing, so upgrades never touch tables that are current.
	 */
	public function test_schema_is_idempotent(): void {
		global $wpdb;

		$this->installer()->maybe_upgrade();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$this->assertSame( array(), dbDelta( ( new Schema( $wpdb, $this->tables ) )->statements() ) );
	}

	/**
	 * Upgrading from an older table adds the missing column and index and keeps existing rows.
	 */
	public function test_upgrade_adds_missing_columns_and_indexes_and_keeps_rows(): void {
		global $wpdb;

		$table = $this->tables->assignments();

		// The assignments table as an earlier version might have shipped it.
		$wpdb->query(
			(string) $wpdb->prepare(
				"CREATE TABLE %i (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				entry_id bigint unsigned NOT NULL,
				judge_id bigint unsigned NOT NULL,
				category_id bigint unsigned NOT NULL,
				status enum('assigned','conflicted','submitted','reopened') NOT NULL DEFAULT 'assigned',
				conflict_reason varchar(255) DEFAULT NULL,
				assigned_by bigint unsigned NOT NULL DEFAULT '0',
				assigned_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY entry_judge (entry_id,judge_id)
			)",
				$table
			)
		);
		$wpdb->insert(
			$table,
			array(
				'entry_id'    => 7,
				'judge_id'    => 8,
				'category_id' => 9,
				'assigned_at' => '2026-01-01 00:00:00',
			)
		);

		$this->installer()->maybe_upgrade();

		$this->assertContains( 'submitted_at', $this->columns( $table ) );
		$this->assertSame( array( 'judge_id', 'status' ), $this->indexes( $table )['judge_status'] );
		$this->assertSame( '7', $wpdb->get_var( (string) $wpdb->prepare( 'SELECT entry_id FROM %i WHERE judge_id = 8', $table ) ) );
		$this->assertSame( Schema::VERSION, (int) get_option( Installer::VERSION_OPTION ) );
		$this->assertFalse( get_option( Installer::LOCK_OPTION ) );

		/*
		 * MySQL commits the open transaction on ALTER TABLE, even for a temporary
		 * table, so this test can't be fully rolled back. Commit the rest too, so
		 * the database is left as a real upgrade leaves it: current version, no
		 * lock. Otherwise the lock row would stay and block later tests.
		 */
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Migrations newer than the stored version run once each, oldest first.
	 */
	public function test_migrations_run_once_in_version_order(): void {
		$ran        = array();
		$migrations = array(
			3 => static function () use ( &$ran ): void {
				$ran[] = 3;
			},
			1 => static function () use ( &$ran ): void {
				$ran[] = 1;
			},
			2 => static function () use ( &$ran ): void {
				$ran[] = 2;
			},
		);

		update_option( Installer::VERSION_OPTION, 1 );

		$this->installer( $migrations, 3 )->maybe_upgrade();
		$this->installer( $migrations, 3 )->maybe_upgrade();

		$this->assertSame( array( 2, 3 ), $ran );
		$this->assertSame( 3, (int) get_option( Installer::VERSION_OPTION ) );
	}

	/**
	 * A second request does nothing while the first one is upgrading.
	 */
	public function test_it_waits_while_another_request_holds_the_lock(): void {
		add_option( Installer::LOCK_OPTION, time() );

		$this->installer()->maybe_upgrade();

		$this->assertFalse( get_option( Installer::VERSION_OPTION ) );
		$this->assertFalse( $this->table_exists( $this->tables->entries() ) );
	}

	/**
	 * A lock left by a request that died does not block upgrades for ever.
	 */
	public function test_it_takes_over_a_stale_lock(): void {
		add_option( Installer::LOCK_OPTION, time() - HOUR_IN_SECONDS );

		$this->installer()->maybe_upgrade();

		$this->assertSame( Schema::VERSION, (int) get_option( Installer::VERSION_OPTION ) );
		$this->assertFalse( get_option( Installer::LOCK_OPTION ) );
	}

	/**
	 * If tables can't be created, the version stays behind so the next request retries,
	 * and administrators are told why.
	 */
	public function test_a_failed_install_is_retried_and_reported(): void {
		global $wpdb;

		$broken = new Tables( $wpdb, 'not a valid prefix ' );
		( new Installer( $wpdb, $broken, new Roles() ) )->maybe_upgrade();

		$this->assertFalse( get_option( Installer::VERSION_OPTION ) );
		$this->assertIsString( get_option( Installer::ERROR_OPTION ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'could not set up its database tables', get_echo( array( self::installer_for( $broken ), 'render_error_notice' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', get_echo( array( self::installer_for( $broken ), 'render_error_notice' ) ) );
	}

	/**
	 * The real tables were created when the plugin loaded for this test run.
	 */
	public function test_the_plugin_installed_its_real_tables(): void {
		global $wpdb;

		foreach ( ( new Tables( $wpdb ) )->all() as $table ) {
			$this->assertTrue( $this->table_exists( $table ), "{$table} exists" );
		}
	}

	/**
	 * An installer for the throwaway tables.
	 *
	 * @param array<int, callable(wpdb, Tables): void> $migrations     Migrations to run.
	 * @param int                                      $target_version Version to upgrade to.
	 */
	private function installer( array $migrations = array(), int $target_version = Schema::VERSION ): Installer {
		global $wpdb;

		return new Installer( $wpdb, $this->tables, new Roles(), $migrations, $target_version );
	}

	/**
	 * An installer for the given tables.
	 *
	 * @param Tables $tables Table names.
	 */
	private static function installer_for( Tables $tables ): Installer {
		global $wpdb;

		return new Installer( $wpdb, $tables, new Roles() );
	}
}
