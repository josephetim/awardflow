<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Always removes the plugin's roles and capabilities. Categories, entries,
 * scores and settings are only deleted if the "delete data on uninstall"
 * setting is on.
 *
 * @package AwardFlow
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
	AwardFlow\Install\Uninstaller::run_for_all_sites();
}
