# Furaia

Kenya shilling e-money core.

## Status

**Synthetic money-processing core: complete.**
**Operational R1 backend: partially implemented. Not ready for operational or live-money use.**

The ledger, transaction engine, outbox, audit, reconciliation, sandbox identity, staff permissions, and maker-checker are implemented and tested. Real KYC, real rail integration, staff SSO, and several operational controls remain. Those require external decisions or contracts before they can be built or enabled.

External gates that are not engineering decisions:

- **G01/G02** — issuer/sponsor structure and safeguarding model. Legal and CBK.
- **Real KYC provider** — selection and contract.
- **Real rail provider** — selection and certification against the provider's actual submission, callback, inquiry, timeout, and settlement semantics.
- **Staff SSO** — Cognito is selected in C4; private reviewer access, enrollment/recovery and deployment inputs still need confirmation before activation.

Everything below the "Implemented" heading has tests. Everything below the "Not implemented" heading does not.

## Implemented

**Ledger and money core**
- `post_journal` is the only application financial posting gateway.
- `furaia_app` runtime role has no direct DML on `journals`, `journal_lines`, or `account_balances`.
- Balanced double-entry enforcement by currency and legal entity.
- Reversal via `original_journal_id` with one reversal per original.

**Transaction engine**
- Internal transfers with idempotency and fingerprint validation.
- Collections (inbound) with PT-03 and PT-04 postings.
- Payouts (outbound) with hold reserve, capture, release, PT-05, PT-06, PT-07.
- Typed domain exceptions mapped to HTTP status codes at the boundary.

**Rail**
- `RailAdapter` contract.
- Synthetic `FakeRailAdapter` with HMAC-SHA256 callbacks and a deterministic scenario store.
- Provider callback ingestion with signature verification over raw bytes.
- `UNKNOWN` on ambiguous provider outcomes. `UNKNOWN` blocks hold expiry.

**Outbox and audit**
- Transactional outbox, at-least-once delivery, inbox dedup, dead-letter after max attempts.
- Immutable audit hash chain. Audit events committed with the business transaction.

**Reconciliation**
- External observation ingestion with exact matching on provider reference, currency, amount, direction.
- Reconciliation exceptions for unmatched, duplicate, and amended observations.
- Daily reconciliation equation.
- Reconciliation runner keyed on `(provider, legal_entity_id, currency, statement_date, source_sha256)`.
- Idempotent replay of the same file.
- Amended-file detection opens an `AMENDED_FILE` exception instead of overwriting prior observations.
- Threshold decisions with alert delivery tracking.

**Identity, permissions, and approvals**
- Sandbox authentication tokens: hash-only storage, revocation, TTL bounds, disabled in production.
- Per-principal ownership enforcement inside command handlers and read queries.
- Staff credentials stored separately from sandbox tokens.
- Staff roles, grants scoped by tenant and legal entity, and separation-of-duties enforcement.
- Maker-checker with frozen payloads, hash verification, guarded version transitions, idempotent execution, and audit events.
- Manual KYC state transitions via maker-checker, with a frozen
  payload (customer state, lock version, evidence hash) and guarded
  execution.

**Privileged actions**
- Reconciliation exception resolution via maker-checker, guarded on exception version, state, severity, category, and evidence hash.
- PT-15 manual adjustment via maker-checker with approved templates and reason codes. No generic balancing template exists.

**Customer-facing**
- Customer creation under the authenticated sandbox principal.
- Synthetic KYC via a sandbox-namespaced route. Explicitly labeled synthetic.
- Account opening with a versioned product and legal-entity policy registry.
- Zero-balance projection created atomically with the account.
- One approved product per customer enforced by a unique index.

**HTTP hygiene**
- `X-Request-Id` on every response, validated when incoming.
- Rate limit headers (advisory; enforcement not yet implemented).
- Uniform error envelope via `ErrorResponder`.

**Tests and CI**
- Contract tests for all implemented R1 routes.
- Ownership tests for cross-principal and cross-tenant denial.
- CI runs `migrate:fresh --seed`, `furaia:apply-grants`, Pint, PHPStan at level 8, and the full test suite on every push.

## Not implemented

- Real KYC provider integration. The state machine exists; the provider does not.
- Real rail adapter. The `RailAdapter` interface exists; the certified provider implementation does not.
- Staff SSO. Synthetic credentials are clearly labeled.
- Rate-limit enforcement.
- Deployment controls: two-person production approval, monetary feature flags, workload identity, KMS binding in staging and production.
- DR and backup exercises against the RPO 5 min / RTO 2 h target.
- Operations console.
- Multi-currency, cross-border, rewards, credit, partner platform, AI authorization.

