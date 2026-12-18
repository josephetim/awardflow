#!/usr/bin/env bash
# Installs build/awardflow.zip on a fresh WordPress and activates it. Then it
# sends a nomination and opens the admin screens over HTTP, through PHP's
# built-in web server, and finally deactivates and deletes the plugin.
# Fails on any error, or on any PHP notice.
#
# Its tables use the prefix awardflow_smoke_ and are dropped at the end.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
site="$(mktemp -d)"
port="${SMOKE_PORT:-8899}"
url="http://127.0.0.1:$port"
server=""

wp() { command wp --allow-root --path="$site" "$@"; }

cleanup() {
	if [ -n "$server" ]; then
		kill "$server" 2>/dev/null || true
	fi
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
wp config set DISABLE_WP_CRON true --raw --quiet
# Application Passwords need HTTPS, except on a local site like this one.
wp config set WP_ENVIRONMENT_TYPE local --quiet

wp core install --quiet --skip-email \
	--url="$url" --title=Smoke \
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

# Over HTTP: send a nomination through the form, then open the admin screens.
page="$(wp eval '
	$category = wp_insert_post( array( "post_type" => "awardflow_category", "post_status" => "publish", "post_title" => "Best Newcomer" ) );
	update_post_meta( $category, "awardflow_nomination_opens", time() - 3600 );
	update_post_meta( $category, "awardflow_nomination_closes", time() + 3600 );
	echo wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "Nominate", "post_content" => "[awardflow_nomination_form]" ) );
')"

php -S "127.0.0.1:$port" -t "$site" >/dev/null 2>&1 &
server=$!
for _ in $(seq 1 50); do
	curl -s -o /dev/null "$url/wp-login.php" && break
	sleep 0.2
done

jar="$site/cookies.txt"
form="$(curl -s -c "$jar" "$url/?page_id=$page")"
grep -q 'class="awardflow-form"' <<< "$form" || { echo "The nomination form did not render." >&2; exit 1; }
nonce="$(grep -o 'name="awardflow_nonce" value="[a-z0-9]*"' <<< "$form" | sed 's/.*value="//; s/"$//')"
category="$(grep -m 1 -o '<option value="[0-9][0-9]*"' <<< "$form" | grep -o '[0-9][0-9]*')"

location="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$jar" "$url/?page_id=$page" \
	--data-urlencode "awardflow_action=awardflow_nominate" --data-urlencode "awardflow_nonce=$nonce" \
	--data-urlencode "category_id=$category" --data-urlencode "nominee_name=Smoke Nominee" \
	--data-urlencode "nominee_company=Example Homes" --data-urlencode "nominee_email=nominee@example.org" \
	--data-urlencode "nominator_name=Smoke Nominator" --data-urlencode "nominator_email=nominator@example.org" \
	--data-urlencode "nominator_relationship=Colleague" --data-urlencode "statement=Delivered every project early." \
	--data-urlencode "consent=1" --data-urlencode "website=")"
case "$location" in
	*awardflow_nominated=1*) echo "Success: The nomination form saved an entry and redirected." ;;
	*) echo "The nomination was not accepted (redirect: '$location')." >&2; exit 1 ;;
esac

curl -s -o /dev/null -c "$jar" -b "$jar" -b "wordpress_test_cookie=WP%20Cookie%20check" "$url/wp-login.php" \
	--data "log=admin&pwd=admin&testcookie=1"
for screen in "index.php" "admin.php?page=awardflow" "admin.php?page=awardflow-audit-log" \
	"admin.php?page=awardflow-settings" "edit.php?post_type=awardflow_category"; do
	status="$(curl -s -o "$site/screen.html" -w '%{http_code}' -b "$jar" "$url/wp-admin/$screen")"
	if [ "$status" != "200" ] || grep -q 'critical error' "$site/screen.html"; then
		echo "The admin screen $screen failed with HTTP $status." >&2
		exit 1
	fi
done
# Saved to a file first: with pipefail, "curl | grep -q" fails when grep stops reading early.
curl -s -o "$site/screen.html" -b "$jar" "$url/wp-admin/admin.php?page=awardflow"
grep -q 'Smoke Nominee' "$site/screen.html" || { echo "The entries screen does not list the new entry." >&2; exit 1; }
echo "Success: The admin screens load and list the entry."

# Judging: make the entry eligible, give the category criteria, and assign the admin as its judge.
read -r entry assignment <<< "$(wp eval '
	global $wpdb;
	$entry    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", "awardflow_entry" ) );
	$category = (int) wp_get_post_parent_id( $entry );
	wp_update_post( array( "ID" => $entry, "post_status" => "awardflow_eligible" ) );
	update_post_meta( $category, "awardflow_judging_opens", time() - 3600 );
	update_post_meta( $category, "awardflow_judging_closes", time() + 3600 );
	$wpdb->insert( $wpdb->prefix . "awardflow_criteria", array( "category_id" => $category, "label" => "Impact", "description" => "", "weight" => 1, "max_score" => 10, "sort_order" => 1 ) );
	$wpdb->insert( $wpdb->prefix . "awardflow_assignments", array( "entry_id" => $entry, "judge_id" => 1, "category_id" => $category, "status" => "assigned", "assigned_by" => 1, "assigned_at" => current_time( "mysql", true ) ) );
	echo $entry . " " . $wpdb->insert_id;
