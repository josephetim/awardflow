<?php
/**
 * Database installs and upgrades.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Install;

use wpdb;

/**
 * Brings the database up to the current schema version.
 *
 * Runs on activation, and on `plugins_loaded` whenever the stored version is
 * behind the code. That second path also covers updates that skip activation,
 * and every site of a network activation.
 */
final class Installer {

	public const VERSION_OPTION = 'awardflow_db_version';
	public const ERROR_OPTION   = 'awardflow_install_error';
	public const LOCK_OPTION    = 'awardflow_upgrade_lock';

	/**
	 * A lock older than this is assumed to belong to a request that died.
	 */
	private const LOCK_TIMEOUT = 600;

	/**
	 * Sets the dependencies.
	 *
	 * @param wpdb                                     $wpdb           Database connection.
	 * @param Tables                                   $tables         Table names.
	 * @param Roles                                    $roles          Roles and capabilities.
	 * @param array<int, callable(wpdb, Tables): void> $migrations     Data changes, keyed by the schema version that introduces them.
	 * @param int                                      $target_version Version to upgrade to.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly Tables $tables,
		private readonly Roles $roles,
		private readonly array $migrations = array(),
		private readonly int $target_version = Schema::VERSION,
	) {}

	/**
	 * Upgrades if the stored schema version is behind.
	 */
	public function maybe_upgrade(): void {
		if ( $this->stored_version() >= $this->target_version ) {
			return;
		}

		if ( ! $this->acquire_lock() ) {
			return;
		}

		try {
			$this->upgrade();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Shows administrators why the tables could not be created.
	 */
	public function render_error_notice(): void {
		$error = get_option( self::ERROR_OPTION );

		if ( ! is_string( $error ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: database error message. */
					__( 'AwardFlow could not set up its database tables, and will try again on the next page load. The database said: %s', 'awardflow' ),
					$error
				)
			)
		);
	}

	/**
	 * Runs dbDelta, then any migrations newer than the stored version.
	 */
	private function upgrade(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$from = $this->stored_version();

		$suppress = $this->wpdb->suppress_errors();
		dbDelta( ( new Schema( $this->wpdb, $this->tables ) )->statements() );
		$this->wpdb->suppress_errors( $suppress );

		if ( array() !== $this->missing_tables() ) {
			$reason = '' !== $this->wpdb->last_error ? $this->wpdb->last_error : 'Unknown error.';
			update_option( self::ERROR_OPTION, $reason, false );
			return;
		}

		$migrations = $this->migrations;
		ksort( $migrations );

		foreach ( $migrations as $version => $migration ) {
			if ( $version > $from && $version <= $this->target_version ) {
				$migration( $this->wpdb, $this->tables );
				update_option( self::VERSION_OPTION, $version, true );
			}
		}

		$this->roles->install();

		update_option( self::VERSION_OPTION, $this->target_version, true );
		delete_option( self::ERROR_OPTION );
	}

	/**
	 * Lists tables that don't exist.
	 *
	 * Uses DESCRIBE rather than SHOW TABLES, because it also sees temporary tables.
	 *
	 * @return list<string>
	 */
	private function missing_tables(): array {
		$wpdb     = $this->wpdb;
		$missing  = array();
		$suppress = $wpdb->suppress_errors();

		foreach ( $this->tables->all() as $table ) {
			if ( ! $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ) ) ) {
				$missing[] = $table;
			}
		}

		$wpdb->suppress_errors( $suppress );

		return $missing;
	}

	/**
	 * The schema version in the database, or 0 if nothing is installed.
	 */
	private function stored_version(): int {
		$version = get_option( self::VERSION_OPTION, 0 );

		return is_numeric( $version ) ? (int) $version : 0;
	}

	/**
	 * Stops two requests from upgrading at the same time.
	 *
	 * `add_option()` fails if the option already exists, so only one request wins.
	 */
	private function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}

		$locked_at = get_option( self::LOCK_OPTION );

		if ( is_numeric( $locked_at ) && time() - (int) $locked_at > self::LOCK_TIMEOUT ) {
			delete_option( self::LOCK_OPTION );
			return add_option( self::LOCK_OPTION, time(), '', false );
		}

		return false;
	}
}
