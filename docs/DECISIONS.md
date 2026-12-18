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

## 10. An entry's category is its `post_parent`

**Context:** Every list, results and duplicate check filters entries by category. Post meta is the usual place for such a link, but `wp_postmeta` has no index on `meta_value`, so filtering by it needs a join that scans every row with that key.

**Decision:** Store the category in `post_parent`. WordPress indexes `post_parent` in `wp_posts`, and core functions already understand it.

**Rejected:** A meta key, for the reason above. A taxonomy, which would need two extra joins and suits many-to-many links, while an entry has exactly one category.

**Trade-off:** `post_parent` usually means a page hierarchy, so the code and DATA-MODEL.md say clearly what it means here.

## 11. Personal details in their own table

**Context:** Each entry holds the personal details of two people. Duplicate checks look them up by email, privacy requests look them up by email, and blind judging must keep them away from judges.

**Decision:** A table `awardflow_entries`, one row per entry, with indexes on both email columns. The supporting statement stays in `post_content`.

**Why:** Email lookups use an index instead of scanning post meta. Erasure updates one row. Personal data sits in one place that the judging code never reads.

**Rejected:** Post meta, which can't index the values and spreads personal data over many rows.

## 12. Permission and state are separate questions

**Context:** A judge who has submitted their scores can't change them, but may still view them.

**Decision:** `awardflow_score_entry` answers "may this person score this entry at all?", which needs a judging capability and an assignment that is not conflicted. Whether scores are still editable (not submitted, judging window open) is checked by the scoring service. Refusals map to `do_not_allow`, which even a multisite super admin can't override.

**Why:** It lets the REST API tell "not allowed" (403) apart from "not now" (409), and keeps the capability check cheap.

## 13. Versioned schema with a lock

**Context:** Plugins can be updated without being reactivated, and many requests can arrive at once just after an update.

**Decision:** Store `awardflow_db_version`. On activation, and whenever it is behind the code, take a lock (`add_option()` fails if the option exists), run `dbDelta()`, then run numbered data migrations newer than the stored version. A lock older than ten minutes is taken over. If a table can't be created, the version stays behind, so the next request retries, and administrators see the database's error.

**Rejected:** Running `dbDelta()` on every request, which is slow. Relying on the activation hook alone, which doesn't run on updates or on every site of a network.

## 14. Install tests use temporary tables with their own prefix

**Context:** The WordPress test suite wraps each test in a transaction, and turns `CREATE TABLE` and `DROP TABLE` into their TEMPORARY forms so tests can't damage the database.

**Decision:** `Tables` takes an optional fixed prefix. Install and uninstall tests use their own prefix, so they create, upgrade and drop real schemas that exist only for that connection. The smoke test covers real (non-temporary) tables on a fresh site.

**Catch:** MySQL commits the open transaction on `ALTER TABLE`, even for a temporary table. The upgrade test needs an `ALTER`, so it commits deliberately at the end, leaving the database as a real upgrade would: current version, no lock. Without that, a leftover lock row made a later test fail, but only on a fresh database.

**Also:** `Tables` reads the prefix on every call, because on multisite `switch_to_blog()` changes it.

## 15. Options are deleted by name

**Context:** The first version deleted every option matching `awardflow_%`. The smoke test, whose site uses the table prefix `awardflow_smoke_`, showed that this also deletes `awardflow_smoke_user_roles`, the option holding the site's roles.

**Decision:** `Uninstaller::OPTIONS` lists every option by name. Only transients are matched by pattern, because their names never include the table prefix. A test checks that the site's roles survive.

## 16. The linter keeps SQL in repositories

**Decision:** PHPCS reports direct database queries everywhere except `src/Repository`, `src/Install` and the tests. Queries use `$wpdb->prepare()` with `%i` for table names, which WordPress has supported since 6.2.

**Note:** The WordPress SQL rules only recognise a variable called `$wpdb`, so methods copy `$this->wpdb` into a local `$wpdb` first.