')"

for screen in "admin.php?page=awardflow-judging" "admin.php?page=awardflow-my-judging" \
	"admin.php?page=awardflow&entry=$entry" "post.php?post=$category&action=edit"; do
	status="$(curl -s -o "$site/screen.html" -w '%{http_code}' -b "$jar" "$url/wp-admin/$screen")"
	if [ "$status" != "200" ] || grep -q 'critical error' "$site/screen.html"; then
		echo "The admin screen $screen failed with HTTP $status." >&2
		exit 1
	fi
done

scoring="$url/wp-admin/admin.php?page=awardflow-my-judging&awardflow_assignment=$assignment"
curl -s -o "$site/scoring.html" -b "$jar" "$scoring"
score_nonce="$(grep -m 1 -o 'name="_wpnonce" value="[a-z0-9]*"' "$site/scoring.html" | sed 's/.*value="//; s/"$//')"
criterion="$(grep -m 1 -o 'name="scores\[[0-9]*\]"' "$site/scoring.html" | grep -o '[0-9][0-9]*')"
[ -n "$score_nonce" ] && [ -n "$criterion" ] || { echo "The scoring form did not render." >&2; exit 1; }

location="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$jar" "$scoring" \
	--data-urlencode "awardflow_action=awardflow_save_scores" --data-urlencode "assignment_id=$assignment" \
	--data-urlencode "_wpnonce=$score_nonce" --data-urlencode "scores[$criterion]=8" --data-urlencode "awardflow_submit=submit")"
case "$location" in
	*awardflow_judging=submitted*) ;;
	*) echo "The scores were not accepted (redirect: '$location')." >&2; exit 1 ;;
esac
[ "$(wp eval "global \$wpdb; echo \$wpdb->get_var( \$wpdb->prepare( \"SELECT status FROM {\$wpdb->prefix}awardflow_assignments WHERE id = %d\", $assignment ) );")" = "submitted" ] ||
	{ echo "The scores were not stored as submitted." >&2; exit 1; }
echo "Success: The judging screens load, and a judge can submit scores."

# Results: the screen lists the entry, and the audit export streams the submitted score.
status="$(curl -s -o "$site/results.html" -w '%{http_code}' -b "$jar" "$url/wp-admin/admin.php?page=awardflow-results&category=$category")"
if [ "$status" != "200" ] || grep -q 'critical error' "$site/results.html" || ! grep -q 'Smoke Nominee' "$site/results.html"; then
	echo "The results screen failed (HTTP $status)." >&2
	exit 1
fi
export_url="$(grep -o 'admin-post\.php?action=awardflow_export_scores[^"]*' "$site/results.html" | head -n 1 | sed 's/&amp;/\&/g; s/&#038;/\&/g')"
[ -n "$export_url" ] || { echo "The results screen has no scores export link." >&2; exit 1; }
curl -s -D "$site/export-headers.txt" -o "$site/scores.csv" -b "$jar" "$url/wp-admin/$export_url"
grep -qi '^content-type: text/csv' "$site/export-headers.txt" || { echo "The scores export is not CSV." >&2; exit 1; }
grep -q '"Smoke Nominee",[^,]*,Impact,8,10,' "$site/scores.csv" || { echo "The scores export is missing the submitted score:" >&2; head -n 3 "$site/scores.csv" >&2; exit 1; }
echo "Success: The results screen loads, and the scores export streams CSV."

# REST API: public categories, a refused visitor, and results with an Application Password.
rest="$url/?rest_route=/awardflow/v1"
status="$(curl -s -o "$site/categories.json" -w '%{http_code}' "$rest/categories")"
[ "$status" = "200" ] && grep -q '"name":"Best Newcomer"' "$site/categories.json" ||
	{ echo "GET /categories failed (HTTP $status):" >&2; head -c 300 "$site/categories.json" >&2; exit 1; }
status="$(curl -s -o /dev/null -w '%{http_code}' "$rest/entries")"
[ "$status" = "401" ] || { echo "GET /entries without logging in answered HTTP $status, not 401." >&2; exit 1; }
app_password="$(wp user application-password create admin smoke --porcelain)"
status="$(curl -s -o "$site/results.json" -w '%{http_code}' -u "admin:$app_password" "$rest/results/$category")"
[ "$status" = "200" ] && grep -q '"nominee_name":"Smoke Nominee"' "$site/results.json" ||
	{ echo "GET /results failed (HTTP $status):" >&2; head -c 300 "$site/results.json" >&2; exit 1; }
echo "Success: The REST API serves public categories, refuses visitors, and accepts an Application Password."

kill "$server"
server=""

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