## Requirements

- PHP 8.2+ with `pdo_pgsql`, `pgsql`, `bcmath`
- Composer 2
- PostgreSQL 17
- Node 18+ only if you build a frontend

## Local setup

Create the database and roles once:

    psql -U postgres -h 127.0.0.1 -d postgres
    CREATE USER furaia_migrator WITH PASSWORD 'change_me_migrator' CREATEDB;
    CREATE USER furaia_app WITH PASSWORD 'change_me_app';
    CREATE DATABASE furaia_dev OWNER furaia_migrator;
    \c furaia_dev
    CREATE EXTENSION IF NOT EXISTS pgcrypto;
    GRANT CONNECT ON DATABASE furaia_dev TO furaia_app;
    GRANT USAGE ON SCHEMA public TO furaia_app;
    \q

Configure `.env`:

    APP_NAME=Furaia
    APP_ENV=local
    APP_DEBUG=true
    APP_TIMEZONE=UTC
    APP_URL=http://localhost:8000

    DB_CONNECTION=pgsql
    DB_HOST=127.0.0.1
    DB_PORT=5432
    DB_DATABASE=furaia_dev
    DB_USERNAME=furaia_migrator
    DB_PASSWORD=change_me_migrator

    DB_APP_USERNAME=furaia_app
    DB_APP_PASSWORD=change_me_app

    CACHE_STORE=database
    SESSION_DRIVER=database
    QUEUE_CONNECTION=database

    SANDBOX_AUTH_ENABLED=true
    SANDBOX_AUTH_DEFAULT_TTL_HOURS=24
    SANDBOX_AUTH_MAX_TTL_HOURS=72

    STAFF_AUTH_ENABLED=true
    STAFF_AUTH_DEFAULT_TTL_HOURS=8
    STAFF_AUTH_MAX_TTL_HOURS=24

    RAIL_DRIVER=fake
    RAIL_FAKE_KEY_K1=fake-secret-k1
    RAIL_FAKE_KEY_K2=fake-secret-k2
    RAIL_HOLD_EXPIRY_MINUTES=30

    RECON_WARN_THRESHOLD_MINOR=10000
    RECON_BREACH_THRESHOLD_MINOR=100000

Install and bootstrap:

    composer install
    php artisan key:generate
    php artisan migrate:fresh --seed
    php artisan furaia:apply-grants

## Quality gates

    ./vendor/bin/pint --test
    ./vendor/bin/phpstan analyse --memory-limit=1G
    php artisan test

## Commands

    php artisan furaia:apply-grants
    php artisan furaia:outbox-publish [--loop]
    php artisan furaia:expire-holds
    php artisan furaia:reconcile-daily [--date=YYYY-MM-DD] [--currency=KES]
    php artisan furaia:reconcile-run [--date=YYYY-MM-DD] [--currency=KES]
    php artisan furaia:expire-maker-checker-cases
    php artisan furaia:sandbox-issue-token --subject-kind=CUSTOMER --subject-id=<uuid> --tenant-id=<uuid> --label=dev
    php artisan furaia:sandbox-revoke-token --token=<plaintext>
    php artisan furaia:staff-issue-credential --staff=<uuid> --label=dev
    php artisan furaia:staff-revoke-credential --token=<plaintext>
    php artisan furaia:staff-grant-role --staff=<uuid> --role=<code> --tenant=<uuid> --legal-entity=<uuid>

## Configuration invariants

- **App timezone is UTC.** Do not change `APP_TIMEZONE`.
- **Database connections must carry `'timezone' => 'UTC'`.** Removing that key causes timestamptz columns to store values in the server's local timezone and breaks every timestamp comparison.
- **Sandbox auth and staff auth are disabled in production.** Both middleware reject requests when `app()->environment() === 'production'`.
- **Synthetic credentials are labeled.** Sandbox verification responses include `"synthetic": true`. Staff credentials include a `synthetic` column that is always true in this build.

## Security model

- Customer routes use `sandbox.auth`. Provider callbacks use HMAC only. Staff routes use `staff.auth`. The three do not substitute for each other.
- Sandbox tokens cannot authenticate staff routes. Staff credentials cannot authenticate customer routes.
- Ownership is enforced in command handlers and read queries, not just at the controller.
- Every privileged action produces an audit event.
- No AI output can post a journal, change a limit, or approve KYC.
- Money writes fail closed if the ledger, idempotency, or policy layer is unavailable.