## 17. Safe defaults for new categories

**Decision:** Blind judging is on and self-nomination is off unless a manager changes them. At least 2 submitted judges are needed before an entry is ranked, with 3 assigned by default.

**Why:** With 3 judges, one conflict of interest still leaves a rankable entry, while a single judge's opinion is never enough on its own.

## 18. Invalid category settings save nothing

**Context:** The specification asks for invalid dates to be shown as a notice, never failing silently.

**Decision:** If any setting breaks a rule, none of the settings are saved. The form shows the submitted values again with every problem listed. Saving only the valid fields could leave a category with a schedule nobody intended.

## 19. The nomination form posts back to its own page

**Context:** After an error, the form must show the visitor's input again. Posting to `admin-post.php` would mean keeping that input, which is personal data, in a transient between two requests.

**Decision:** The form posts to the page it's on, and the submission is handled on `template_redirect`, before any output. On error, the same request renders the form with the input and the errors, so nothing is stored. On success, the visitor is redirected (303) to the page with `?awardflow_nominated=1`, so refreshing doesn't send the nomination twice.

**Also:** A filled-in honeypot redirects exactly like a success, so a bot learns nothing, but nothing is stored.

## 20. Only valid submissions count towards the rate limit

**Context:** The limit is 5 nominations per hour per hashed IP address. Testing the form over HTTP showed that, when every attempt counted, a visitor correcting a few mistakes was locked out for an hour.

**Decision:** The limit is checked after the field rules and before the duplicate check. Mistakes never count. Valid submissions and duplicate attempts do, so the limit still slows down anyone probing whether a person has been nominated.

**Trade-off:** A flood of invalid submissions is not limited. They store nothing and cost a few validation checks each.

## 21. One status service, with a fixed list of allowed moves

**Decision:** Every status change goes through `EntryStatusService`, which checks the capability, the allowed moves in `EntryStatusTransitions`, and the reason, then writes the audit log and fires `awardflow_entry_status_changed`. For example, an entry can't jump from Submitted to Winner. Marking an entry ineligible always needs a reason.

**Privacy:** The reason is free text, so it's kept on the entry (post meta `awardflow_status_reason`), and the audit log only records that there was one.

## 22. Manager emails hold no personal details

**Decision:** The nominator's confirmation repeats the names they typed, because it goes back to them. The manager notification only names the category and links to the entry in the admin. Emails get forwarded and stored outside the site, where the site's access controls and erasure tools can't reach them.

## 23. The Awards menu belongs to the plugin

**Decision:** AwardFlow adds its own top-level Awards menu, which needs `awardflow_review_entries`. Entries is its first screen, followed by Categories, Audit log and Settings. Categories were the top-level menu in Phase 1; they now sit under Awards.

**Why:** The menu has to open on something every reviewer can see. Categories need `awardflow_manage_awards`, which reviewers may not have.

## 24. The smoke test drives the site over HTTP

**Context:** All the unit and integration tests passed while every admin page crashed: a class constant on `EntriesListTable` loaded the class before WordPress had loaded its parent, `WP_List_Table`. Tests load WordPress differently from a real request, so they couldn't see it.

**Decision:** The smoke test now starts PHP's built-in web server on the freshly installed release zip. It sends a nomination through the form, logs in, and opens every AwardFlow admin screen. It fails on an HTTP error, on WordPress's "critical error" page, or on any PHP notice in the log. With the original bug put back, the smoke test fails.

## 25. A category's judge pool is one meta row per judge

**Decision:** The judges who can be assigned in a category are stored as repeated post meta, `awardflow_judge`, one row per user ID, rather than one serialised array.

**Why:** "Which categories is this judge in?" is an exact match on `meta_key` and `meta_value`, not a `LIKE` search inside serialised arrays, and adding or removing one judge never rewrites the rest. Users who lose the judge role drop out of the pool when it's read, so the pool can't hand work to someone who can no longer score.

## 26. Assignments are made with INSERT IGNORE

