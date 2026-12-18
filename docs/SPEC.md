# AwardFlow: Product Specification

## 1. Overview

AwardFlow is a WordPress plugin that runs an industry awards programme end to end: **nominations → eligibility review → judge assignment → blind scoring → results → shortlist and winners**.

Goals:

1. **Native WordPress engineering.** Custom post types, shortcodes, hooks and overridable templates. No page-builder dependency.
2. **A database designed for the workload.** Custom tables, correct indexes, safe queries and measured performance.
3. **Security and privacy by default.** Nonces, capabilities, prepared statements, escaping, validation, rate limiting and UK GDPR support.
4. **Maintainability.** Tests, static analysis, CI and documentation another developer can follow.

The demo brand is fictional: **"Northgate Property Awards"**. All names, companies and entries in demo data are invented.

---

## 2. Working agreements

1. Work is delivered in phases (section 10), one branch and one pull request per phase.
2. Commits are small and use Conventional Commits (`feat:`, `fix:`, `test:`, `docs:`, `refactor:`, `chore:`, `ci:`).
3. A phase is complete only when PHPCS, PHPStan and PHPUnit pass locally and CI passes on the pull request.
4. Benchmark numbers, `EXPLAIN` output and test results in the docs are real output from commands that were run. Anything not yet measured is marked as a TODO.
5. Runtime dependencies are avoided. Adding one needs an entry in `docs/DECISIONS.md`.
6. Every non-obvious design decision is recorded in `docs/DECISIONS.md` with its context, the decision and the alternatives rejected.

---

## 3. Technical baseline

- **WordPress:** 6.5 or later.
- **PHP:** 8.1 or later.
- **Database:** MySQL 8.0 or later, or MariaDB 10.6 or later. All performance work is done on **MySQL**, never SQLite.
- **CI combinations:**

  | | PHP | WordPress | MySQL |
  |---|---|---|---|
  | Oldest supported | 8.1 | 6.5 | 8.0 |
  | Middle | 8.3 | 7.1 | 8.4 |
  | Newest | 8.5 | 7.2 | 8.4 |

