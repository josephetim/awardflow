# REST API

All routes are under `/wp-json/awardflow/v1`. Requests and responses are JSON. The API is a thin layer over the same services the admin screens and forms use, so the same rules, permission checks, audit records and hooks apply.

## Authentication

Only `GET /categories` and `POST /nominations` are public. Every other route needs a logged-in user with the right capability.

For scripts and other servers, use **Application Passwords** (WordPress 5.6 and later):

1. Go to **Users → Profile**, scroll to **Application Passwords**, enter a name such as "Results script" and click **Add New Application Password**.
2. Copy the password it shows. WordPress shows it only once.
3. Send it with HTTP Basic authentication, with your username. Application Passwords only work over HTTPS, unless the site is a local development site.

```sh
export SITE=https://awards.example.org
export AUTH='manager:abcd EFGH 1234 ijkl MNOP 5678'
curl -s -u "$AUTH" "$SITE/wp-json/awardflow/v1/entries"
```

An Application Password can do everything its user can, so create one per script and revoke it when it's no longer needed.

JavaScript running in the WordPress admin can use cookie authentication instead: send the `X-WP-Nonce` header with a nonce created by `wp_create_nonce( 'wp_rest' )`.

## Status codes

| Code | Meaning |
|---|---|
| 200 | Done. |
| 201 | Created (a nomination). |
| 400 | A parameter is missing or has the wrong type or value. The `rest_invalid_param` error lists which ones. |
| 401 | Not logged in, for a route that needs a user. |
| 403 | Logged in, but not allowed. |
| 404 | The entry, category or assignment doesn't exist. |
| 409 | The request conflicts with the current state: nominations or judging closed, scores already submitted, an invalid status change. |
| 422 | Validation failed. `data.errors` holds a message or code per field. |
| 429 | Too many nominations from one address. Try again later. |

Errors use the standard WordPress shape:

```json
{
  "code": "awardflow_judging_closed",
  "message": "Judging is not open for this category.",
  "data": { "status": 409 }
}
```

Collection routes send `X-WP-Total` (the number of items across all pages) and `X-WP-TotalPages` headers.

Entry statuses are written without the plugin prefix: `submitted`, `eligible`, `ineligible`, `withdrawn`, `shortlist`, `winner`.

## Public routes

### GET /categories

Categories open for nominations right now. Closed and scheduled categories are left out.

```sh
curl -s "$SITE/wp-json/awardflow/v1/categories"
```

```json
[
  {
    "id": 12,
    "name": "Sustainability Champion",
    "slug": "sustainability-champion",
    "description": "For the project that did most to cut energy use.",
    "nominations_close": "2027-03-31T23:59:00Z"
  }
]
```

### POST /nominations

Submits a nomination. It goes through the same checks as the form: the nomination window, field rules, duplicate nominee, consent and the per-address rate limit (5 an hour by default, `awardflow_nomination_rate_limit`).

| Field | Type | Required |
|---|---|---|
| `category_id` | integer | Yes |
| `nominee_name`, `nominee_company` | string, up to 191 characters | Yes |
| `nominee_role` | string | No |
| `nominee_email` | email | Yes |
| `nominator_name`, `nominator_email` | string, email | Yes |
| `nominator_relationship` | string | Yes |
| `statement` | string, within the category's word limit | Yes |
| `supporting_url` | URL | No |
| `consent` | boolean, must be `true` | Yes |

```sh
curl -s -X POST "$SITE/wp-json/awardflow/v1/nominations" \
  -H 'Content-Type: application/json' \
  -d '{
    "category_id": 12,
    "nominee_name": "Ada Example",
    "nominee_company": "Example Homes Ltd",
    "nominee_email": "ada@example.com",
    "nominator_name": "Grace Example",
    "nominator_email": "grace@example.com",
    "nominator_relationship": "Colleague",
    "statement": "Ada led the retrofit of 300 homes ...",
    "consent": true
  }'
```

`201 Created`:

```json
{ "status": "received", "message": "Thank you. Your nomination has been received." }
```

