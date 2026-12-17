#!/usr/bin/env bash
# Builds build/awardflow.zip with production dependencies only.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

# An allowlist, so a new development file can never end up in a release by accident.
files=(awardflow.php uninstall.php composer.json composer.lock LICENSE README.md src languages templates assets)

mkdir -p "$stage/awardflow" "$root/build"
for file in "${files[@]}"; do
	if [ -e "$root/$file" ]; then
		cp -R "$root/$file" "$stage/awardflow/"
	fi
done

composer install --working-dir="$stage/awardflow" \
	--no-dev --optimize-autoloader --no-interaction --no-progress --quiet

find "$stage/awardflow" -name .gitkeep -delete
rm -f "$root/build/awardflow.zip"
(cd "$stage" && zip -qr "$root/build/awardflow.zip" awardflow)

echo "Built build/awardflow.zip"
unzip -l "$root/build/awardflow.zip"
