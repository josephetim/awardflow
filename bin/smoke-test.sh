#!/usr/bin/env bash
# Installs build/awardflow.zip on a fresh WordPress, then activates, deactivates
# and deletes it. Fails on any error, or on any PHP notice.
#
# Its tables use the prefix awardflow_smoke_ and are dropped at the end.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
site="$(mktemp -d)"

wp() { command wp --allow-root --path="$site" "$@"; }

cleanup() {
	wp eval --skip-plugins --skip-themes '
		global $wpdb;
		foreach ( $wpdb->get_col( "SHOW TABLES LIKE \"awardflow_smoke\\_%\"" ) as $table ) {
			$wpdb->query( "DROP TABLE `$table`" );
		}
	' >/dev/null 2>&1 || true
	rm -rf "$site"
}
trap cleanup EXIT

wp core download --version="${SMOKE_WP_VERSION:-latest}" --quiet
wp config create --quiet --skip-check \
	--dbname="${WP_TESTS_DB_NAME:-awardflow_tests}" \
	--dbuser="${WP_TESTS_DB_USER:-root}" \
	--dbpass="${WP_TESTS_DB_PASSWORD:-root}" \
	--dbhost="${WP_TESTS_DB_HOST:-127.0.0.1}" \
	--dbprefix=awardflow_smoke_
wp config set WP_DEBUG true --raw --quiet
wp config set WP_DEBUG_LOG "$site/debug.log" --quiet
wp config set WP_DEBUG_DISPLAY false --raw --quiet

wp core install --quiet --skip-email \
	--url=http://localhost --title=Smoke \
	--admin_user=admin --admin_password=admin --admin_email=admin@example.org

wp plugin install "$root/build/awardflow.zip" --activate
wp plugin is-active awardflow
wp eval 'if ( ! class_exists( "AwardFlow\Plugin" ) ) { WP_CLI::error( "AwardFlow did not boot." ); }'

# Activation created the tables and roles.
wp eval '
	global $wpdb;
	foreach ( array( "entries", "criteria", "assignments", "scores", "audit_log" ) as $table ) {
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . "awardflow_" . $table ) ) ) {
			WP_CLI::error( "Activation did not create the $table table." );
		}
	}
	if ( ! get_role( "awardflow_judge" ) || ! current_user_can( "awardflow_manage_awards" ) ) {
		WP_CLI::error( "Activation did not set up roles and capabilities." );
	}
	WP_CLI::success( "Activation created the tables, roles and capabilities." );
' --user=admin

# With "delete data on uninstall" on, deleting the plugin removes everything.
wp option update awardflow_settings '{"delete_data_on_uninstall":true}' --format=json
wp plugin deactivate awardflow
wp plugin uninstall awardflow
wp eval '
	global $wpdb;
	$left = $wpdb->get_col( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $wpdb->prefix . "awardflow_" ) . "%" ) );
	if ( $left ) {
		WP_CLI::error( "Uninstall left tables: " . implode( ", ", $left ) );
	}
	if ( get_role( "awardflow_judge" ) || get_role( "administrator" )->has_cap( "awardflow_manage_awards" ) || false !== get_option( "awardflow_db_version" ) ) {
		WP_CLI::error( "Uninstall left roles, capabilities or options." );
	}
	WP_CLI::success( "Uninstall removed the tables, roles, capabilities and options." );
'

if [ -s "$site/debug.log" ]; then
	echo "PHP reported problems:" >&2
	cat "$site/debug.log" >&2
	exit 1
fi

echo "Smoke test passed on WordPress $(wp core version), PHP $(php -r 'echo PHP_VERSION;')."
