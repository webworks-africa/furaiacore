# BF2a: private quotations, local acceptance

AWS remains deferred. Requires existing local PostgreSQL migrator/runtime role,
real Redis and Docker for the inherited complete acceptance checks. Run against
the project's designated local test database: migration tests use migrate:fresh
as the existing suite does. Do not run this acceptance suite on a database with
valuable application data.

Apply the complete batch over the accepted BF1 repository. No Composer dependency
change. The new migration follows BF1; the existing grant command includes new
nonmonetary tables/functions. The verifier's tests migrate the test database.
Normal application development setup separately uses `php artisan migrate` then
`php artisan furaia:apply-grants` with migrator credentials. Runtime stays locked.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_business_finance_bf2a.ps1
```

The verifier runs focused no-skip tests, Pint, PHPStan, official OpenAPI schema/
actual routes/actual response contracts, then the existing full mandatory suite,
real Redis tests, browser, infrastructure, image and dependency checks. It calls
no AWS API, sends no notification and provisions nothing. CI runs focused finance
checks plus the full suite on every pushed branch. A local commit alone cannot
start remote CI; push the commit and verify both jobs on that exact commit.

## Working API

All paths start `/api/v1/businesses/{business}/finance/quotations`; existing
sandbox customer bearer and active scoped BF1 memberships are required. Do not
use a Cognito staff token. Business provisioning remains the reviewed BF1 operator
step. Configure seller display_name and a contact first through BF1 endpoints.

| Method and suffix | Current permission | Input |
| --- | --- | --- |
| GET / | finance.view | limit 1..100 (default20), UUID cursor |
| POST / | documents.draft | complete draft, Idempotency-Key |
| GET /{quotation} | finance.view | current revision |
| GET /{quotation}/revisions/{revision} | finance.view | exact revision >=1 |
| PUT /{quotation} | documents.draft | complete replacement draft + expected_version |
| POST /{quotation}/issue | documents.issue | expected_version |
| POST /{quotation}/revise | documents.draft | expected_version |
| POST /{quotation}/cancel | documents.issue | expected_version, reason |

Each mutation requires Idempotency-Key. New keys for a stale version fail409;
retry same key/inputs after ambiguous timeout. FINAL replay returns the original
body even if later state/derived expiry differs. Fetch GET for current state.
Read revision metadata distinguishes current_revision (aggregate) and revision
(selected historical version). Snapshot is null before issue; expired applies to
selected issued revision. Use snapshot for issued rendering, never live profiles.
The current state is a private lifecycle; it is not acceptance or payment status.

Draft JSON (replace contact UUID and validity with actual future UTC values):

```json
{
  "contact_id": "019a0123-4567-7123-8123-012345678901",
  "currency": "KES",
  "valid_until": "2026-12-31T20:59:59Z",
  "terms": "Quotation terms",
  "lines": [
    {"description": "Design service", "quantity": "1.5", "unit_minor": "101", "discount_percent": "10", "tax_rule_id": "EXAMPLE"}
  ]
}
```

EXAMPLE must be a configured BF1 tax rule. Omit tax_rule_id for zero tax. Numeric
JSON money/quantity/discount and caller tax_percent are rejected. Rounding for
this example with configured 16% exclusive tax is gross152, discount15, net137,
tax22, total159 minor units. No invoice, collection, notification or balance
change occurs. Branding is plain text; PDF output comes with invoice work.

## Required result

Share complete verifier output. Resolve failures within this batch. Once local
checks pass, review BF2a-FILES.txt, stage only those files, commit/push and require
both CI jobs before BF2b. Do not stage caches/logs or unrelated untracked files.
Public sharing, recipient acceptance, conversion, provider integration and staging
are not complete. AWS input collection is not needed for this batch.
