<?php
/**
 * Data removal when the plugin is deleted.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Install;

use AwardFlow\PostTypes\PostType;
use AwardFlow\Settings;
use wpdb;

/**
 * Removes roles and capabilities, and the plugin's data only if the site asked for it.
 */
final class Uninstaller {

	public const SETTINGS_OPTION = Settings::OPTION;

	/**
	 * Every option the plugin stores. Add new options here.
	 */
	public const OPTIONS = array(
		self::SETTINGS_OPTION,
		Installer::VERSION_OPTION,
		Installer::ERROR_OPTION,
		Installer::LOCK_OPTION,
	);

	/**
	 * Sets the dependencies.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 * @param Roles  $roles  Roles and capabilities.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly Tables $tables,
		private readonly Roles $roles,
	) {}

	/**
	 * Uninstalls from every site of a network, or from the single site.
	 */
	public static function run_for_all_sites(): void {
		global $wpdb;

		$uninstall = static function () use ( $wpdb ): void {
			( new self( $wpdb, new Tables( $wpdb ), new Roles() ) )->uninstall();
		};

		if ( ! is_multisite() ) {
			$uninstall();
			return;
		}

		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$uninstall();
			restore_current_blog();
		}
	}

	/**
	 * Uninstalls from the current site.
	 */
	public function uninstall(): void {
		$this->roles->uninstall();

		if ( ! $this->delete_data_requested() ) {
			return;
		}

		$this->delete_posts();

		$wpdb = $this->wpdb;

		foreach ( $this->tables->all() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ?? '' );
		}

		$this->delete_options();
	}

	/**
	 * Whether the "delete data on uninstall" setting is on.
	 */
	private function delete_data_requested(): bool {
		$settings = get_option( self::SETTINGS_OPTION, array() );

		return is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );
	}

	/**
	 * Deletes categories and entries with their meta.
	 *
	 * Uses SQL to find them, because the post types are not registered while
	 * the plugin is being uninstalled.
	 */
	private function delete_posts(): void {
		$wpdb = $this->wpdb;
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type IN (%s, %s)',
				$wpdb->posts,
				PostType::Category->value,
				PostType::Entry->value
			)
		);

		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}

	/**
	 * Deletes the plugin's options by name, and its transients by prefix.
	 *
	 * Options are listed by name rather than matched with LIKE 'awardflow_%',
	 * because WordPress stores some options under the table prefix. On a site
	 * whose prefix starts with "awardflow_", a pattern would also delete the
	 * site's roles.
	 */
	private function delete_options(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		$wpdb  = $this->wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_awardflow_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_awardflow_' ) . '%'
			)
		);

		// delete_option() also clears the options cache, which a direct DELETE would leave stale.
		foreach ( $names as $name ) {
			delete_option( (string) $name );
		}
	}
}
