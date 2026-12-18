# Data model

AwardFlow uses WordPress posts where WordPress already does the job well, and custom tables where the workload needs its own indexes.

```mermaid
erDiagram
    wp_posts_category ||--o{ wp_posts_entry : "post_parent"
    wp_posts_category ||--o{ awardflow_criteria : "category_id"
    wp_posts_entry ||--|| awardflow_entries : "entry_id"
    wp_posts_entry ||--o{ awardflow_assignments : "entry_id"
    wp_users ||--o{ awardflow_assignments : "judge_id"
    awardflow_assignments ||--o{ awardflow_scores : "assignment_id"
    awardflow_criteria ||--o{ awardflow_scores : "criterion_id"
    wp_users |o--o{ awardflow_audit_log : "actor_id"

    wp_posts_category {
        bigint ID PK
        varchar post_type "awardflow_category"
        text post_title "category name"
    }
    wp_posts_entry {
        bigint ID PK
        varchar post_type "awardflow_entry"
        bigint post_parent FK "category"
        varchar post_status "awardflow_submitted and so on"
        longtext post_content "supporting statement"
    }
    awardflow_entries {
        bigint entry_id PK
        varchar nominee_name
        varchar nominee_company
        varchar nominee_email
        varchar nominator_email
        datetime consent_at
        datetime anonymised_at
    }
    awardflow_criteria {
        bigint id PK
        bigint category_id
        varchar label
        decimal weight
        tinyint max_score
        smallint sort_order
    }
    awardflow_assignments {
        bigint id PK
        bigint entry_id
        bigint judge_id
        bigint category_id "copy, for progress queries"
        enum status
        datetime submitted_at
    }
    awardflow_scores {
        bigint id PK
        bigint assignment_id
        bigint entry_id
        bigint judge_id
        bigint criterion_id
        tinyint score
    }
    awardflow_audit_log {
        bigint id PK
        bigint actor_id
        varchar action
        varchar object_type
        bigint object_id
        char ip_hash "salted, never the raw IP"
    }
```

Every custom table name starts with the site's table prefix, for example `wp_awardflow_scores`. All times are stored in UTC.

## Posts

### `awardflow_category`

One award category, edited in the admin by awards managers. Its settings are post meta, registered with types and defaults so a new category is valid before anyone edits it.

| Meta key | Type | Default | Meaning |
|---|---|---|---|
| `awardflow_nomination_opens` / `_closes` | integer | 0 (not set) | Nomination window, as UTC timestamps |
| `awardflow_judging_opens` / `_closes` | integer | 0 (not set) | Judging window, as UTC timestamps |
| `awardflow_eligibility_from` / `_to` | string | empty | Eligible work period, as `Y-m-d` |
| `awardflow_blind_judging` | boolean | true | Hide nominee details from judges |
| `awardflow_judges_per_entry` | integer | 3 | Judges assigned to each entry, 1 to 20 |
| `awardflow_min_judges` | integer | 2 | Submitted judges needed before an entry is ranked |
| `awardflow_shortlist_size` | integer | 5 | Entries shortlisted, 1 to 100 |
| `awardflow_allow_self_nomination` | boolean | false | Allow nominating yourself |
| `awardflow_normalise_scores` | boolean | false | Adjust for harsh and lenient judges |

The category's **judge pool** is repeated post meta `awardflow_judge`, one row per judge user ID. See decision 25.

A window with a missing start or end is closed. The settings box refuses to save settings that break a rule, such as judging opening before nominations close, and explains why.

### `awardflow_entry`

One nomination. Never public: WordPress won't serve it on the front end, in search or through the REST API.

- **Category:** `post_parent`. WordPress indexes it, so filtering entries by category needs no meta join. See decision 10.
- **Stage:** `post_status`, one of `awardflow_submitted`, `awardflow_eligible`, `awardflow_ineligible`, `awardflow_shortlist`, `awardflow_winner` and `awardflow_withdrawn`. WordPress stores statuses in 20 characters, and a unit test checks every name fits.
- **Supporting statement:** `post_content`.
- **Personal details:** the `awardflow_entries` table, not post meta. See decision 11.
- **Status reason:** post meta `awardflow_status_reason`, set when an entry is marked ineligible and cleared when it moves on. Status changes follow a fixed list of allowed moves. See decision 21.

## Custom tables

### `awardflow_entries`

Personal details of the nominee and nominator, one row per entry, keyed by the entry's post ID.

| Index | Columns | Serves |
|---|---|---|
| `PRIMARY` | `entry_id` | Loading an entry's details |
| `nominee_email` | `nominee_email` | Duplicate nomination checks, privacy export and erasure |
| `nominator_email` | `nominator_email` | Privacy export and erasure |

`anonymised_at` is set when a privacy erasure replaces the details of a judged entry, so its scores can stay.

### `awardflow_criteria`

The scoring criteria of a category, with a weight and a maximum score each.

| Index | Columns | Serves |
|---|---|---|
| `category_sort` | `category_id, sort_order` | Loading a category's criteria in display order |

### `awardflow_assignments`

Which judge scores which entry, and how far they have got.

| Index | Columns | Serves |
|---|---|---|
| `entry_judge` (unique) | `entry_id, judge_id` | One assignment per judge and entry, and the scoring permission check |
| `judge_status` | `judge_id, status` | A judge's dashboard |
| `category_status` | `category_id, status` | Progress per category |

`category_id` repeats the entry's category on purpose, so progress queries don't need to join `wp_posts`. Status is one of `assigned`, `conflicted`, `submitted` and `reopened`.

### `awardflow_scores`

One score per judge, criterion and entry.

| Index | Columns | Serves |
|---|---|---|
| `assignment_criterion` (unique) | `assignment_id, criterion_id` | Saving a draft twice updates the same rows |
| `entry` | `entry_id` | Results for an entry |
| `judge` | `judge_id` | A judge's scores, and normalisation per judge |

### `awardflow_audit_log`

A record of important actions, such as status changes and reopened scores. It holds IDs and a salted hash of the IP address, never personal data.

| Index | Columns | Serves |
|---|---|---|
| `object` | `object_type, object_id` | The history of one entry |
| `created` | `created_at` | The latest actions, and removing old rows |

## Schema versions

The schema version is stored in the option `awardflow_db_version`. On activation, and on any request where that version is behind the code, the installer:

1. Takes a lock, so two requests never upgrade at once.
2. Runs `dbDelta()`, which creates missing tables and adds missing columns and indexes.
3. Runs any data migrations newer than the stored version, oldest first.
4. Updates roles and capabilities, then stores the new version.

If a table can't be created, the version stays behind so the next request retries, and administrators see the database's error message.

## Roles and capabilities

| Capability | Awards Judge | Awards Manager | Administrator |
|---|---|---|---|
| `awardflow_judge_entries` | Yes | Yes | Yes |
| `awardflow_manage_awards`, `awardflow_review_entries`, `awardflow_assign_judges`, `awardflow_view_results`, `awardflow_export_results` | | Yes | Yes |

**Scoring rule:** `awardflow_score_entry` is checked for one entry, for example `current_user_can( 'awardflow_score_entry', $entry_id )`. It is granted only to a user with `awardflow_judge_entries` and an assignment to that entry that is not conflicted. Even administrators need an assignment.