## Running the synthetic rail end-to-end

1. Submit a payout: `POST /api/v1/payouts`. Returns `202` with an operation id.
2. Dispatch the outbox: `php artisan furaia:outbox-publish`. The `FakeRailAdapter` submits the instruction and moves it to `SUBMITTED`.
3. Send a signed callback to `POST /api/v1/webhooks/fake`. Signature is HMAC-SHA256 over `timestamp.body`.
4. Reconciliation: register a fake statement via `FakeStatementSource`, then `php artisan furaia:reconcile-run`.
5. Make a manual adjustment: propose a case, approve it with a distinct checker, execute.
6. Resolve a reconciliation exception: propose, approve, execute.

## Invariants enforced by tests

- Every posted journal balances by currency and legal entity.
- Runtime role cannot `UPDATE` or `DELETE` posted journals or journal lines.
- Runtime role cannot write `account_balances` directly.
- Concurrent same-key requests produce a single journal.
- Concurrent distinct-key debits against a depleted balance produce exactly one success.
- Provider `UNKNOWN` outcomes block hold expiry.
- Duplicate webhook event IDs are deduplicated.
- Conflicting callbacks open `EXCEPTION` and preserve both events.
- Outbox at-least-once with inbox dedup and dead-letter after max attempts.
- Every response carries `X-Request-Id`. Incoming request ids are validated.
- Every route has a contract test.
- Cross-principal and cross-tenant access is denied.
- Proposer cannot approve their own maker-checker case.
- Prior actors cannot approve the same case.
- A case that is expired, rejected, or cancelled cannot execute.
- A case with a modified payload cannot execute.
- Repeated execution with the same idempotency key does not post twice.
- A failed ingestion of a statement does not affect prior completed runs.

## Documentation

- `docs/adr/` — architecture decision records.
- `docs/runbooks/` — operational runbooks.

## Non-negotiables

- No direct edit of customer balances.
- Every monetary movement is a balanced journal.
- Every external result is authenticated, deduplicated, and reconciled.
- An ambiguous rail timeout is `UNKNOWN`.
- Money writes fail closed if the ledger, idempotency, or policy layer is unavailable.
- No new currency or corridor is activated by configuration alone.

## Governance alarm preparation (C3.2)

Batch 02 provides canonical unavailable-decision logging, prepared CloudWatch
metric filters/alarms targeting a configurable existing SNS topic, and a real
AWS SDK SNS transport for explicitly authorized staging delivery verification.
Local and CI tests use only fakes. Nothing is deployed or sent by installation.

The default governance:sns-probe command makes no AWS calls. Sending requires
staging, the explicit probe enable switch and --send; the command checks the
expected email subscription is confirmed before publishing. The transport
uses ECS workload credentials and reports SNS acceptance, not guaranteed
inbox delivery. See ADR-010 and docs/runbooks/governance-alerts.md for complete
configuration, permissions, limitations and the pending staging evidence.

## Laravel 12 upgrade batch

Batch 03 is locally verified; CI verification passed. The reviewed
Composer lock resolves Laravel 12.69.3, Collision 8.9.5 and PHPUnit 11.5.56.
Composer resolves for PHP 8.2.26; actual installed platform checks passed.
The full suite passed with 287 tests, 912 assertions and zero skips, including
real Redis integration. Pint, PHPStan and composer audit --locked passed.
The AWS SDK remains pinned to 3.372.0. Commit composer.json and composer.lock
together. CI audit is blocking. See ADR-011. Staging and live-money readiness
remain separate.

## Private staging preparation

C4.1 supplies offline-validated CloudFormation and container definitions for a
dedicated af-south-1 staging account. No resources are deployed; application
counts default zero. Local Docker/PHP checks and C4.1 CI passed. Staging verification remains pending. See
[staging foundation runbook](docs/runbooks/staging-foundation.md) and ADR-012
for inputs, provisioning order, costs, IAM-authenticated reviewer access and
the locked-runtime-role defects that must be resolved before task activation.

### CI triggers

CI runs on every branch push and pull requests targeting `main`; it can also
be started using Actions → CI → Run workflow. A local commit must be pushed
to trigger GitHub Actions. Both application and staging-infrastructure jobs
are required. Real Redis integration remains mandatory. Push and PR events
may produce two runs for the same commit; both triggers are intentional.

### Runtime-role onboarding repair

