#!/usr/bin/env bash
# Downloads the WordPress version that matches the installed wp-phpunit package.
# The two must match, because wp-phpunit is the test library of one core release.
set -euo pipefail

core_dir="${WP_CORE_DIR:-/tmp/wordpress}"

version="$(composer show wp-phpunit/wp-phpunit --format=json | php -r '
	echo ltrim( json_decode( stream_get_contents( STDIN ), true )["versions"][0], "v" );
')"
# WordPress names its first release of a branch 7.2, not 7.2.0.
version="${version%.0}"

if [ -f "$core_dir/wp-includes/version.php" ] &&
	grep -qF "\$wp_version = '$version';" "$core_dir/wp-includes/version.php"; then
	echo "WordPress $version is already in $core_dir."
	exit 0
fi

echo "Downloading WordPress $version to $core_dir..."
mkdir -p "$core_dir"
find "$core_dir" -mindepth 1 -delete
curl -fsSL "https://wordpress.org/wordpress-$version.tar.gz" | tar -xz --strip-components=1 -C "$core_dir"
