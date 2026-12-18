<?php
/**
 * Roles and capabilities.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Install;

use AwardFlow\Capabilities;

/**
 * Adds and removes the plugin's roles and capabilities.
 */
final class Roles {

	public const JUDGE   = 'awardflow_judge';
	public const MANAGER = 'awardflow_awards_manager';

	/**
	 * Creates the roles and grants capabilities. Safe to run more than once.
	 */
	public function install(): void {
		$this->ensure_role( self::JUDGE, 'Awards Judge', array( 'read', Capabilities::JUDGE_ENTRIES ) );
		$this->ensure_role( self::MANAGER, 'Awards Manager', array_merge( array( 'read', 'upload_files' ), Capabilities::ALL ) );

		$administrator = get_role( 'administrator' );

		if ( null !== $administrator ) {
			foreach ( Capabilities::ALL as $cap ) {
				$administrator->add_cap( $cap );
			}
		}
	}

	/**
	 * Removes the roles, and the plugin's capabilities from every other role.
	 *
	 * Users who only had a removed role are left with no role on this site.
	 */
	public function uninstall(): void {
		remove_role( self::JUDGE );
		remove_role( self::MANAGER );

		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( Capabilities::ALL as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Creates a role if needed, then makes sure it has the given capabilities.
	 *
	 * @param string   $name         Role name.
	 * @param string   $display_name Name shown in the admin.
	 * @param string[] $caps         Capabilities to grant.
	 */
	private function ensure_role( string $name, string $display_name, array $caps ): void {
		$role = get_role( $name ) ?? add_role( $name, $display_name );

		if ( null === $role ) {
			return;
		}

		foreach ( $caps as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}
}