Commit d24a3f1 passed local and CI verification. Account opening uses
`initialize_customer_account_balance(uuid, uuid, uuid)` to create only zero
balances without direct runtime projection writes. Synthetic verification uses
column-scoped customer grants and token resolution uses read-only access.
After migrating as the schema owner, apply `php artisan furaia:apply-grants`.
Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Onboarding` first.
The PostgreSQL test connection must be able to SET ROLE to the existing
`furaia_app` role; the new tests fail rather than skip if this is unavailable.
Fixture setup remains privileged, while tested requests use `furaia_app`.
Every test first proves it can switch roles; a missing switch permission is
a setup failure. A local administrator can grant the runtime role to the
confirmed test schema-owner login for this harness, never the reverse.
Do not add that test membership to runtime grants or staging bootstrap.
See ADR-013. This does not resolve hold, governed KYC or recovery blockers;
ECS desired counts must remain zero until the remaining acceptance evidence.

### Runtime-role holds

ADR-014 introduces controlled reserve/resolve database functions. Runtime holds
and balance projections remain read-only; execute privileges permit the validated
reservation transitions. Accepted payout dispatch captures before posting inside
one transaction. Expiry checks UNKNOWN/SUBMITTING/SUBMITTED and locks instructions
before holds; a trigger prevents attaching or submitting a resolved hold.

Local PostgreSQL acceptance passed (317 tests / 1,309 assertions, no skips),
and CI passed, confirmed on 2026-10-01. Staging verification remains pending. Run
`php vendor/bin/phpunit --fail-on-skipped tests/Feature/Rail` first. New locking
tests require both the schema-owner test connection and `pgsql_app` credentials
for the same disposable test database. They have bounded lock/statement timeouts
and no platform skips. Real Redis tests remain mandatory in CI. No AWS resources,
notifications, production credentials or real-money features are activated.


### Runtime-role internal transfers

ADR-015 links internal transfers during the draft journal INSERT, before
post_journal, preserving the runtime prohibition on journal UPDATE. The optional
JournalDraft operationId defaults to null for existing callers. No migration or
new database privilege is required. Run
`php vendor/bin/phpunit --fail-on-skipped tests/Feature/Transactions` first.
New tests require the same disposable PostgreSQL database and successful
SET ROLE furaia_app setup as the onboarding/hold tests. Local acceptance passed
(325 tests / 1,400 assertions, no skips) and CI passed, confirmed 2026-10-01.
Staging workloads remain disabled.


### Runtime-role governed KYC

ADR-016 adds column UPDATE on kyc_lock_version and kyc_evidence_sha256 only.
After migrations, reapply the complete grants as the schema owner using
`php artisan furaia:apply-grants`. Identity/scope UPDATE and customer DELETE
remain denied. Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Identity tests/Feature/Staff`
first, using the same disposable test database and working SET ROLE harness.
Local acceptance passed (340 tests / 1,587 assertions, no skips) and CI passed,
confirmed 2026-10-01. This repair preserves existing proposal,
approval and frozen-field checks; execution-time staff reauthorization is still
missing and remains separate work before staff endpoint activation. No staging
resources, staff credentials or real KYC integration are enabled.


### Maker-checker execution authorization

ADR-017 rechecks current staff status, scoped permissions and proposer separation
before new execution, retry or terminal replay. KYC and adjustments require the
existing APPROVE permission; reconciliation resolutions require RESOLVE.
The checker may execute, and the proposer cannot. Unsupported case/resource
pairs fail closed. No new roles, permissions or migration. Authorization denial
throws before execution changes and leaves the key reusable. Authorized terminal
replay still succeeds while money writes are disabled.

Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff` first; the new
cases require real PostgreSQL and working SET ROLE furaia_app. Local acceptance
passed (357 tests / 1,818 assertions, no skips); CI passed, confirmed 2026-10-01.
PT-15 still has a direct journal reference UPDATE
runtime defect, recorded separately. Staging workloads remain disabled.


### Runtime-role PT-15

ADR-018 inserts maker-checker references with the journal draft and removes
ExecuteAdjustment's direct posted-journal UPDATE. JournalDraft reference fields
default null for other callers; Journal allows these existing columns during
creation. No migration or grant change. Run
`php vendor/bin/phpunit --fail-on-skipped tests/Feature/Adjustments` first.
The new tests use real PostgreSQL and the existing SET ROLE harness. Local
acceptance passed (368 tests / 1,985 assertions, no skips); CI passed, confirmed
2026-10-01. Staging workloads remain disabled. Proposal-time
adjustment authorization remains separate work before exposing staff endpoints.


### Maker-checker proposal authorization

ADR-019 adds current staff PROPOSE authorization to the shared proposal service
before creating a case. It uses the requested resource ID, tenant and legal
entity, with existing role permissions. No migration or new grants. Run
`php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff` first.
Local acceptance passed (380 tests / 2,122 assertions, no skips) and CI passed,
confirmed 2026-10-01. Reconciliation resource-to-scope binding
is still missing: its exception model has no authoritative scope columns, so
supplied-scope authorization alone does not prove tenant isolation for exceptions.
Staff endpoints and staging activation remain pending.


### Reconciliation resolution scope

ADR-020 derives scope from the exception's linked operation and freezes it into
the proposed payload. Proposal rejects caller scope mismatch; resolution execution
and replay recheck exception/case/operation scope before claiming an execution.
Unlinked or inconsistent exceptions fail closed. No migration or new grants.
Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Reconciliation`
first. Local acceptance passed (392 tests / 2,277 assertions, no skips);
CI passed, confirmed 2026-10-01. Tests use real PostgreSQL SET ROLE.
Existing unbound approved payloads are rejected, not rewritten. Repropose eligible
OPEN exceptions with a reliable operation link and obtain fresh approval.
Orphan/amended-file exceptions require a separate trusted assignment workflow.
Staging workloads remain disabled.


