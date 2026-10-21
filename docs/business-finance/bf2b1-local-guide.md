# BF2b1: manual quotation recipient sharing and decisions

Requires accepted BF1/BF2a plus current local PostgreSQL/real Redis (Windows6380
if configured that way) and existing Docker/browser acceptance dependencies.
No AWS, sends or production setup. Apply all complete files over accepted BF2a.
Run the verifier on the designated disposable local test database: existing
migration tests reset its schema with migrate:fresh.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_business_finance_bf2b1.ps1
```

Tests explicitly enable sandbox recipient access and require real Redis. Ordinary
manual local API use separately requires migration/grants with migrator credentials:
`php artisan migrate`, `php artisan furaia:apply-grants`, then set
BF_RECIPIENT_ACCESS_ENABLED=true in the local environment and `php artisan config:clear`.
REDIS_FINANCE_PUBLIC_DB defaults2 and uses existing REDIS_HOST/PORT/password/TLS.
Keep phpredis configured. No production/staging bypass flag is provided.

## API flow

Private paths start `/api/v1/businesses/{business}/finance/quotations/{quotation}`.
They require existing sandbox customer bearer, current documents.share membership
and Idempotency-Key. Provision grants using BF1's reviewed operator path, not a
public membership endpoint. Issued buyer snapshot must have name and valid email;
adding an email to a contact after issue requires a new issued revision to share.

| Request | Body | Result |
| --- | --- | --- |
| POST /shares | expected_version, revision, expires_at UTC | First response token once; revokes previous share |
| POST /shares/revoke | expected_version, revision, share_id | Revokes exactly scoped share; no secret returned |
| POST /api/v1/public/finance/quotations/view | Empty JSON object | X-Quotation-Token grants minimal issued view |
| POST /api/v1/public/finance/quotations/decision | revision, decision ACCEPTED/REJECTED, acknowledged true | Same header plus Idempotency-Key; immutable decision |

Share expiry is future, no more than7 days, no later than quotation validity.
First share response includes share_id/revision/expires_at/token_available=true/
token. Persisted FINAL replay contains metadata and token_available=false only.
Do not print/log or store the response token in the frontend's persistent storage.
Transmit manually using an approved private channel. This backend batch does not
send it or host a recipient web page. A lost response needs a NEW key to replace
and revoke the old share; retrying the same key cannot recover a secret.

Recipient JSON includes no email/address/phone, tenant IDs, tax identifiers or
payment instructions. No token in URL/query/body: send X-Quotation-Token. Existing
dashboard and staff auth are independent; a recipient capability gives neither.
Use returned number+revision and immutable snapshot values for display; text must
be escaped by the future frontend. Public responses enforce no-store/no-referrer.

Decision example body:

```json
{"revision":1,"decision":"ACCEPTED","acknowledged":true}
```

This is intended-recipient binding plus bearer acknowledgement, not verified
identity/signature evidence or payment. State stays ISSUED; private GET adds
current decision=ACCEPTED/REJECTED and increments aggregate version. No silent
revision/cancellation after decision. BF3 will convert exact accepted source into
an invoice. No balance/journal/operation/receipt is created. Nonmonetary access
works with money writes disabled; existing financial replay semantics stay intact.

Same valid capability/key/input replays decision. A revoked/expired capability
returns404 even for replay. New conflicting key or changed decision returns409.
429 includes authoritative remaining budget/Retry-After;503 on Redis/outage denies
access, not an invitation to treat an invoice/quotation as accepted. Retry safely
with the same key, but do not automatically rotate an uncertain capability.

## Completion boundaries

BF2b1 manual access is one complete testable workflow. Automated notifications,
delivery preferences/consent, outbox routing/attempts/retries, recipient web UI,
PDF output, invoice conversion, payments and provider integration remain pending.
BF2b2 will implement delivery using existing outbox contracts; no dummy sends or
placeholder outbox delivery claims are included now. Public staging/production
activation remains blocked. AWS remains deferred.

Share complete verifier output before committing; fix failures within this batch.
After local success, stage only BF2b1-FILES.txt entries, push and confirm BOTH CI
jobs on the exact commit before the next batch. A local commit cannot run remote CI.