**Decision:** The assignments table has a unique key on `(entry_id, judge_id)`, and `AssignmentRepository::create()` uses `INSERT IGNORE`, returning 0 when the pair exists.

**Why:** Two managers, or a double-clicked button, can run auto-assignment at the same moment. The database refuses the duplicate, so the app doesn't need a lock, and running auto-assignment twice is safe by construction.

## 27. Blind judging is enforced where judge data is built

**Decision:** Everything a judge sees comes from `JudgingView`. With blind judging on, it reads only the entry ID, a neutral reference ("Entry 42") and the supporting statement. Nominee name, company, role and supporting URL aren't read at all, so a template can't print them by mistake. Nominee and nominator emails, and who nominated the entry, are never given to judges, blind or not.

**Known limit:** The supporting statement is free text and may name the nominee. Managers should check statements during eligibility review. This is noted in the README.

## 28. Criteria lock once scoring starts

**Decision:** A category's criteria can be edited freely until any judge saves a score in it, even a draft. After that the criteria box is read-only.

**Why:** Changing a maximum, a weight, or deleting a criterion would silently change the meaning of scores already given. Criteria are updated in place by ID, so edits made before scoring don't break anything.

## 29. Only eligible and shortlisted entries are judged

**Decision:** Assignments can only be made to entries that are Eligible or Shortlisted, and scores can only be written while the entry is still in one of those statuses and the category's judging window is open. Each check runs in `ScoringService` on every write, not just when the form is shown.

## 30. A conflicted assignment is kept, not deleted

**Decision:** When a judge declares a conflict, their draft scores are deleted and the assignment stays, with status `conflicted` and the reason. The reason is shown only to people who assign judges, in the entry's Judges section. The email to managers names the judge and the entry reference, not the nominee.

**Why:** Keeping the row means auto-assignment never picks that judge for the entry again, and the conflict stays on record.

## 31. Overdue means "work left within three days of the close"

**Decision:** On the progress screen, a judge is overdue when judging closes within 3 days and they still have entries to score. Managers can send one reminder per judge per category per day. The limit reuses the nomination rate limiter.

**Why:** A fixed rule is easy to explain to managers. The three-day window and the daily limit are constants that can become settings if programmes need different values.

## 32. Scores are saved with ON DUPLICATE KEY UPDATE ... VALUES()

**Decision:** Saving scores writes every criterion in one multi-row `INSERT ... ON DUPLICATE KEY UPDATE score = VALUES(score)`.

**Why:** MySQL 8.0.20 deprecated `VALUES()` in favour of a row alias, but MariaDB, which the plugin supports, doesn't accept the alias. `VALUES()` works on both and still works on MySQL 8.4.

## 33. A comment is stored with its score

**Decision:** Saving a draft with a comment but no score for that criterion is refused with a message, rather than silently dropping the comment.

**Why:** Scores are stored one row per criterion, and the row needs a score. Making the score column nullable for drafts would mean every results query has to tell "not scored" from "scored 0".

## 34. Normalised scores are shown on the 0 to 100 scale

**Context:** With normalisation on, each judge's weighted scores become z-scores across the entries that judge scored, and an entry's z-scores are averaged. A mean z-score such as 0.84 means nothing to an awards manager.

**Decision:** The mean z-score is put back on the category's scale: the overall mean of all weighted scores plus z × their overall standard deviation. The ranking is the same as ranking by z, and the number reads like a score. The raw score is shown next to it. A judge who scored only one entry, or gave every entry the same score, contributes z = 0, because their scores say nothing about relative merit.

**Trade-off:** A normalised score can, rarely, fall just outside 0 to 100. It isn't clamped, because clamping could create false ties.

## 35. Results are cached and cleared by events

**Decision:** A category's results are cached in a transient for up to a day. WordPress stores transients in the object cache when the site has one, and in the options table otherwise, so this covers both setups with one code path. The cache is cleared when scores are submitted or reopened, when an entry's status changes, and when the category is saved, for example to change the minimum judges or turn on normalisation.