### Governance single refresh

`php artisan governance:refresh-flag --once` attempts exactly one leased refresh
and exits 0 only after the guarded snapshot publication succeeds. A valid false
flag is a successful refresh. Busy/lost lease, unavailable data, upstream failure
or publication rejection exits 1 without waiting or retrying. Acquired leases
are released using their ownership token. Use the supervised command without
--once for normal operation; one-shot invocations do not keep an AppConfig
session across processes. Never schedule repeated one-shot calls as a substitute
for the supervisor or bypass upstream polling advice. Run
`php vendor/bin/phpunit --fail-on-skipped --filter 'GovernanceRefreshOnceTest|GovernanceRefresherRedisTest'`
first, then governance and full checks. Local acceptance passed (403 tests /
2,366 assertions, no skips); CI passed, confirmed 2026-10-01. Staging acceptance
remains pending. Reader freshness remains 90 seconds.


### Outbox lease recovery

ADR-022 introduces expiring ownership tokens and recovers expired or legacy
LEASED rows. Claiming uses PostgreSQL SKIP LOCKED; stale workers cannot acknowledge,
retry or dead-letter a replacement holder's event. OUTBOX_LEASE_SECONDS defaults
to 300; consumer calls must be bounded below that duration. Delivery remains
at least once and consumer deduplication is required. Stop old workers before
migrating and switching code; do not run mixed versions. The new columns remain
nullable so existing rows can be migrated and legacy leases recovered.
Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Outbox` first.
See docs/runbooks/outbox-lease-recovery.md for migration and acceptance order.
Local acceptance passed (418 tests / 2,531 assertions, no skips); CI passed,
confirmed 2026-10-01. Staging acceptance remains pending. Rail's committed inbox/SUBMITTING
crash window remains separate; this batch does not certify rail crash safety.


### Rail submission recovery

ADR-023 completes new rail inbox records atomically with the persisted submission
result and local financial effects. A SUBMITTING instruction can retry despite
an old committed inbox row only with a validated unchanged outbox command and
an adapter-declared idempotency guarantee still inside its retention window.
Unsupported or expired recovery fails closed, preserving uncertainty-protected
holds. Responses are fenced by instruction state/version and must match the
provider reference. Inbound collection direction is preserved. No new migration.
Run `php vendor/bin/phpunit --fail-on-skipped tests/Feature/Rail/RailSubmissionRecoveryTest.php`
first. Local acceptance passed (433 tests / 2,851 assertions, no skips); CI
passed, confirmed 2026-10-01. Staging process-kill evidence remains pending.
UNKNOWN/manual provider outcome resolution and callback finality are separate;
this does not authorize real rail activation or establish real-provider guarantees.


### Audit chain serialization preparation

ADR-024 serializes audit append with a PostgreSQL transaction advisory lock and
orders the head by explicit chain_position rather than wall-clock timestamp.
The migration validates legacy hash-link topology and adds positions without
rewriting existing hashes. Forks, duplicate roots/hashes and disconnected history
fail migration; investigate them rather than deleting or rehashing evidence.
Runtime audit grants remain SELECT/INSERT only. Stop old writers before switching
migration/code. Hash encoding remains unchanged; this does not add independent
historical content verification. Run
`php vendor/bin/phpunit --fail-on-skipped tests/Feature/Audit` first.
See docs/runbooks/audit-chain.md. Local/CI and staging acceptance remain pending.


## C4.2a staging staff identity preparation

A dedicated af-south-1 Cognito staff stack is prepared in
`infrastructure/cloudformation/staging-staff-identity.json`. It supplies managed
login v2, required MFA, verified passkeys, password/TOTP bootstrap, admin-only
creation/recovery, a code-only public client and rotating short-lived sessions.
No user, invitation, deployment or application authentication is enabled.
Account ID, prefix and exact private-reviewer HTTPS URLs are required deployment
inputs; `infrastructure/prepare_staff_identity_parameters.py` prepares them
offline without replacing an existing reviewed file.

See [ADR-025](docs/adr/ADR-025-staging-staff-identity-foundation.md) and the
[staff identity runbook](docs/runbooks/staging-staff-identity.md) for acceptance,
provisioning order, cost assumptions and the remaining C4.2b application work.
Run `python infrastructure/validate_staging.py` for all three templates and
contracts. The staff application gate remains disabled until strict token
verification, trusted JWKS delivery, subject mapping and private reviewer login
are implemented and verified. Resource existence and template lint do not prove
operational readiness. Two-person AppConfig controls and staging drills remain.


## C4.2b1 Cognito identity boundary preparation

Strict Cognito access-token verification and explicit issuer/subject-to-staff
binding services are prepared. They use actual RSA/JWT verification, a bounded
operator-controlled local key bundle, immutable subject history and read-only
runtime binding grants. Local status and existing scoped permissions remain
authoritative; email and Cognito groups cannot create grants.

Apply the new migration as migrator and reapply runtime grants before local
testing. Install the delivered lock file for firebase/php-jwt 7.2.1. See
[ADR-026](docs/adr/ADR-026-cognito-token-and-subject-boundary.md) and the
[verification runbook](docs/runbooks/staff-cognito-boundary.md) for tests and
trusted bundle format. These internal services do not change HTTP staff
authentication or activate staging. Actual Cognito revocation/session checks,
trusted key distribution and private reviewer login/middleware integration
remain required in C4.2b2. No real identity, AWS operation or deployment occurs.


### Prepared Cognito session validity (C4.2b2)

The prepared staff identity resolver combines real JWT verification and immutable
local binding with a fresh Cognito GetUser subject check. Disabled checking,
revocation, service errors and malformed/mismatched responses deny without cached
approval. Production transport is the AWS SDK; automated tests replace only the
service boundary. HTTP activation remains disabled. See
[ADR-027](docs/adr/ADR-027-cognito-session-validity.md) and the
[session acceptance runbook](docs/runbooks/staff-cognito-session.md).


### Prepared trusted Cognito key receiver (C4.2b3a)

`php artisan staff:refresh-cognito-keys` makes no AWS calls or file changes.
The explicit one-shot `--fetch` mode requires enabled staging and ECS workload
credentials, reads one owner-pinned S3 object and installs only a valid fresh
bundle without changing its publisher timestamp. HTTP activation stays disabled.
Publisher/bucket/IAM/volume/supervision preparation follows separately; this is
not operational key distribution. See [ADR-028](docs/adr/ADR-028-trusted-cognito-key-receiver.md)
and [acceptance instructions](docs/runbooks/staff-cognito-key-receiver.md).


### Prepared staff-key publisher (C4.2b3b1)

The new `infrastructure/cloudformation/staging-staff-key-publisher.json` defines
an account/region-guarded private encrypted versioned bucket and trusted HTTPS
publisher. Scheduling and the handler are disabled by default; no resources are
created by offline validation. Receiver ECS roles/mounts/supervision and the exact
S3 gateway allowance remain pending. See
[ADR-029](docs/adr/ADR-029-trusted-staff-key-publisher.md) and the
[publisher runbook](docs/runbooks/staff-key-publisher.md).


### Prepared staff-key receiver container (C4.2b3b2a)

The image now includes a guarded `staff-keys` supervisor and bundle-based health
check. The private directory is prepared for UID 1000 volume sharing; refresh
attempts are bounded and retained keys keep their original freshness timestamp.
Existing ECS tasks and disabled staff authentication are unchanged. Mandatory
isolated image checks precede the separate ECS/IAM/gateway wiring batch. See
[ADR-030](docs/adr/ADR-030-staff-key-receiver-container.md) and the
[container runbook](docs/runbooks/staff-key-receiver-container.md).


### Prepared conditional ECS staff-key sharing (C4.2b3b2b)

Workloads default `StaffKeysEnabled=false`; the foundation independently defaults
`StaffKeyReadsEnabled=false`. Opted-in definitions share a task-local bundle with
a writable receiver and read-only API, a HEALTHY startup dependency, and exact
object/context reader permissions at the shared API task-role boundary. Counts
stay zero and staff authentication remains disabled. Reviewed publisher outputs
can populate the offline workload helper without activation or file overwrite.
See [ADR-031](docs/adr/ADR-031-conditional-staff-key-task-sharing.md) and the
[deployment order and evidence runbook](docs/runbooks/staff-key-task-sharing.md).

### Prepared staging staff session broker

`infrastructure/cloudformation/staging-staff-session-broker.json` prepares a
separate disabled, bounded Cognito GetUser Lambda. Managed login is retained;
API private Invoke connectivity and its client are a separate required batch.
No public function URL, schedule, API invoker grant or staff HTTP activation is
added. See `docs/adr/ADR-032-staging-staff-session-broker.md` and
`docs/runbooks/staff-session-broker.md`. Run focused offline checks with
`python -m unittest discover -s infrastructure/tests -p test_staff_session_broker.py -v`;
`python infrastructure/validate_staging.py` includes the new template and tests.

### Prepared private staff session invocation

Optional `StaffSessionInvokeEnabled` foundation wiring creates a dedicated
private Lambda interface endpoint for the exact API task role and staff broker.
Optional `StaffSessionBrokerEnabled` workload wiring attaches only exact-function
Invoke permission pinned to the reviewed endpoint ID, and selects the real ECS
credential PHP transport. Both default false. Staff HTTP/session checking and
service counts stay disabled; key-sharing controls remain independent.
See `docs/adr/ADR-033-private-staff-session-invocation.md` and
`docs/runbooks/private-staff-session-invocation.md` for inputs, staged provisioning
order, cost units, the shared task-role boundary and pending real AWS evidence.
Run complete local acceptance with
`powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_session_wiring.ps1`.


### Prepared Cognito staff HTTP boundary

`STAFF_AUTH_DRIVER` defaults to `synthetic`; staff HTTP remains disabled.
Opt-in `cognito` requires guarded staging broker/session settings and uses the
verified signature, uncached session check and current explicit local binding.
It does not fall back to synthetic credentials or grant business permissions.
No business endpoints or workloads are activated. See
[staff HTTP runbook](docs/runbooks/staff-cognito-http.md) and ADR-034.
Run `infrastructure/tests/verify_staff_http.ps1` for complete local acceptance;
then push the manifest-only commit and require both CI jobs. Reviewer PKCE and
private HTTPS integration and real staging evidence remain outstanding.


### Prepared private reviewer HTTPS

The foundation now has a default-disabled exact-host HTTPS option for the
internal ALB and fixed SSM tunnel. Certificate/account/DNS/identity redirects
are reviewed deployment inputs; no resources or authentication are activated.
See [private HTTPS runbook](docs/runbooks/private-reviewer-https.md) and ADR-035.
Run `infrastructure/tests/verify_reviewer_https.ps1`, then commit/push only the
`Reviewer-HTTPS-FILES.txt` manifest and require both CI jobs. Browser PKCE and
actual staging TLS/IAM/SSO evidence remain separate.

### Private reviewer client preparation (C4.2b5c)

The default-disabled client at `/staff/reviewer` uses public-client S256 PKCE and
only a read-only local staff identity check. Real access/session/binding and signed
ID-token validation run on the private API; browser tokens stay in memory.
Node 24 protocol tests are mandatory in CI, with no npm dependencies. Apache access
logs now omit query strings and credential/referrer headers. The ECS inputs remain
empty/default-disabled and counts zero; no deployment or activation is included.
Run `infrastructure/tests/verify_reviewer_client.ps1` for complete Windows acceptance.
See [ADR-036](docs/adr/ADR-036-reviewer-pkce-client.md) and the
[reviewer client runbook](docs/runbooks/reviewer-client.md) for reviewed inputs,
canonical redirect compatibility and the still-pending real browser/AWS evidence.

### Reviewer browser acceptance (C4.2b5d)

Chromium now executes the shipped reviewer page, native fetch, CSP, storage and
login/refresh/logout lifecycle against automated test doubles. Test-only tooling
is isolated under tests/ReviewerBrowser; production assets stay dependency-free.
CI requires these checks and npm audit, with zero skips/retries and existing real
Redis/full-suite/image checks intact. The batch repairs fetch binding and retry/
restore handling; authentication and workloads stay disabled. Run
`infrastructure/tests/verify_reviewer_browser.ps1` for complete local acceptance.
See [ADR-037](docs/adr/ADR-037-reviewer-browser-acceptance.md) and the
[browser acceptance runbook](docs/runbooks/reviewer-browser-acceptance.md).
These browser doubles do not establish actual AWS/TLS/Cognito staging evidence.

### False-only AppConfig approval preparation (C4.3a)

A separate default-disabled template defines author/checker Identity Center role
separation and an SSM Automation approval path for initial false configurations.
Candidate bytes/version/hash and fresh service approval metadata are checked
before submission; true candidates deny. No resources, notifications, IAM
assignments, deployments or application activation occur during preparation.
Run `infrastructure/tests/verify_appconfig_approval.ps1` for full local acceptance.
See [ADR-038](docs/adr/ADR-038-false-only-appconfig-approval.md) and the
[approval runbook](docs/runbooks/appconfig-false-approval.md) for deployment inputs,
broader-permission limitations and still-required real AWS/two-person evidence.

### Offline staging preflight and evidence handoff

See docs/runbooks/staging-preflight.md. infrastructure/staging_preflight.py inventories
required inputs for all six templates or reviews explicit local parameter files.
It accepts only disabled definitions, reports missing inputs and binds source/input
digests without printing values. Exit 0 never authorizes deployment or verifies AWS
state; every operational evidence requirement stays pending. Run the complete local
acceptance with infrastructure/tests/verify_staging_preflight.ps1, then require both
CI jobs. No AWS resources, uploads or notifications are created by these checks.

### First AWS setup and budget approval

All actual account/access/domain/certificate/author-checker/budget inputs remain
not set up. See docs/runbooks/staging-setup-checklist.md for ordered owner actions
versus repository preparation, and staging-cost-estimate.md for the dated Cape Town
regional estimate. Nothing is deployed. Budget and each AWS setup/deployment action
require separate approval; complete local/CI checks are not operational evidence.

### Business Finance BF1 (sandbox; acceptance pending)

Business account-holder settings, contacts/archive and exact calculation preview
are separate from bank ledger posting. See docs/business-finance/implementation-plan.md,
bf1-local-guide.md and docs/openapi/business-finance-bf1.json. Existing customer
identity plus operator-provisioned ACTIVE business membership/current explicit
grants are required; there is no customer self-grant or automatic business creation.
Receiving accounts must be approved/current/owned in exact tenant/legal entity scope.
Use infrastructure/tests/verify_business_finance_bf1.ps1 for complete local no-skip
acceptance, then commit/push the BF1 manifest only and require both CI jobs.
AWS setup is deferred. BF2-BF8, public limiter/checkout, provider and actual staging
verification, unrelated staff HTTP APIs and live-money readiness remain pending.

### Private quotations (BF2a)

Business Finance now prepares private quotation drafts, issue-time immutable
snapshots, per-business numbering, versioned revisions and cancellation. Uses
current BF1 memberships plus documents.draft/documents.issue; no money movement
or public recipient routes. [API and local checks](docs/business-finance/bf2a-local-guide.md),
[OpenAPI](docs/openapi/business-finance-bf2a.json),
[decision and acceptance](docs/adr/ADR-040-private-quotation-revisions.md).
Run `infrastructure/tests/verify_business_finance_bf2a.ps1`, review its output,
push the batch and require both CI jobs. Public sharing/acceptance is BF2b;
accepted quotation conversion belongs with invoices in BF3. AWS stays deferred.

### Manual quotation recipient access (BF2b1)

Prepared local/testing-only recipient capability sharing, revocation/replacement,
minimal public view and exact-revision accept/reject. Disabled by default; no
production/staging activation. Tokens are returned once, hashed at rest, never
replayed or put in URLs. Public routes enforce real Redis limits; failure denies
access. See [manual flow and acceptance](docs/business-finance/bf2b1-local-guide.md),
[OpenAPI](docs/openapi/business-finance-bf2b1.json) and
[ADR-041](docs/adr/ADR-041-quotation-recipient-capabilities.md).
Run `infrastructure/tests/verify_business_finance_bf2b1.ps1` and require both CI
jobs. BF2b2 automated outbox delivery, BF3 invoices, public UI/provider/staging
verification remain pending. No monetary gateway, privilege or governance change.
