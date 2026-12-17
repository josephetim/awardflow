<?php
/**
 * WordPress settings for integration tests.
 *
 * WARNING: the test suite drops the awardflow_tests_ tables in this database on every run.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

// WordPress itself decides what these constants and the table prefix variable are called.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

$awardflow_env = static function ( string $name, string $fallback ): string {
	$value = getenv( $name );

	return false === $value ? $fallback : $value;
};

define( 'ABSPATH', rtrim( $awardflow_env( 'WP_CORE_DIR', '/tmp/wordpress' ), '/' ) . '/' );

define( 'DB_NAME', $awardflow_env( 'WP_TESTS_DB_NAME', 'awardflow_tests' ) );
define( 'DB_USER', $awardflow_env( 'WP_TESTS_DB_USER', 'root' ) );
define( 'DB_PASSWORD', $awardflow_env( 'WP_TESTS_DB_PASSWORD', 'root' ) );
define( 'DB_HOST', $awardflow_env( 'WP_TESTS_DB_HOST', '127.0.0.1' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'awardflow_tests_';

define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'AwardFlow Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
