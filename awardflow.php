<?php
/**
 * Plugin Name:       AwardFlow
 * Description:       Runs an industry awards programme end to end: nominations, judging, results and winners.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       awardflow
 * Domain Path:       /languages
 *
 * This file and src/Requirements.php avoid newer PHP syntax on purpose. They
 * have to run on an unsupported server in order to say that it is unsupported.
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;

define( 'AWARDFLOW_VERSION', '0.1.0' );
define( 'AWARDFLOW_MIN_PHP', '8.1' );
define( 'AWARDFLOW_MIN_WP', '6.5' );
define( 'AWARDFLOW_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/src/Requirements.php';

( static function () {
	$requirements = new AwardFlow\Requirements( AWARDFLOW_MIN_PHP, AWARDFLOW_MIN_WP );
	$problems     = $requirements->problems( PHP_VERSION, (string) get_bloginfo( 'version' ) );

	if ( array() !== $problems ) {
		AwardFlow\Requirements::show_notice_on_admin( $problems );
		return;
	}

	// Checked second: Composer's own platform check would stop the whole site on old PHP.
	$autoloader = __DIR__ . '/vendor/autoload.php';

	if ( ! is_readable( $autoloader ) ) {
		AwardFlow\Requirements::show_notice_on_admin( array( array( 'name' => 'autoloader' ) ) );
		return;
	}

	require_once $autoloader;

	register_activation_hook( AWARDFLOW_PLUGIN_FILE, array( 'AwardFlow\\Plugin', 'activate' ) );

	AwardFlow\Plugin::boot( AWARDFLOW_PLUGIN_FILE );
} )();
