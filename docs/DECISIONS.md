# Design decisions

Each entry records the context, the decision, and what was rejected.

## 1. Docker Compose instead of wp-env

**Context:** Performance work and integration tests must run on MySQL. `@wordpress/env` (checked at 12.4.1) always starts a MariaDB container, and only its version can be changed.

**Decision:** A small `docker-compose.yml` with the official MySQL and WordPress images, plus a toolbox container for Composer, WP-CLI and PHPUnit. An integration test fails if the server is not MySQL 8.0 or later.

**Rejected:** wp-env with a second MySQL container next to it. The site and the tests would then use different databases, which hides the differences that matter here.

## 2. Three version combinations in CI

**Context:** Every mix of supported PHP, WordPress and MySQL versions would be a large matrix that mostly repeats itself.

**Decision:** Test the oldest supported combination, the newest, and one in between. Version problems nearly always show up at the edges.

**Rejected:** The full matrix, for its cost and noise. Testing only the newest, because the stated minimums would be unproven.

## 3. PHPUnit 9.6

**Context:** One PHPUnit version has to run on PHP 8.1 and inside the WordPress test library. PHPUnit 11 needs PHP 8.2. Version 10 is not supported by PHPUnit Polyfills 3.x, which the WordPress test library depends on.

**Decision:** PHPUnit 9.6 with PHPUnit Polyfills 3.x.

**Rejected:** PHPUnit 10 with the older Polyfills 2.x. It can be revisited when the minimum PHP version rises.

## 4. A pre-release of PHPCompatibilityWP

**Context:** The stable release (2.1.8) is built on PHPCompatibility 9, which predates PHP 8 and can't report problems with PHP 8.x features.

**Decision:** Pin `3.0.0-alpha3`, built on PHPCompatibility 10. It is a development dependency and is never in the release zip.

**Rejected:** The stable release, because its check would pass without testing anything relevant.

## 5. PSR-4 file names

**Context:** WordPress Coding Standards expect `class-plugin.php`. Composer's PSR-4 autoloading expects `Plugin.php`.

**Decision:** Follow PSR-4 and turn off that one rule. All other WordPress-Extra and WordPress-Docs rules stay on.

**Rejected:** A classmap autoloader, which needs to be rebuilt every time a class is added.

## 6. The `awardflow_` prefix

**Context:** Hooks, options, tables, roles and capabilities share one namespace with WordPress and every other plugin. WordPress Coding Standards ask for a prefix of at least four characters.

**Decision:** Use the full plugin name: `awardflow_` in PHP and the database, `awardflow-` for CSS classes, and `awardflow/v1` for the REST API. The linter checks every global name against it.

**Rejected:** A three-letter abbreviation. It is shorter to type, but more likely to clash and below the linter's minimum. Changing a prefix after release means migrating stored data.

**Consequence:** WordPress stores post types and post statuses in 20-character columns, which leaves 10 characters after the prefix. `awardflow_shortlisted` has 21, so that status is named `awardflow_shortlist`. All names are defined in the `PostType` and `EntryStatus` enums, and a unit test fails if one is too long.

## 7. Version checks before the autoloader

**Context:** WordPress checks the plugin's minimum versions on activation only. If a site with the plugin active moves to an older PHP version, Composer's autoloader stops the whole site with a fatal error.

**Decision:** `awardflow.php` checks versions first, and shows administrators a notice instead of loading the rest. That file and `src/Requirements.php` avoid newer PHP syntax so they can run there.

**Rejected:** Relying on the plugin header alone.

## 8. An allowlist for the release zip

**Context:** The release must contain production files only.

**Decision:** `bin/build-zip.sh` copies a fixed list of files and installs production dependencies. CI installs the result on a fresh WordPress on every pull request.

**Rejected:** An exclusion list, where a new development file is released unless someone remembers to exclude it.

## 9. `vendor/` in a Docker volume

**Context:** Unpacking the dependencies into a folder shared from Windows took longer than Composer's five-minute limit. In a volume, the whole install took 14 seconds.

**Decision:** The containers share a `vendor` volume.

**Trade-off:** `vendor/` looks empty on the host. An editor that needs the packages for autocompletion needs its own `composer install` on the host, if PHP is available there.
