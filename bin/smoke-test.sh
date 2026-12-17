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
wp plugin deactivate awardflow
wp plugin uninstall awardflow

if [ -s "$site/debug.log" ]; then
	echo "PHP reported problems:" >&2
	cat "$site/debug.log" >&2
	exit 1
fi

echo "Smoke test passed on WordPress $(wp core version), PHP $(php -r 'echo PHP_VERSION;')."