**Why not a version counter:** Clearing on events keeps the cache key simple. Every change that can affect results already fires one of these hooks, and the tests check each one.

## 36. Ties share a rank and are flagged, never broken silently

**Decision:** Entries with equal scores go to the tie-break: by default, the higher mean on the highest-weighted criterion, replaceable through `awardflow_results_tiebreak`. If that can't separate them, they share the rank (1, 1, 3), both are flagged "needs a decision", and "Shortlist top N" refuses to run when such a tie straddles the cut-off. The manager resolves it by changing statuses by hand.

**Why:** Choosing between tied entries is a judgement for people. Ordering them by ID, or by whichever came first, would look like a decision when it isn't.

## 37. What counts towards results

**Decision:** Only submitted assignments count. Drafts, conflicted assignments and reopened ones don't, until they're submitted again. Entries appear if they are Eligible, Shortlisted or Winners. An entry made ineligible or withdrawn after scoring drops out, though its scores stay in the audit export.

## 38. Shortlisting and winners have a confirmation step

**Decision:** "Shortlist top N" and "Mark winner" open a confirmation page that lists exactly what will change. Nothing changes until the manager confirms with a POST that has its own nonce. Both go through `EntryStatusService`, so each change is audited and fires `awardflow_entry_status_changed`. Shortlisting also writes one `results.shortlisted` record on the category.

**Why a page, not a JavaScript prompt:** It works without JavaScript, screen readers announce it like any page, and it shows the list of entries rather than a yes or no question.

## 39. Exports stream in batches

**Decision:** The full scores export reads 500 rows at a time, ordered by score ID and starting after the last ID read (keyset pagination), and writes each row to `php://output` as it goes. Memory use stays flat however many scores there are, and every batch is as fast as the first. `OFFSET` would get slower with each page. Every cell goes through `CsvCell`, so text starting with `=`, `+`, `-`, `@`, a tab or a carriage return can't run as a spreadsheet formula.

## 40. The REST API is a thin layer over the services

**Decision:** Each controller in `src/Rest/` reads its arguments, calls the same service the admin screen or form uses, and formats the result. No rule lives in a controller. A nomination over REST goes through `NominationService`, a status change through `EntryStatusService`, and scores through `ScoringService`, so the API gets the same validation, audit records, emails and hooks, and can't drift from the screens. The services already return `WP_Error` objects with an HTTP status, which WordPress turns into the response.

## 41. Permissions answer 401 or 403, and other judges' assignments answer 403

**Decision:** Each route's `permission_callback` checks a capability and uses `rest_authorization_required_code()`, so a visitor gets 401 and a logged-in user without the capability gets 403. Ownership is checked in the service, after the capability. A judge asking for an assignment that isn't theirs gets 403, whether or not it exists, so IDs can't be probed to find out how many assignments there are. A test walks every registered route and fails if any but the two public ones has no permission check.

## 42. Short status names in the API

**Decision:** The API writes entry statuses as `eligible`, `shortlist` and so on, without the `awardflow_` prefix used in `wp_posts`. The prefix exists to keep post statuses from clashing with other plugins, which means nothing to an API client. The argument schemas list the allowed values, so a wrong one is refused with 400 before any code runs.

## 43. A nomination response reveals nothing

**Decision:** `POST /nominations` answers 201 with a thank-you message and no entry ID, because the caller is an anonymous visitor who has no use for it and could use it to guess how many nominations there are. A request that fills in the honeypot field gets the same 201, so bots can't tell they were caught. Refusals carry a message per field, from the same list as the form.

## 44. An extra route for one assignment

**Decision:** The specification's judge routes let a judge list assignments and write scores, but not read one assignment. `GET /judge/assignments/{id}` fills that gap: it returns the entry (as blind judging allows), the criteria and any saved scores, so a client can show a scoring form. It uses `JudgingView`, the same class as the dashboard, so blind judging applies here too.