The response doesn't include the entry ID, so a visitor can't use it to look up entries.

`422` with a message per field:

```json
{
  "code": "awardflow_invalid_nomination",
  "message": "Some details need correcting.",
  "data": {
    "status": 422,
    "errors": {
      "nominee_email": "Nominee email must be a valid email address, like name@example.com.",
      "consent": "Confirm that the nominee would be happy to be nominated."
    }
  }
}
```

Other refusals: `409 awardflow_nominations_closed`, `409 awardflow_duplicate_nomination` and `429 awardflow_rate_limited`.

## Entries

Needs `awardflow_review_entries` (Awards Manager and Administrator).

### GET /entries

| Parameter | Default | Values |
|---|---|---|
| `category` | all | Category ID |
| `status` | every plugin status | One status name |
| `search` | | Matches nominee name, company or email |
| `page` | 1 | 1 or more |
| `per_page` | 20 | 1 to 100 |
| `orderby` | `submitted` | `nominee`, `company`, `category`, `status`, `submitted` |
| `order` | `desc` | `asc`, `desc` |

```sh
curl -s -i -u "$AUTH" "$SITE/wp-json/awardflow/v1/entries?category=12&status=eligible&per_page=50"
```

```
X-WP-Total: 134
X-WP-TotalPages: 3
```

```json
[
  {
    "id": 481,
    "category_id": 12,
    "category": "Sustainability Champion",
    "status": "eligible",
    "nominee_name": "Ada Example",
    "nominee_company": "Example Homes Ltd",
    "submitted_at": "2027-02-14T10:32:05+00:00"
  }
]
```

The list leaves out contact details. Fetch a single entry for those.

### GET /entries/{id}

```sh
curl -s -u "$AUTH" "$SITE/wp-json/awardflow/v1/entries/481"
```

```json
{
  "id": 481,
  "category_id": 12,
  "category": "Sustainability Champion",
  "status": "eligible",
  "status_reason": "",
  "statement": "Ada led the retrofit of 300 homes ...",
  "nominee": { "name": "Ada Example", "company": "Example Homes Ltd", "role": "", "email": "ada@example.com" },
  "nominator": { "name": "Grace Example", "email": "grace@example.com", "relationship": "Colleague" },
  "supporting_url": "",
  "submitted_at": "2027-02-14T10:32:05+00:00",
  "consent_at": "2027-02-14T10:32:05+00:00"
}
```

### POST /entries/{id}/status

Moves an entry to a new status. The allowed moves are the same as on the Entries screen, for example submitted → eligible or ineligible, and eligible → shortlist. Marking an entry ineligible needs a `reason` (up to 1,000 characters), which the nominator is told.

```sh
curl -s -X POST -u "$AUTH" "$SITE/wp-json/awardflow/v1/entries/481/status" \
  -H 'Content-Type: application/json' \
  -d '{ "status": "ineligible", "reason": "The project finished before the eligibility period." }'
```

Returns the updated entry, as above. Refusals: `400 awardflow_reason_required`, `409 awardflow_invalid_transition`, `404 awardflow_entry_not_found`.

## Assignments

### POST /categories/{id}/assignments/auto-balance

Needs `awardflow_assign_judges`. Gives every eligible entry in the category its judges from the category's pool, balancing the load. Pass `entry_ids` to balance only some entries. Running it again only fills gaps.

```sh
curl -s -X POST -u "$AUTH" "$SITE/wp-json/awardflow/v1/categories/12/assignments/auto-balance"
```

```json
{
  "assigned": 402,
  "short": [ { "entry_id": 517, "judges_needed": 1 } ]
}
```

`short` lists entries that couldn't get enough judges, usually because too few pool members are free of conflicts. Refusals: `404 awardflow_category_not_found`, `409 awardflow_empty_pool`.

## Judging

Needs `awardflow_judge_entries`. A judge only ever sees and changes their own assignments; anyone else's answer `403`. When the category uses blind judging, the entry holds only a reference and the statement, never the nominee's or nominator's details.

