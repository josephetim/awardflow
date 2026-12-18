# AwardFlow

AwardFlow is a WordPress plugin that runs an industry awards programme end to end: nominations, eligibility review, judge assignment, blind scoring, results, and the shortlist and winners.

> **Status: early development.** Nominations, judging and results work end to end: the public form, entry review and export, judge assignment (manual or balanced automatically), blind scoring, conflicts of interest, progress tracking with reminders, ranked results, shortlisting, winners and CSV exports. The REST API comes next. The plan is in [docs/SPEC.md](docs/SPEC.md).

## Requirements

- WordPress 6.5 or later
- PHP 8.1 or later
- MySQL 8.0 or later, or MariaDB 10.6 or later

CI tests three combinations on MySQL: the oldest supported, the newest, and one in between. MariaDB is not tested yet.

## Nomination form

Add the shortcode to any page:

```
[awardflow_nomination_form]
[awardflow_nomination_form category="best-newcomer"]
[awardflow_nomination_form category="best-newcomer" lock="no"]
```

The form only offers categories whose nomination window is open, and the server checks the window again on every submission. To change the markup, copy `templates/nomination-form.php` to `your-theme/awardflow/nomination-form.php`.

## Judging

1. On each category, add **scoring criteria** and tick the **judges** who can be assigned. Users need the Awards Judge role.
2. Mark entries eligible. Only eligible and shortlisted entries are judged.
3. Assign judges on an entry's screen, or select entries and choose **Auto-assign judges**, or use **Awards → Judging** for a whole category. Auto-assignment gives each entry the category's number of judges, spreads the work evenly and skips judges with a conflict. Running it again only fills gaps.
4. Judges score from **My judging** in the admin, or from a page with this shortcode:

```
[awardflow_judge_dashboard]
```

Judges can save a draft, submit (which locks their scores), or declare a conflict of interest. Only an awards manager can reopen submitted scores. With blind judging on, judges see only "Entry 42" and the supporting statement. Statements are free text, so check during eligibility review that they don't name the nominee.

**Awards → Judging** shows completion per category and per judge, flags judges with work left within three days of the close, and sends reminder emails, at most one a day per judge.

## Results

**Awards → Results** ranks each category's entries. A judge's weighted score is Σ(score ÷ maximum × weight) ÷ Σ(weight), out of 100, and an entry's score is the mean across its judges, shown with the number of judges and the spread (standard deviation). Only submitted scores count.

- Entries with fewer submitted judges than the category's minimum are marked **Incomplete** and never ranked.
- With **normalise scores** on, each judge's scores are compared with that judge's own average first, so harsh and lenient judges count equally. The raw score is shown alongside.
- Equal scores are separated by the higher average on the highest-weighted criterion. If they're still equal, they share the rank and are flagged for a manager to decide.
- **Shortlist top N** and **Mark winner** show what will change and ask for confirmation. Both are recorded in the audit log.
- **Export results** and **Export all scores** download CSV files. The scores export streams every individual score with its comment, for audit.

## REST API

Everything above is also available under `/wp-json/awardflow/v1`: open categories and nominations for anyone, entries and status changes for managers, auto-assignment, a judge's own assignments and scoring (blind judging applies), and results. Scripts sign in with Application Passwords. See [the API reference](docs/API.md) for every route, with `curl` examples.

### Hooks so far

| Hook | Type | Use |
|---|---|---|
| `awardflow_nomination_created` | action | A nomination was stored. Receives the entry and category IDs. |
| `awardflow_entry_status_changed` | action | An entry moved to a new status. Receives the entry ID and the new and old statuses. |
| `awardflow_judge_assigned` | action | A judge was assigned. Receives the assignment, entry and judge IDs. |
| `awardflow_scores_submitted` | action | A judge submitted scores. Receives the assignment, entry and category IDs. |
| `awardflow_conflict_declared` | action | A judge declared a conflict. Receives the assignment, entry and judge IDs. |
| `awardflow_assignment_reopened` | action | A manager reopened submitted scores. Receives the assignment, entry and judge IDs. |
| `awardflow_judges_per_entry` | filter | Judges auto-assignment gives each entry. Receives the category setting and the category ID. |
| `awardflow_results_tiebreak` | filter | Order results with equal scores. Receives the default callable and the category ID; return a callable that compares two `EntryResult` objects. |
| `awardflow_nomination_fields` | filter | Change field labels and hints. |
| `awardflow_nomination_validation_errors` | filter | Add your own validation rules. |
| `awardflow_nomination_rate_limit` | filter | Valid nominations allowed per visitor per hour. Default 5. |
| `awardflow_email_template` | filter | Change an email's subject or body, or return `false` to cancel it. |
| `awardflow_template` | filter | Use a different template file. |
| `awardflow_client_ip` | filter | Supply the visitor's real address when the site is behind a trusted proxy. |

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
- [REST API](docs/API.md)
- [Design decisions](docs/DECISIONS.md)

## Licence

[GPL-2.0-or-later](LICENSE)
