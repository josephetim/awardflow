# AwardFlow

AwardFlow is a WordPress plugin that runs an industry awards programme end to end: nominations, eligibility review, judge assignment, blind scoring, results, and the shortlist and winners.

> **Status: early development.** The data model is in place: award categories, entries, roles and the database tables. The nomination form, judging and results come next. The plan is in [docs/SPEC.md](docs/SPEC.md).

## Requirements

- WordPress 6.5 or later
- PHP 8.1 or later
- MySQL 8.0 or later, or MariaDB 10.6 or later

CI tests three combinations on MySQL: the oldest supported, the newest, and one in between. MariaDB is not tested yet.

## Run it locally

You need Docker. PHP, Composer and MySQL all run in containers.

```bash
docker compose run --rm cli composer install
docker compose up -d
```

Open <http://localhost:8080>, finish the WordPress installer, and activate **AwardFlow** on the Plugins screen. Set `AWARDFLOW_PORT` to use another port.

To try other versions, use a separate project name. It gets its own database, because MySQL can't open the files of a newer version:

```bash
export PHP_VERSION=8.1 WP_VERSION=6.5 MYSQL_VERSION=8.0 AWARDFLOW_PORT=8081
docker compose -p awardflow-oldest run --rm cli composer install
docker compose -p awardflow-oldest up -d
```

## Checks and tests

Run these with `docker compose run --rm cli composer <command>`:

| Command | What it does |
|---|---|
| `check` | Everything below except `build` and `smoke` |
| `lint` | Coding standards and PHP compatibility |
| `stan` | Static analysis (PHPStan level 8) |
| `test:unit` | Tests that don't need WordPress |
| `test:integration` | Tests inside WordPress, on MySQL |
| `build` | Builds `build/awardflow.zip` |
| `smoke` | Installs that zip on a fresh WordPress, then activates and deletes it. Fails on any PHP notice |

## Documentation

- [Product specification](docs/SPEC.md)
- [Data model](docs/DATA-MODEL.md)
- [Design decisions](docs/DECISIONS.md)

## Licence

[GPL-2.0-or-later](LICENSE)