- **Plugin slug / text domain:** `awardflow`. **PHP namespace:** `AwardFlow\`. **Prefix** for options, hooks, meta, tables and capabilities: `awardflow_`.
- **Composer** PSR-4 autoloading. The release zip includes `vendor/` built with `composer install --no-dev --optimize-autoloader`.
- **Dev dependencies:** PHPUnit, PHPUnit Polyfills, wp-phpunit, PHP_CodeSniffer, WordPress Coding Standards, PHPCompatibilityWP, PHPStan and phpstan-wordpress.
- **Local environment:** Docker Compose with MySQL.
- **No front-end framework.** Plain, progressively enhanced JavaScript (forms work without JS). Plain CSS, scoped with an `awardflow-` class prefix.
- **Everything translatable** with the `awardflow` text domain. **Everything escaped on output.**

---

## 4. Architecture

```
awardflow/
├── awardflow.php                 # Plugin header, bootstrap only
├── uninstall.php                 # Respects "delete data on uninstall" setting
├── composer.json / phpcs.xml.dist / phpstan.neon.dist / phpunit.xml.dist
├── src/
│   ├── Plugin.php                # Wires hooks to services. No business logic.
│   ├── Install/                  # Schema (dbDelta), versioned migrations, roles & caps
│   ├── PostTypes/                # awardflow_category, awardflow_entry, custom post statuses
│   ├── Repository/               # One class per custom table. ALL SQL lives here, via $wpdb->prepare
│   ├── Service/                  # NominationService, AssignmentService, ScoringService, ResultsService
│   ├── Domain/                   # Pure PHP, no WordPress calls: ResultsCalculator, validation rules
│   ├── Admin/                    # Menus, WP_List_Table subclasses, meta boxes, settings, CSV export
│   ├── Frontend/                 # Shortcodes, template loader, assets
│   ├── Rest/                     # Controllers for awardflow/v1
│   ├── Cli/                      # WP-CLI commands: seed, bench, reset
│   ├── Privacy/                  # Personal data exporters and erasers
│   └── Audit/                    # Audit logger
├── templates/                    # Overridable by themes via {theme}/awardflow/
├── assets/                       # css/, js/
├── tests/
│   ├── Unit/                     # Domain classes, no WordPress
│   └── Integration/              # WP test suite against MySQL
├── bench/                        # Benchmark scripts and raw output
├── docs/                         # SPEC, DECISIONS, API, PERFORMANCE, SECURITY, DATA-MODEL
└── blueprint.json                # WordPress Playground demo
```

**Principles**

- Hooks are thin. They call services. Services call repositories. Domain classes are pure and unit-testable.
- The nomination form and the REST endpoint share **one** `NominationService`, so validation can't drift between them.
- **Templates are overridable** from the theme (`{theme}/awardflow/nomination-form.php`).
- **Extension points**, documented in the README:
  - Actions: `awardflow_nomination_created`, `awardflow_entry_status_changed`, `awardflow_judge_assigned`, `awardflow_conflict_declared`, `awardflow_scores_submitted`, `awardflow_results_calculated`
  - Filters: `awardflow_nomination_fields`, `awardflow_nomination_validation_errors`, `awardflow_email_template`, `awardflow_results_tiebreak`, `awardflow_judges_per_entry`

---

## 5. Data model

Documented in `docs/DATA-MODEL.md` with a Mermaid ER diagram.

### 5.1 Custom post types

**`awardflow_category`** (award category; public archive optional)
- Post meta: `awardflow_nomination_opens`, `awardflow_nomination_closes`, `awardflow_judging_opens`, `awardflow_judging_closes` (stored as UTC timestamps and shown in the site timezone), `awardflow_eligibility_from`, `awardflow_eligibility_to`, `awardflow_blind_judging` (bool, default on), `awardflow_judges_per_entry` (int, default 3), `awardflow_min_judges` (int, default 2: submitted judges needed before an entry is ranked), `awardflow_shortlist_size` (int, default 5), `awardflow_allow_self_nomination` (bool, default off), `awardflow_normalise_scores` (bool, default off).
- Validation: the close date must be after the open date, and judging must open after nominations close. Problems are shown in the admin as a notice; validation never fails silently.

**`awardflow_entry`** (a nomination; **not public**, `publicly_queryable => false`)
- Fields: nominee name, nominee company, nominee email, nominee role, nominator name, nominator email, nominator relationship, category, supporting statement (max 750 words), supporting URL (optional), consent checkbox (UK GDPR, with timestamp).
- The entry's category is its `post_parent`. The supporting statement is its post content. Nominee and nominator details are stored in the `{prefix}awardflow_entries` table, not in post meta.
- **Custom post statuses** (via `register_post_status`): `awardflow_submitted`, `awardflow_eligible`, `awardflow_ineligible`, `awardflow_shortlist`, `awardflow_winner`, `awardflow_withdrawn`. WordPress limits status names to 20 characters. Each status change goes through `EntryStatusService` and is written to the audit log.

### 5.2 Custom tables

Created with `dbDelta()`. Full details are in `docs/DATA-MODEL.md`. The schema version is stored in the option `awardflow_db_version`. Migrations run on `plugins_loaded` when the stored version is behind the code. Every table uses `$wpdb->get_charset_collate()`.

**`{prefix}awardflow_entries`**: personal details of the nominee and nominator, one row per entry
- `entry_id` BIGINT UNSIGNED PK (the entry's post ID), `nominee_name`, `nominee_company`, `nominee_email`, `nominee_role`, `nominator_name`, `nominator_email`, `nominator_relationship` (all VARCHAR(191)), `supporting_url` VARCHAR(2048), `consent_at` DATETIME, `created_at` DATETIME, `anonymised_at` DATETIME NULL
- `KEY nominee_email (nominee_email)`, `KEY nominator_email (nominator_email)`

**`{prefix}awardflow_criteria`**: scoring criteria per category
- `id` BIGINT UNSIGNED PK AUTO_INCREMENT, `category_id` BIGINT UNSIGNED, `label` VARCHAR(191), `description` TEXT, `weight` DECIMAL(5,2), `max_score` TINYINT UNSIGNED, `sort_order` SMALLINT
- Index: `KEY category_sort (category_id, sort_order)`

**`{prefix}awardflow_assignments`**: which judge scores which entry
- `id` PK, `entry_id`, `judge_id`, `category_id` (deliberately denormalised for fast per-category progress queries), `status` ENUM('assigned','conflicted','submitted','reopened'), `conflict_reason` VARCHAR(255) NULL, `assigned_by`, `assigned_at` DATETIME, `submitted_at` DATETIME NULL
- `UNIQUE KEY entry_judge (entry_id, judge_id)`, `KEY judge_status (judge_id, status)`, `KEY category_status (category_id, status)`

**`{prefix}awardflow_scores`**: one row per judge per criterion per entry
- `id` PK, `assignment_id`, `entry_id`, `judge_id`, `criterion_id`, `score` TINYINT UNSIGNED, `comment` TEXT NULL, `created_at`, `updated_at`
- `UNIQUE KEY assignment_criterion (assignment_id, criterion_id)`, `KEY entry (entry_id)`, `KEY judge (judge_id)`
- Writes use `INSERT … ON DUPLICATE KEY UPDATE`, so saving a draft twice never creates duplicates.

**`{prefix}awardflow_audit_log`**
- `id` PK, `actor_id` BIGINT UNSIGNED NULL, `action` VARCHAR(64), `object_type` VARCHAR(32), `object_id` BIGINT UNSIGNED, `context` LONGTEXT (JSON, **no personal data**), `ip_hash` CHAR(64) NULL (salted hash, never the raw IP), `created_at` DATETIME
- `KEY object (object_type, object_id)`, `KEY created (created_at)`

### 5.3 Roles and capabilities

- Capabilities: `awardflow_manage_awards`, `awardflow_review_entries`, `awardflow_assign_judges`, `awardflow_judge_entries`, `awardflow_view_results`, `awardflow_export_results`.
- Role **`awardflow_judge`**: `read` + `awardflow_judge_entries`.
- Role **`awardflow_awards_manager`**: every `awardflow_*` capability, plus `read` and `upload_files`.
- Administrators get every `awardflow_*` capability on activation. Capabilities and roles are removed on uninstall.
- `map_meta_cap` ensures that **`awardflow_score_entry` for a given entry is only granted if the user has an active (non-conflicted) assignment to that entry.** This is the key permission rule.

---

## 6. Features

### 6.1 Nominations (front end)

- Shortcode `[awardflow_nomination_form]`, with optional attributes `category="slug"` to pre-select a category and `lock="no"` to still let the visitor choose another (the form is locked to the category by default).
- Server-side protections: nonce, honeypot field, rate limit (5 valid submissions per hashed IP per hour, using transients; filterable; mistakes don't count), max lengths, word-count limit, email validation, URL validation, and **the nomination window checked on the server** (hiding the form is not enough).
- **Duplicate detection:** the same nominee email in the same category in the same cycle gives a friendly error that names the category. Other nominators' details are never revealed.
- Self-nomination is blocked unless the category allows it (nominee email = nominator email).
- On error, the form keeps the user's input and shows accessible errors: an error summary at the top, linked to fields, with `aria-describedby` and `aria-invalid`. Meets WCAG 2.2 AA.
- On success: redirect after POST to a confirmation message. A confirmation email goes to the nominator and a notification to the awards managers, both through filterable templates.

### 6.2 Entry management (admin)

- An "Awards" top-level menu: Entries, Categories, Judges, Judging Progress, Results, Audit Log, Settings.
- An **Entries `WP_List_Table`** with columns: nominee, company, category, status, judges assigned / submitted, average score (once available), submitted date. Filters by category and status, search by nominee or company, sortable columns, and pagination.
- **Bulk actions:** mark eligible, mark ineligible (requires a reason), assign judges (opens the assignment flow), export CSV.
- The single-entry screen shows all fields read-only, with a status change control and the audit trail for that entry.
- Every list query goes through a repository method. No `WP_Query` with heavy `meta_query` on hot paths.

### 6.3 Judging workflow

- **Assignment:** manual (per entry), bulk, or **auto-balance**. Auto-balance assigns `awardflow_judges_per_entry` judges to every eligible entry in a category, spreading the load evenly across that category's judge pool and skipping declared conflicts. It is idempotent: running it twice doesn't duplicate assignments.
- **Judge dashboard:** shortcode `[awardflow_judge_dashboard]` (front end, for logged-in judges) plus a matching admin page. It lists only the judge's assignments, grouped by category, with progress ("7 of 12 scored") and deadlines.
- **Blind judging:** when the category has blind judging on, judges never receive nominee name, company, role, supporting URL, email or nominator details. This is enforced **in the service and REST layers**, not just hidden in templates. Emails and nominator details are never shown to judges, even without blind judging.
- **Conflict of interest:** a judge can declare a conflict with a reason. The assignment becomes `conflicted`, scoring for it is blocked, managers are notified, and auto-balance can backfill another judge.
- **Criteria:** edited per category (name, guidance, weight 0.1 to 100, maximum score 1 to 100, at most 20). They lock once any judge has saved a score in the category.
- **Scoring:** one field per criterion, validated as a whole number between 0 and `max_score`, with an optional comment of up to 2,000 characters. Only eligible and shortlisted entries can be assigned or scored. **Save draft** or **Submit**. Submitted scores are locked. Only a manager can reopen an assignment (status `reopened`, audit logged, judge notified).
- The judging window is enforced on the server for every write path: form, REST and CLI.
- **Manager progress view:** completion per category and per judge, a list of overdue judges (work left within 3 days of the close), and a one-click reminder email (at most one per judge per category per day).

### 6.4 Results

- `ResultsCalculator` is a pure PHP domain class:
  - Weighted score per judge = Σ(score ÷ max_score × weight) ÷ Σ(weight), scaled to 100.
  - Entry score = mean of the judges' weighted scores, reported with the number of judges and the standard deviation.
  - **Optional normalisation (per category setting):** converts each judge's scores to z-scores within the category before averaging, so a harsh judge and a lenient judge count equally.
  - **Tie-break:** by default, the higher score on the highest-weighted criterion, then flag for a manager decision. Filterable via `awardflow_results_tiebreak`.
  - Normalised scores are reported on the category's 0 to 100 scale (overall mean + mean z × overall standard deviation), next to the raw score.
  - Entries tied after the tie-break share a rank and are flagged. "Shortlist top N" refuses to run when a tie straddles the cut-off.
  - An entry with fewer than the configured minimum of submitted judges is marked **"incomplete"**, never ranked silently.
- The results screen shows a ranked table per category. "Shortlist top N" sets the `awardflow_shortlist` status, with confirmation and an audit entry. Winner marking works the same way.
- Results are cached (object cache, falling back to a transient) and invalidated whenever a score is submitted or reopened in that category.
- **CSV export** (`awardflow_export_results`): results per category, plus a full scores export for audit. Output is streamed so large exports don't exhaust memory, and protected against CSV formula injection (cells starting with `=`, `+`, `-`, `@`, a tab or a carriage return are prefixed with an apostrophe).

### 6.5 Privacy (UK GDPR)

- **Personal data exporters and erasers** (`wp_privacy_personal_data_exporters` / `_erasers`) for nominee and nominator data, keyed by email.
- Erasure anonymises entries that have already been judged (keeps the scores, removes personal data) rather than deleting them, so results stay consistent.
- Suggested privacy-policy text via `wp_add_privacy_policy_content`.
- The audit log never stores personal data, only IDs and salted IP hashes.

### 6.6 REST API (`awardflow/v1`)

Every route has a real `permission_callback` (only the category list and nominations are open), a full `args` schema with `validate_callback` / `sanitize_callback`, and correct status codes (400, 401, 403, 404, 409 conflict, 422 validation, 429 rate limited). Collection routes send `X-WP-Total` and `X-WP-TotalPages`.

| Method | Route | Who |
|---|---|---|
| GET | `/categories` | Public (only categories open for nominations) |
| POST | `/nominations` | Public, rate-limited, uses `NominationService` |
| GET | `/entries` | `awardflow_review_entries`, filters: category, status, search, page, per_page |
| GET | `/entries/{id}` | `awardflow_review_entries` |
| POST | `/entries/{id}/status` | `awardflow_review_entries` |
| POST | `/categories/{id}/assignments/auto-balance` | `awardflow_assign_judges` |
| GET | `/judge/assignments` | `awardflow_judge_entries` (own assignments only) |
| GET | `/judge/assignments/{id}` | Assigned judge only: the entry as blind judging allows, the criteria and saved scores |
| POST | `/judge/assignments/{id}/conflict` | Assigned judge only |
| PUT | `/judge/assignments/{id}/scores` | Assigned judge only, window open, body includes `submit: bool` |
| GET | `/results/{category_id}` | `awardflow_view_results` |

Every route is documented in `docs/API.md` with request and response examples and `curl` commands using **Application Passwords**.

### 6.7 Ticketing page (optional)

- Shortcode `[awardflow_tickets]` renders ticket tiers (name, price, perks, availability, sold-out flag) configured in settings, with buttons linking to external checkout URLs. **No card handling inside WordPress.**

---

## 7. Performance

**Goal:** show, with real measurements, how custom tables and the right indexes compare with post meta for judging data.

1. **WP-CLI commands** in `src/Cli/`:
   - `wp awardflow seed --categories=20 --entries=20000 --judges=60 --per-entry=3 --seed=42`: deterministic fake data (fictional names), fully scored, using batched inserts in transactions with a progress bar.
   - `wp awardflow seed-naive …`: stores the **same** scores as post meta, for comparison.
   - `wp awardflow bench --runs=50`: times representative queries for both approaches and prints p50 / p95 / max in ms, plus row counts.
   - `wp awardflow reset`: removes all seeded data.
2. **Queries to benchmark:**
   - Category results (weighted averages for every entry in one category)
   - A judge's dashboard (their assignments with progress)
   - Manager progress view (completion per judge per category)
   - Entries list filtered by category and status, paginated
3. **Index experiment:** the results and dashboard queries **with and without** the composite indexes, with `EXPLAIN` and `EXPLAIN ANALYZE` captured for each.
4. **Cache effect:** results query cold vs warm, with the object cache.
5. **`docs/PERFORMANCE.md`** contains: machine and MySQL version, dataset sizes, the exact commands, real output, a summary table, and plain-English conclusions. Raw output is committed under `bench/results/`.
6. `composer bench` re-runs everything with one command.

If a measurement shows the post meta approach is fine at some scale, the document says so.

---

## 8. Quality

- **CI (GitHub Actions), on every pull request and push to `main`:**
  - PHPCS: `WordPress-Extra` + `WordPress-Docs` + PHPCompatibilityWP (PHP 8.1+)
  - PHPStan level 8 with the WordPress extension
  - PHPUnit unit and integration tests on the combinations listed in section 3
  - The release zip is built, installed on a fresh WordPress and activated with no PHP notices
  - On tags `v*`: the release zip is attached to a GitHub Release
- **Required test coverage (at minimum):**
  - `ResultsCalculator`: weights, scaling, normalisation, ties, incomplete entries
  - Nomination: closed window rejected, duplicate rejected, self-nomination rules, honeypot, rate limit, validation messages
  - Permissions matrix: anonymous, subscriber, judge (assigned, unassigned, conflicted), manager, admin, for every REST route
  - Blind judging: a judge's REST and dashboard responses contain **no** nominee personal data
  - Scoring: out-of-range scores rejected, submitted scores locked, reopen flow, window enforcement
  - SQL safety: malicious search and filter input returns safe results
  - Migrations: a fresh install creates tables, and an upgrade from the previous schema version migrates cleanly
  - Uninstall: data deleted only when the setting is on
  - Privacy: export returns the right data, erase anonymises correctly
- **`docs/SECURITY.md`:** a checklist showing where each protection lives (nonces, capabilities, `map_meta_cap`, prepare, escaping, rate limiting, uploads, CSV injection, PII in logs).
- **README.md:** a one-paragraph summary, demo links, screenshots of nomination → judging → results, headline performance numbers, an architecture diagram, a feature list, how to run locally, how to run the tests and benchmark, extension hooks, and a roadmap.

---

## 9. Demo

- **`blueprint.json` for WordPress Playground:** installs the latest release zip, activates the plugin, creates the demo pages, imports a small demo dataset (2 categories, ~30 entries, 3 judges), and logs in as an awards manager on the Results screen.
  - Playground runs on SQLite and is for exploring the interface. Performance numbers come from MySQL.
  - SQL is kept portable where it costs nothing.
- **Hosted demo** on MySQL: deploy steps are in `docs/DEPLOY.md`. Demo data resets nightly with `wp awardflow reset && wp awardflow seed …`.

---

## 10. Phases

| Phase | Branch | Scope | Done when |
|---|---|---|---|
| 0 | `phase-0-scaffold` | Repo layout, Composer, PHPCS/PHPStan/PHPUnit config, Docker environment, CI workflow, plugin bootstrap, README skeleton, DECISIONS.md | CI green on a minimal plugin that activates cleanly |
| 1 | `phase-1-data-model` | CPTs, custom statuses, custom tables + migrations, roles & capabilities, `map_meta_cap`, DATA-MODEL.md | Install/upgrade/uninstall tests pass |
| 2 | `phase-2-nominations` | `NominationService`, shortcode form, emails, Entries list table, bulk actions, status changes, audit log | Nomination test suite passes; accessible form verified |
| 3 | `phase-3-judging` | Criteria UI, assignments (manual/bulk/auto-balance), conflicts, judge dashboard, scoring draft/submit/reopen, blind judging | Permission matrix and blind-judging tests pass |
| 4 | `phase-4-results` | `ResultsCalculator`, normalisation, tie-breaks, results screen, shortlist/winners, caching, CSV exports | Calculator fully unit tested; export is safe against CSV injection |
| 5 | `phase-5-rest-api` | All `awardflow/v1` routes, schemas, API.md with curl examples | REST permission tests pass |
| 6 | `phase-6-performance` | Seed/bench/reset CLI, post meta comparison, index experiment, PERFORMANCE.md with real output | Numbers reproducible with `composer bench` |
| 7 | `phase-7-privacy-polish` | Privacy exporters/erasers, SECURITY.md, accessibility pass, Playground blueprint, DEPLOY.md, final README, tag `v1.0.0` | Release zip installs cleanly on a fresh WordPress |
| 8 (optional) | `phase-8-tickets` | `[awardflow_tickets]` shortcode, nomination form block | Shortcode and block tests pass |
