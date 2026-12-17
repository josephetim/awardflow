<?php
/**
 * Loads WordPress and the plugin for integration tests.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- wp-phpunit reads its config path from here.
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

// The wp-phpunit package sets this path when Composer's autoloader runs.
$awardflow_wp_phpunit = (string) getenv( 'WP_PHPUNIT__DIR' );

require_once $awardflow_wp_phpunit . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require_once dirname( __DIR__, 2 ) . '/awardflow.php';
	}
);

require $awardflow_wp_phpunit . '/includes/bootstrap.php';