### GET /judge/assignments

```sh
curl -s -u "judge:app password here" "$SITE/wp-json/awardflow/v1/judge/assignments"
```

```json
[
  {
    "id": 9031,
    "entry": "Entry 481",
    "status": "assigned",
    "category_id": 12,
    "category": "Sustainability Champion",
    "judging_open": true,
    "judging_closes": "2027-04-30T23:59:00Z"
  }
]
```

Assignment statuses: `assigned` (scoring not finished), `submitted` (locked), `conflicted`. Conflicted assignments are left out of the list.

### GET /judge/assignments/{id}

The entry as the judge may see it, the criteria and any saved scores.

```json
{
  "id": 9031,
  "status": "assigned",
  "category_id": 12,
  "category": "Sustainability Champion",
  "judging_open": true,
  "judging_closes": "2027-04-30T23:59:00Z",
  "blind": true,
  "entry": { "id": 481, "reference": "Entry 481", "statement": "Ada led the retrofit of 300 homes ..." },
  "criteria": [
    { "id": 31, "label": "Impact", "description": "", "weight": 2, "max_score": 10 },
    { "id": 32, "label": "Innovation", "description": "", "weight": 1, "max_score": 5 }
  ],
  "scores": { "31": { "score": 7, "comment": "Strong evidence." } }
}
```

### PUT /judge/assignments/{id}/scores

Saves a draft, or submits with `"submit": true`. A draft may leave criteria out; a submission needs a whole-number score for every criterion, from 0 to its maximum. Comments are optional, up to 2,000 characters, but a comment needs a score. Submitted scores are locked until a manager reopens them. Scores can only be written while the category's judging window is open.

```sh
curl -s -X PUT -u "judge:app password here" "$SITE/wp-json/awardflow/v1/judge/assignments/9031/scores" \
  -H 'Content-Type: application/json' \
  -d '{ "scores": { "31": 7, "32": 4 }, "comments": { "31": "Strong evidence." }, "submit": true }'
```

Returns the assignment, as above, with `"status": "submitted"`.

`422` gives a code per criterion: `score_required`, `score_range`, `comment_too_long` or `comment_needs_score`.

```json
{
  "code": "awardflow_invalid_scores",
  "message": "Some scores need correcting.",
  "data": { "status": 422, "errors": { "31": "score_range" } }
}
```

Other refusals: `409 awardflow_scores_locked`, `409 awardflow_judging_closed`, `409 awardflow_not_in_judging`.

### POST /judge/assignments/{id}/conflict

Declares a conflict of interest, before submitting. The reason (up to 255 characters) is seen only by the awards team, and a manager can then assign someone else.

```sh
curl -s -X POST -u "judge:app password here" "$SITE/wp-json/awardflow/v1/judge/assignments/9031/conflict" \
  -H 'Content-Type: application/json' \
  -d '{ "reason": "I worked with the nominee last year." }'
```

```json
{ "id": 9031, "status": "conflicted" }
```

## Results

### GET /results/{category_id}

Needs `awardflow_view_results`. Ranked entries come first, in rank order, then incomplete entries (fewer submitted judges than the category's minimum), which have no rank. Scores are out of 100. With normalisation on, `score` is normalised and `raw_score` is the plain mean; otherwise they're equal. `criteria` holds each criterion's mean score as a percentage of its maximum.

```sh
curl -s -u "$AUTH" "$SITE/wp-json/awardflow/v1/results/12"
```

```json
[
  {
    "rank": 1,
    "entry_id": 481,
    "nominee_name": "Ada Example",
    "nominee_company": "Example Homes Ltd",
    "status": "eligible",
    "score": 81.6667,
    "raw_score": 81.6667,
    "judges": 3,
    "std_dev": 4.714,
    "criteria": { "31": 80, "32": 86.6667 },
    "tied": false,
    "incomplete": false
  }
]
```

`tied` is true when entries still share a score after the tie-break and need a manager's decision. Results are cached and refreshed whenever scores are submitted or reopened, an entry's status changes, or the category is saved.
