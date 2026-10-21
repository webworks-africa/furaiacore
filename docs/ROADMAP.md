# Furaia roadmap

This file tracks the operational R1 backlog and the C-series
deployment work. It is the entry point for anyone resuming work on
this repository. Update it whenever a batch is completed.

## Completed

### Synthetic money-processing core
- Ledger with `post_journal` as the only money-write gateway.
- L01–L05 invariants.
- Internal transfer, collection, payout with idempotency and typed
  errors.
- Holds with UNKNOWN-aware expiry.
- Fake rail adapter with HMAC callbacks.
- Outbox at-least-once with inbox dedup and dead-letter.
- Immutable audit hash chain.
- Reconciliation engine, exceptions, runner, daily equation.
- Sandbox identity with ownership enforcement.
- Staff permission model with roles, grants, separation-of-duties.
- Maker-checker with frozen payloads and guarded execution.
- Reconciliation exception resolution via maker-checker.
- PT-15 manual adjustment with approved templates.
- Customer onboarding, synthetic KYC, account opening with product
  policy registry.
- Manual KYC state transitions via maker-checker.
- HTTP hygiene: X-Request-Id, rate-limit headers (advisory), uniform
  error envelope.

### Deployment governance
- C1: MoneyWritesGate contract, local config source, gate tests.
  Committed.
- C2: money-writes gate wired into money commands. Every money
  command consults the gate as its first in-transaction step:
  internal transfer, payout, collection, PT-15 execute. FINAL
  idempotency claims replay without consulting the gate. A denied
  new request rolls back with no claim committed and no key
  consumed. A PT-15 execution blocked by the gate is recorded as
  `MakerCheckerExecutionState::BLOCKED`, retryable, with no journal,
  by way of a new `BLOCKED` state added to `maker_checker_executions`
  in migration `2026_09_28_000002_add_blocked_state_to_maker_checker_executions`.
  KYC transitions and reconciliation resolution remain available while
  money writes are disabled. Committed.
- C3: AWS AppConfig flag source for the money-writes gate. Adds
  `aws/aws-sdk-php` pinned at `3.372.0`. `AppConfigClient` contract in
  the domain layer; `SdkAppConfigDataApi` is the only class that
  references the SDK client; `AwsSdkAppConfigDataClient` depends on
  the `AwsAppConfigDataApi` interface. `AppConfigFlagSource` implements
  `FlagSource` with on-demand refresh and fail-closed behavior. See
  ADR-007. Committed.
- C3.1: supervised governance refresher and shared Redis snapshot.
  Adds `FlagSnapshotStore` and `RedisFlagSnapshotStore` (atomic
  publication guarded by a lease token, verified by Lua),
  `RedisBackedFlagSource` for API and worker processes, and
  `GovernanceRefresher` as a long-lived command. The refresher owns
  the AppConfig session token, renews the lease independently of the
  upstream call, and validates at startup that the lease TTL exceeds
  the maximum total refresh duration (computed from the configured
  per-request timeout, connect timeout, and SDK retry limit) plus a
  safety margin. `composer audit` runs non-blocking in CI. See
  ADR-009. Committed.

## Code complete, not operationally complete

C3.1 is **code complete** as of its commit. It is not
**operationally complete**. The distinction matters: code complete
means the tests pass; operationally complete means the deployment
behaves.

C3.1 becomes operationally complete only after C4 runs the refresher
and Redis in staging and exercises, in that environment:

- Refresher restart and standby takeover.
- Redis outage and recovery.
- AppConfig outage and recovery.
- The observed behavior of money writes during each of the above,
  confirming that they failed closed and then resumed.

Until then, the ROADMAP records C3.1 as code complete.

## Not started

### C3.2 — Alarm on repeated gate unavailability
Code complete; local acceptance and CI passed for Batch 02.
Operational completion remains pending staging evidence.
Uses CloudWatch log metrics and alarms with an existing configurable
standard SNS topic, and a real SDK transport with ECS workload credentials
for guarded staging delivery verification. Defaults: five unavailable
gate decisions per aligned 300-second period and one freshness-critical
event per 300-second period. Alarm actions and probe sends default off.
No resources created or sends performed. Operational completion requires
confirmed email subscription and observed real SDK and alarm delivery
in staging. See ADR-010 and docs/runbooks/governance-alerts.md.

### C4 — AWS deployment controls and staff identity
C4.1 prepared for a dedicated private staging account. New VPC/data subnets,
RDS, Redis, ECR, private service endpoints, internal ALB, fixed SSM reviewer
tunnel, separate workload/execution roles and provisioning tasks are defined.
Offline cfn-lint, nine security contract tests, local container checks,
Pint (327 files), PHPStan and the full suite (287 tests, 912 assertions,
no skips) passed. C4.1 CI passed, confirmed by the user on 2026-09-30.
CI now runs on every branch push and PR targeting main, with manual dispatch;
acceptance of this trigger change remains pending. No resources created. Desired counts remain zero until
locked-runtime-role workflow defects and staging prerequisites are verified.
See ADR-012 and docs/runbooks/staging-foundation.md. Account ID, exact supported
engine minors, AZs, access assignment and release image digest are deployment
inputs. Cognito, two-person AppConfig change controls and operational exercises
remain separate C4 work.

Scope (each sub-item is its own batch and its own ADR):
- ECS Fargate task definitions for API and workers with
  least-privilege task roles.
- RDS PostgreSQL in af-south-1.
- Secrets Manager bindings.
- KMS envelope encryption for sensitive columns and provider
  secrets.
- Amazon Cognito staff user pool (OIDC, passkeys with user
  verification). Replace `StaffAuthMiddleware` to resolve a
  `StaffPrincipal` from Cognito. Map Cognito subject to the existing
  staff permission model. Token groups alone must never authorize
  money actions.
- Two-person approval for AppConfig changes: IAM separation between
  config authors and config deployers, or AWS Change Manager in
  front.
- Run the C3.1 refresher as a supervised process, with Redis
  reachable from API and worker tasks, and exercise the C3.1
  operational completion conditions listed above.

### Laravel 12 upgrade
Batch 03 dependency resolution, lock review, local acceptance and audit
passed; CI verification passed. Resolved Laravel 12.69.3, Collision
8.9.5 and PHPUnit 11.5.56. Full suite: 287 tests, 912 assertions, no
skips; Pint, PHPStan and platform checks passed. Scheduled before operational deployment. Targets Laravel
`^12.69.3`, Collision `^8.9.5` and PHPUnit `^11.5.50`, with the existing
PHP 8.2 baseline. Carbon 3 is already installed; Larastan and Ignition
already permit Laravel 12. The old Collision 8.5 lock is incompatible
and must be updated with the framework and PHPUnit.

Composer generated the reviewed upgrade lock. Commit composer.json and
composer.lock together. CI audit now blocks known vulnerable locks;
Redis integration remains mandatory. Model-generated UUIDs follow
Laravel 12's UUIDv7 behavior; existing IDs are not rewritten.
See ADR-011. ADR-008 records historical Laravel 11 advisory acceptance;
this batch does not claim that acceptance resolves the new lock's audit.

### Cleanup: remove the vestigial User model
Not started. `App\Models\User`, the `users` table, the `UserFactory`,
and the `config/auth.php` binding that points at them are inherited
from the Laravel skeleton and are not used. The repo's authentication
boundaries are `SandboxAuthMiddleware` and `StaffAuthMiddleware`,
neither of which uses Laravel's auth guard. Not urgent. Schedule when
there is a clear reason to, or when the Sanctum middleware
registration is reworked.

### Operational R1 hardening
- Rate-limit enforcement behind the advisory headers.
- DR and backup exercises against RPO 5 min / RTO 2 h.
- Operations console, read-only first.

## External gates

Not engineering tasks. Blocked until decided:

- G01: issuer/sponsor structure.
- G02: e-money issuance, safeguarding, settlement ownership,
  accounting.
- Real KYC provider selection and contract.
- Real rail provider selection and contract certification.
- Live-money readiness evidence per Chapter 12 of the engineering
  specification.

## Baseline verification and batch 01 — 2026-09-30

User-reported Windows baseline: governance 106 tests / 291 assertions;
full suite 244 tests / 767 assertions; zero skips and exit code 0. Pint
passed 311 files; PHPStan passed within the existing exclusions. Tests used
real Redis through phpredis 6.3.0. This supersedes the bundled failed log for
the tested local checkout; a fresh CI result remains required.

Batch 01 strict Redis snapshot validation is accepted at commit 3eeff51.
User-reported local evidence: governance 122 tests / 367 assertions; full
suite 260 tests / 843 assertions, no skips and exit 0; Pint 312 files and
PHPStan passed. The user confirmed green CI for that commit. No staging
or operational completion is claimed. C3.2 and C4 remain outstanding.

Inspection also identified separate repair work: runtime-role compatibility
and execution, terminated outbox lease recovery and rail submission recovery,
and concurrent audit-chain serialization. Address these in distinct related
batches before operational deployment. The framework audit now reports four
entries; ADR-008 requires fresh triage including the debug-page XSS entry.


## Batch 02 — C3.2 acceptance pending

CloudWatch aggregation is independent of Redis. JSON log shipping, existing
SNS topic/subscription and IAM/KMS configuration depend on staging/C4.
Local automated tests use only fakes or an SDK mock handler and do not
validate AWS filter matching or actual delivery. The SNS probe is disabled
by default; operational status remains pending even after code checks pass.


### Runtime-role onboarding repair — locally and CI verified

C4 activation prerequisite, first related repair batch: account opening now
initializes only a zero projection through a narrowly scoped SECURITY DEFINER
function. Direct balance INSERT/UPDATE/DELETE remain denied. Customer row
locking serializes per-owner opening; redundant account row locking is removed.
Synthetic verification gains only state/risk_tier/kyc_version column UPDATE;
authentication gains read-only sandbox token access. Governed KYC lock/evidence
updates, holds/reservations, journal linkage and recovery defects remain pending.
Ten new mandatory PostgreSQL runtime-role tests cover HTTP creation, verification,
account opening/replay, KYC and ownership denial, initialization safety, privilege
boundaries and rollback. Commit d24a3f1 passed local and CI checks, confirmed by
the user. Full suite: 297 tests, 1,022 assertions, no skips.
See ADR-013. C4.1 CI trigger closure passed, confirmed by the user.


### Runtime-role holds — locally and CI verified

ADR-014 groups controlled reservation/resolution functions, read-only runtime
holds, UNKNOWN-aware expiry and a rail submission guard. Direct projection
writes remain denied. Accepted dispatch captures its own reservation before
post_journal inside one transaction, allowing a full-balance payout and restoring
the reservation on posting failure. Twenty new mandatory runtime-role tests
include two bounded real PostgreSQL sessions for expiry/submission ordering.
Local acceptance passed: rail/holds 33 tests / 348 assertions; onboarding/posting
23 tests / 150 assertions; full suite 317 tests / 1,309 assertions, no skips.
Pint (332 files), PHPStan and dependency audit passed. The user confirmed green
CI on 2026-10-01. Staging verification remains pending.
Outbox lease/inbox crash recovery, governed KYC, journal linkage, staff identity,
AppConfig approvals and staging operational exercises remain outstanding.


### Runtime-role internal transfers — locally and CI verified

ADR-015 repairs journal linkage by including operation_id in the initial draft
INSERT instead of directly updating a posted journal. JournalDraft gains an
optional operationId defaulting to null; existing callers retain their behavior.
No migration or privilege expansion. Eight mandatory PostgreSQL runtime-role
tests cover linked posting, full-balance transfer, FINAL replay/conflict while
disabled, denied-key reuse, unavailable governance, insufficient-funds rollback,
ownership denial, outer rollback and direct journal UPDATE denial.
Local acceptance passed: transactions 16 tests / 163 assertions; ledger/rail
40 tests / 356 assertions; full suite 325 tests / 1,400 assertions, no skips.
Pint (333 files), PHPStan and dependency audit passed. The user confirmed green
CI on 2026-10-01. Staging verification remains pending. Governed KYC, recovery,
audit serialization and remaining C4 controls still block operational activation.


### Runtime-role governed KYC — locally and CI verified

ADR-016 adds only column UPDATE on customers.kyc_lock_version and
customers.kyc_evidence_sha256, retaining the existing state/risk/version grants.
No migration or application behavior change. Fifteen mandatory PostgreSQL tests
exercise proposal, approval and execution as furaia_app, including frozen-field
checks, replay, disabled money writes, rollback and denied identity/scope changes.
Local acceptance passed: Identity/Staff/onboarding 80 tests / 466 assertions;
full suite 340 tests / 1,587 assertions, no skips; Pint (334 files), PHPStan,
audit and diff checks passed. The user confirmed green CI on 2026-10-01.
Staging verification remains pending.

Inspection also found MakerCheckerExecutor does not reauthorize the executing
StaffPrincipal: it validates approved case/payload but does not check the current
staff grant/status/scope. No KYC HTTP execute endpoint was found. Execution-time
authorization remains a separate repair before staff endpoints or activation;
this batch does not claim to enforce that boundary. Recovery, audit serialization,
Cognito, AppConfig controls and staging operational evidence remain pending.


### Maker-checker execution authorization — locally and CI verified

ADR-017 adds current staff authorization before effects, retries and terminal
replay. Reuses scoped APPROVE for KYC/adjustments and RESOLVE for reconciliation;
no new permissions. The proposer cannot execute; the checker may. Unknown case
kind/resource pairs fail closed. Seventeen mandatory runtime-role test cases
cover supported cases and permission/status/scope changes, denied-key reuse,
separation and unchanged BLOCKED/terminal records after denial. Existing real
adjustment replay also checks disabled money writes. Run focused staff tests,
KYC/adjustment/reconciliation/governance regressions and complete batch checks.
Local acceptance passed: staff 39 tests / 275 assertions; regressions
214 tests / 802 assertions; full suite 357 tests / 1,818 assertions, no skips.
Pint (335 files), PHPStan, audit and diff checks passed. The user confirmed green
CI on 2026-10-01. External staff identity and staging remain pending.

Inspection additionally found ExecuteAdjustment performs direct journals reference
UPDATE after posting, denied under furaia_app. Repair PT-15 reference insertion
and verify its full runtime workflow in a separate related batch before activation.
This batch does not resolve that defect or revocation races after an authorization
read. Recovery, audit serialization, Cognito/AppConfig and staging exercises remain.


### Runtime-role PT-15 references — locally and CI verified

ADR-018 adds optional JournalDraft reference fields, their Journal fillable
entries and initial INSERT values; ExecuteAdjustment supplies its maker-checker
reference instead of directly updating the posted journal. No migration or
grant change. Eleven mandatory real PostgreSQL runtime tests cover actual
proposal/approval/execution, linked balanced posting, disabled FINAL replay,
blocked same-key retry/recovery, guards, overflow rollback, outer rollback and
reference UPDATE denial. Local acceptance passed: adjustments 18 tests / 185
assertions; regressions 209 tests / 878 assertions; full suite 368 tests / 1,985
assertions, no skips. Pint (336 files), PHPStan, audit and diff checks passed.
The user confirmed green CI on 2026-10-01. Staging verification remains pending.

Inspection also found ProposeAdjustment delegates to generic MakerCheckerService
proposal without checking current staff permission/status/scope. KYC proposal
performs its own authorization, but the generic proposal service does not.
Execution-time authorization is verified; proposal authorization requires a
separate related repair before staff endpoint activation. Recovery, audit-chain
serialization, refresher --once, Cognito/AppConfig and staging evidence remain.


### Maker-checker proposal authorization — locally and CI verified

ADR-019 authorizes current PROPOSE rights in MakerCheckerService before payload
freezing and case INSERT, inside one transaction. This covers adjustment,
reconciliation, KYC delegation and direct generic callers without new roles,
permissions or migration. Twelve new mandatory runtime-role test cases cover
supported proposal resources and status/grant/scope/resource/permission denial,
including the real adjustment wrapper. The executor fixture now has actual
proposal rights; existing assertions remain intact. Run staff and all wrapper
regressions, then Pint/PHPStan/full suite/audit and both CI jobs. Local acceptance
passed: staff 51 tests / 412 assertions; regressions 225 / 969; full suite
380 tests / 2,122 assertions, no skips. Pint (337 files), PHPStan, audit and
diff checks passed. The user confirmed green CI on 2026-10-01.

Reconciliation exceptions lack authoritative tenant/legal-entity columns. The
new check authorizes the supplied scope, not an independent binding of that
scope to the exception. Resolve authoritative resource scope before exposing
staff resolution endpoints; do not claim cross-tenant exception isolation from
this repair. Existing role mutation capabilities remain trusted application
capabilities. Recovery, audit serialization, refresher --once, staff identity,
AppConfig controls and staging evidence remain outstanding.


### Reconciliation resolution scope binding — locally and CI verified

ADR-020 derives resolution scope from the linked stored operation, freezes its
ID/tenant/legal entity and validates it before proposal, execution and terminal
replay. Caller scope must agree; generic approved cases cannot bypass the actual
resolution wrapper. Null/missing operation, inconsistent instruction links and
conflicting duplicate-observation operation matches fail closed. No migration,
new scope assignment or privilege change. Twelve new real runtime-role tests
cover these guards, success/replay and rollback. Existing resolution fixtures
now have operation links; all previous assertions remain.

Older approved payloads without frozen scope fail closed; do not rewrite their
hash/payload. Repropose eligible operation-linked OPEN exceptions and obtain new
approval. Orphan observations and amended files stay open pending a separate
trusted scope-assignment workflow. Generic callbacks/direct database writes
remain trusted internal capabilities; this is not SQL row-level isolation.
Run reconciliation first, staff/identity/adjustment/governance regressions, then
full checks and both CI jobs. Recovery, audit serialization, refresher --once,
Cognito/AppConfig controls and staging outage/SNS evidence remain pending.


Reconciliation scope acceptance passed on 2026-10-01: focused 30 tests / 227
assertions; regressions 258 / 1,309; full suite 392 / 2,277, no skips. Pint
(339 files), PHPStan, audit and diff checks passed; the user confirmed green CI.

### Governance single refresh — locally and CI verified

ADR-021 repairs governance:refresh-flag --once, whose stop callback previously
prevented lease acquisition and all refresh work while returning success.
One lease acquisition, renewal, refresh and guarded publication are attempted;
no lease wait, polling sleep, reacquisition or refresher retry. Exit 0 requires
publication (including a valid false flag); configuration, lease, upstream,
unavailable-data or publication failure returns 1. Release uses only the acquired
token in finally, preserving a takeover holder. The supervised loop remains
unchanged. Renewal documentation now describes the actual synchronous behavior.
Eight command cases and three real Redis integration cases are added; mandatory
CI Redis and --fail-on-skipped remain. Full local/CI acceptance is required.
The 90-second reader bound is unchanged. This does not complete staging drills,
SNS delivery, Cognito/AppConfig approval, outbox/rail recovery or audit serialization.


Governance single-refresh acceptance passed on 2026-10-01: focused 15 tests /
96 assertions; governance 158 / 521; full suite 403 / 2,366, no skips. Pint
(340 files), PHPStan, audit and diff checks passed; the user confirmed green CI.

### Outbox lease recovery — locally and CI verified

ADR-022 adds nullable ownership/expiry columns and a recovery index. The worker
claims due PENDING and expired/legacy LEASED rows using FOR UPDATE SKIP LOCKED,
sets a fresh token and bounded holding period, and increments attempts on each
claim. Completion, retry and dead-letter updates require the same live token.
Renew before dispatching each batch row; never revive expired ownership. Exhausted
eligible rows dead-letter without another dispatch. Configurable lease duration
(default 300 seconds), runtime-role recovery/fencing tests and two real-session
locking tests are grouped with migration and operational instructions.
Stop old workers for the migration/code switch; mixed old/new versions are unsafe.
Run outbox first, then rail/transactions, governance and all required checks.
Local and CI acceptance are pending. Process-kill staging drills remain pending.
This repairs outbox row delivery recovery, not the separate committed rail inbox /
SUBMITTING crash window or audit serialization. Keep staging services disabled.


Outbox acceptance passed on 2026-10-01: full suite 418 tests / 2,531 assertions,
no skips; governance 158 / 521; Pint (344 files), PHPStan, audit and diff checks.
The user confirmed green CI. Staging process-kill verification remains pending.

### Rail submission recovery — locally and CI verified

ADR-023 moves new rail inbox completion into the same transaction as result,
hold and dispatch posting. SUBMITTING retries are no longer suppressed by a
legacy committed inbox row. Retry only an adapter-declared idempotent submit
within a conservatively measured retention window, allowing its timeout margin,
with the same reference and recorded outbox command. Command/provider/result
mismatch or unsupported/expired retention fails closed. State/version fencing
rejects late results. Collection submissions preserve IN direction.
No migration or grants change. Fifteen runtime-role PostgreSQL tests cover actual
outbox retry, legacy recovery, uncertainty/holds, failures and safe completion.
Run focused recovery, rail/outbox/transaction/governance regressions and all checks.
Local and CI acceptance remain pending. UNKNOWN is not automatically resubmitted;
no inquiry-to-settlement engine is added. Adapter guarantees require independent
provider evidence before any real rail; callback ordering/finality, audit
serialization, Cognito/AppConfig controls and staging drills remain outstanding.


Rail recovery acceptance passed on 2026-10-01: focused 15 / 320; regressions
83 / 1,008; governance 158 / 521; full suite 433 / 2,851, no skips. Pint
(345 files), PHPStan, audit and diff checks passed; the user confirmed green CI.

### Audit chain serialization — locally and CI verified

ADR-024 adds a PostgreSQL transaction advisory lock around audit head read/hash/
INSERT, retained through the outer business transaction. A new positive, unique
chain_position orders appends independently of wall-clock/UUID timestamps.
Migration validates legacy topology under an exclusive table lock, deriving
positions from hash links without rehashing or choosing a branch. Invalid
legacy history fails closed. Unique hash/successor/genesis and predecessor FK
constraints add structural checks. Existing hash encoding and runtime SELECT/
INSERT-only audit grants remain unchanged. Fourteen mandatory PostgreSQL cases
cover append/rollback/permissions/constraints, three bounded real-session races
and four legacy migration cases. Stop old writers before migration/code switch.
Local and CI acceptance remain pending. Historical hash canonicalization/independent
verification, contention/deadlock staging evidence, callback finality, Cognito,
AppConfig approval and operational drills remain separate outstanding work.


Audit-chain acceptance passed on 2026-10-01: focused 14 tests / 146 assertions;
regressions 205 / 1,935; full suite 447 / 2,997, no skips. Pint (349 files),
PHPStan, audit and diff checks passed; the user confirmed green CI. Staging
contention/rollback evidence and independent historical hash verification remain.

### C4.2a staff identity foundation — locally and CI verified

ADR-025 prepares a separate guarded af-south-1 Cognito staff stack with Essentials,
required MFA, user-verification-required passkeys, password/TOTP bootstrap,
admin-only creation/recovery and protected retained identities. Managed login v2,
a public authorization-code client with short tokens/refresh rotation and an
API-entry scope are included. Account ID, prefix and exact private-client HTTPS
redirects are deployment inputs; offline generation rejects unsafe inputs and
refuses to overwrite reviewed files. CI lints the new template and runs identity
contracts while preserving existing private-network/role tests and real Redis.
No account, users, invitation, deployment or AWS permissions are created now.

Staff endpoints and workload activation stay disabled. This is identity resource
preparation, not complete staff SSO. C4.2b must implement strict access-token/JWKS
verification, trusted key distribution into isolated ECS, immutable Cognito-subject
binding to local staff permissions, disable/revocation/session handling, and a
PKCE/state/nonce reviewer client with approved private HTTPS access. Domain and
URL availability, actual MFA/enrollment/recovery, private access, CloudTrail and
end-to-end authorization need separately authorized staging evidence. AppConfig
two-person approval, callback finality and C3.1/C3.2 operational drills remain.


C4.2a acceptance passed on 2026-10-01: focused infrastructure 15 cases; all
infrastructure 24 cases; governance 158 / 521; full suite 447 / 2,997, no skips.
Pint (349 files), PHPStan, audit and diff checks passed. Both CI jobs green,
confirmed by the user. No Cognito resources or staff access have been activated.

### C4.2b1 Cognito signature and subject boundary — locally and CI verified

ADR-026 adds firebase/php-jwt 7.2.1, strict access-token signature/claim checks
and operator-controlled local public-key bundle reading. Exact issuer/client/
API-entry scope, RS256 and integer bounded times are required. Invalid, stale,
future, missing or unavailable keys fail closed, without request-driven fetching.
A migration creates immutable subject bindings with final revocation, retained
subject uniqueness and one active binding per issuer/local staff member. Runtime
has SELECT only. The registered resolver reads current binding and ACTIVE staff;
email/group claims cannot create identities or business permissions. Supervised
account replacement preserves the local staff actor and maker-checker identity.

Thirty real RSA unit cases and twelve mandatory PostgreSQL runtime/constraint
cases cover verification, rotation/freshness, explicit mapping, mutation denial
and existing local grant scopes. Run focused tests, staff/governance regressions,
Pint/PHPStan, full no-skip suite, infrastructure, audit and both CI jobs.
Local and CI acceptance remain pending. HTTP middleware/routes, workload roles,
activation flags and the 90-second governance bound are unchanged. C4.2b2 must
add actual revocation/session checks, supervised key distribution and private
PKCE reviewer login/HTTP integration before staff SSO can be activated. AppConfig
dual approval, callback finality and actual staging/SNS evidence remain pending.


C4.2b1 acceptance passed on 2026-10-01: verifier 30 / 108; identity mapping
12 / 137; full suite 489 / 3,242, no skips; Pint (358 files), PHPStan and
diff checks passed. The user confirmed both CI jobs green. The test-only bundled
OpenSSL configuration also verified real RSA generation/export on Windows.
HTTP activation and staging evidence remain pending.

### C4.2b2 Cognito session validity — locally and CI verified

ADR-027 adds a bearer-authorized SDK GetUser transport with a fixed regional
endpoint, no IAM credential discovery, zero retries and bounded HTTP timeouts.
The prepared resolver requires a fresh positive subject match on every call;
Cognito revocation, unavailable/throttled service, malformed response or token
expiry deny access without cached approval. Signature/issuer/client/scopes remain
required before an AWS call. Local ACTIVE status, immutable binding and scoped
business permissions still apply. The session check defaults disabled and HTTP
staff authentication/workload activation remain unchanged.

The undeployed Cognito template adds the reserved self-service scope required
for GetUser and explicit sub read access. This scope can also authorize Cognito
self-service operations; it never grants Furaia business permissions. Its risk
and staging tests are documented. Key distribution, private PKCE/state/nonce
client, HTTP integration, private Cognito connectivity, authorized provisioning
and real revocation/disable/logout evidence remain separate work. C3.1/C3.2
operational completion, AppConfig dual approval and live-money gates remain pending.


C4.2b2 acceptance passed on 2026-10-01: full suite 511 tests / 3,322 assertions,
no skips; PHPStan, audit and diff checks passed; offline infrastructure lint,
24 contracts and CA hash passed after installing repository Python dependencies.
The user confirmed green CI. Actual AWS session/revocation evidence remains pending.

### C4.2b3a trusted key receiver — locally and CI verified

ADR-028 prepares an ECS-credential-only, af-south-1 S3 receiver pinned to the
configured bucket owner and fixed key. The bounded one-shot command requires an
explicit fetch option and enabled staging. It installs original publisher bytes
only after the existing verifier accepts all keys and timestamps, using a stable
nonblocking publication lock, exclusive temporary file, flush/sync and same-directory
replacement. Failed download/validation leaves the last bundle unchanged; it
still expires at its original timestamp. Default invocation makes no AWS calls
or file changes. Real RSA rotation and a bounded subprocess reader are tested.

This is the receiving application component, not complete key distribution.
C4.2b3b must define a new trusted publisher/bucket and workload sharing, IAM,
supervision and health wiring. No bucket, publisher, role, container mount or
schedule is assumed present. HTTP activation remains disabled; key freshness
stays at most 3,600 seconds and governance freshness stays 90 seconds. Private
Cognito session-check connectivity, PKCE/state/nonce reviewer access, actual
rotation/outage/recovery evidence and operational deployment remain pending.


C4.2b3a acceptance passed on 2026-10-01: full suite 526 / 3,409, no skips;
offline infrastructure 24 contracts, template lint and CA hash; audit/diff checks.
The user confirmed all checks and green CI. Receiver infrastructure remains pending.

### C4.2b3b1 trusted key publisher — locally and CI verified

ADR-029 defines a new dedicated versioned KMS-encrypted staff-key bucket and
single-concurrency Lambda publisher, guarded to the deployment-supplied staging
account and af-south-1. Public Cognito HTTPS fetching is fixed to the supplied
staff pool; no redirects, proxy, event-selected URLs or cached bundle fallback.
Bounded key validation precedes exact-object encrypted writes. Workload credentials,
least-privilege IAM, disabled schedule/handler defaults and missing-success alarm
preparation are included. No AWS resources, users or notifications are created now.

C4.2b3b2 must wire task-local receiver supervision, health, read-only API sharing,
exact S3/KMS reader rights and the gateway policy. Inspection confirms the existing
S3 endpoint policy permits only ECR layer downloads; routing alone does not permit
staff-key object reads. Private Cognito session-check connectivity and complete
HTTP/PKCE reviewer integration remain separate. Publisher/receiver staging evidence,
SNS confirmed delivery, C3.1/C3.2 operational acceptance and live-money gates remain.


C4.2b3b1 acceptance passed on 2026-10-01: offline template validation, 44
infrastructure contracts and CA hash; Staff 72 / 617, Governance 158 / 521;
full suite 526 / 3,409 without skips; Pint, PHPStan, audit and diff checks.
The user confirmed both CI jobs green. Actual AWS delivery remains pending.

### C4.2b3b2a receiver container — locally and CI verified

ADR-030 prepares a non-root supervised receiver command, a private task-local
volume directory and real key/timestamp health checks. Refresh attempts and
shutdown are bounded; failed fetches cannot restamp retained keys. Automated
Docker checks require actual image ownership, read-only sharing, failure retention,
stale rejection, timeout and TERM cleanup. Production retains the real S3 transport.
No workload template, IAM, gateway policy, service count or HTTP activation is changed.

The next related C4.2b3b2b batch must wire conditional API/receiver ECS sharing,
HEALTHY startup dependency, exact-object S3/KMS permissions at the shared task-role
boundary and the private S3 gateway allowance. Fargate volume initialization,
actual rotation/outage/recovery, private Cognito session connectivity, reviewer
PKCE/HTTP integration, C3.1/C3.2 operations and live-money readiness remain pending.


C4.2b3b2a acceptance passed on 2026-10-02: full suite 543 / 3,489 without
skips; 44 infrastructure contracts/lint/CA hash and audit passed. The image build
passed after a transient GitHub SSL download timeout was retried; both isolated
container checks passed, including UID/mount/freshness/timeout/termination. The
user confirmed both CI jobs green. Actual Fargate/AWS delivery remains pending.

### C4.2b3b2b conditional ECS key sharing — locally and CI verified

ADR-031 prepares an optional essential API-task receiver, task-local writable
receiver/read-only API mounts, HEALTHY startup dependency and exact S3/KMS reader
grant. API and receiver share one task role/ENI; no per-container IAM isolation is
claimed. A separately enabled gateway allowance pins the generated API role and
fixed object while preserving ECR downloads. Both controls default false, counts
remain zero and staff HTTP/session activation remains disabled. Other workload
roles, routes and the 90-second governance bound are unchanged.

The input helper accepts optional reviewed publisher outputs, validates account,
region, bucket/object/issuer/KMS ID and refuses reviewed-file overwrite. It always
prepares disabled zero-count inputs, regardless of activation-looking exports.
Offline branch/security/input checks and complete existing CI checks are required.
Actual IAM/endpoint authorization, Fargate startup/replacement, key rotation/outage/
expiry/recovery and resource headroom remain staging evidence. Private Cognito
session-check connectivity and reviewer PKCE/HTTP integration remain the next staff
identity work; AppConfig dual approval, C3.1/C3.2 operations and live-money gates
remain pending. No resources, users, notifications or deployment are authorized.


Initial C4.2b3b2b local acceptance failed on a Windows concurrent-reader
rename failure. A related correction adds bounded Windows-only rename retries,
validation before each attempt, terminal diagnostics and retry-policy tests.
The existing concurrent reader and production POSIX publication requirements are
unchanged. The subsequent complete local acceptance and CI result are recorded below.


C4.2b3b2b acceptance passed on 2026-10-02: full suite 548 / 3,516 without
skips; PHPStan, all 57 infrastructure contracts, both sharing lint branches,
CA hash, audit and both isolated container checks passed. Complete local script
reported success. The user confirmed green CI. This supersedes the earlier
Windows-failure acceptance status. Actual AWS/Fargate evidence remains pending.

### C4.2b4a bounded staging session broker — locally and CI verified

ADR-032 preserves managed login, as selected by the user on 2026-10-02. AWS's
PrivateLink guide currently has conflicting domain-enabled pool guidance; direct
private GetUser support is not assumed verified. A disabled non-VPC Lambda uses
fixed regional bearer-authorized Cognito GetUser with bounded calls, no retries
or cache, exact pool/client routing guards and verified subject-only responses.
Input, service and response failures deny without exposing tokens or attributes.
Its execution role has only own log writes; no invoker, URL, schedule, public API,
private endpoint or workload activation is added in this component batch.

Offline source/runtime/infrastructure tests and ordinary validation include the
new stack. Complete local/CI acceptance is pending. C4.2b4b must wire private
Lambda invocation and the production PHP client with exact API task-role/endpoint
rights. HTTP/PKCE integration, actual revocation/timeout/authorization evidence,
AppConfig dual approval, C3.1/C3.2 operations and live-money gates remain pending.
No deployment, resource creation, notification or external account change occurs.


Preparation-environment evidence for C4.2b4a: 20 focused broker tests and all
77 offline infrastructure contracts, template/branch lint and CA hash passed.
Focused PHP staff/key-command tests passed (85 / 348), Pint and PHPStan passed.
The full-suite attempt could not satisfy acceptance in this workspace: 325
database errors and 50 real-Redis skips (548 cases); Docker is unavailable.
Required local complete no-skip/image checks and both CI jobs remain pending.
Composer audit also could not refresh here: Packagist proxy timeout (exit 100).
The lock is unchanged; fresh local/CI audit remains required.


C4.2b4a complete acceptance passed on 2026-10-02: full suite 548 / 3,516
without skips, all 77 infrastructure contracts, template/branch lint/CA hash,
PHPStan, audit and both isolated image checks. The user confirmed green CI.
This supersedes preparation-workspace missing-service/audit limitations; real
AWS authorization, revocation, latency and complete staff HTTP remain pending.

### C4.2b4b private broker invocation — prepared; acceptance pending

ADR-033 adds optional API-only security-group connectivity to a new Lambda
interface endpoint, exact task-role/function endpoint policy and exact-function
Invoke IAM pinned to the reviewed endpoint ID. The real PHP transport uses only
ECS workload credentials, fixed af-south-1 TLS, synchronous requests, no retries,
proxy, redirect, log tail or cached authorization. Strict bounded response
validation rejects service errors, malformed/duplicate keys and subject mismatch.
Unknown/unsafe transports fail closed. Existing direct transport remains the
default; broker opt-in does not enable session/HTTP authentication or service counts.

Inputs are reviewed exports with account/region/function/endpoint guards and
refusal to overwrite; helpers still emit only disabled zero-count parameters.
Key sharing and invocation are independently tested/linted in all combinations.
API and receiver still share a task role/ENI; per-container isolation is not claimed.
Complete local/CI acceptance is pending. Actual endpoint/DNS/IAM/Fargate behavior,
revocation/throttle/timeout evidence and costs require authorized staging checks.
Private reviewer PKCE/HTTP integration, AppConfig dual approval, C3.1/C3.2
operational exercises and live-money gates remain. No AWS calls or deployment occur.


C4.2b4b preparation-environment checks passed: focused PHP 27 / 117; expanded
Staff/key/binding regressions 112 / 465; all 88 infrastructure contracts,
all eight key/session template combinations, CA hash, Pint and PHPStan.
The full-suite attempt cannot meet acceptance here: 575 cases, 325 database
errors and 50 real-Redis skips, exit 2. Docker is unavailable. Composer audit
could not refresh (Packagist proxy timeout, exit 100); lock/dependencies unchanged.
Complete Windows no-skip/image/audit checks and both CI jobs remain required.


C4.2b4b complete local acceptance passed: full suite 575 / 3,633 without
skips, PHPStan, all 88 infrastructure contracts/eight combinations, audit
and both isolated image checks. The user confirmed progression after the
commit/push and two-job CI checkpoint on 2026-10-06. Staging remains pending.

### C4.2b5a guarded Cognito HTTP boundary — prepared; acceptance pending

ADR-034 adds an explicit Cognito driver to staff.auth, default-disabled and
limited to staging with debug off and broker/session guards. Reuses the real
signature/session/local-binding resolver with no synthetic fallback, lazy
initialization and sanitized denial. No business routes or infrastructure
activation are added. Synthetic behavior is preserved; unknown modes deny.
PHPStan now covers the changed middleware. Guard and actual PostgreSQL runtime
HTTP tests include session failure/recovery, current binding/status and local
scoped permissions. Complete local/CI acceptance remains required.

Reviewer PKCE/state/nonce/private HTTPS/client token handling remains a separate
batch, followed by actual staging identity/network/revocation drills. AppConfig
dual approval, C3.1/C3.2 operations and external live-money gates remain pending.


C4.2b5a preparation checks: guard/staff unit tests 120 / 487 passed;
Pint and PHPStan passed with changed middleware included. All 88 offline
infrastructure contracts/template combinations and CA hash passed; fresh locked
Composer audit found no advisories. Complete suite attempt cannot meet acceptance
in this workspace (595 cases; PostgreSQL unavailable and 50 Redis skips).
Docker is unavailable here. All new runtime HTTP tests and real Redis integration
remain mandatory in local/CI acceptance; no skip is accepted as completion.


C4.2b5a complete local acceptance passed: focused HTTP 41 / 314; full suite
595 / 3,770 with no skips, PHPStan, all 88 infrastructure contracts, audit and
both isolated container checks. The initial Redis availability failure was
resolved locally; no test was skipped for acceptance. The user confirmed green
CI/progression on 2026-10-06. Real staging identity remains pending.

### C4.2b5b private reviewer HTTPS foundation — prepared; acceptance pending

ADR-035 adds optional internal ALB TLS, exact hostname routing/private DNS and
fixed 443 SSM reviewer access. HTTPS mode removes the original HTTP listener,
tunnel and relay port-80 rules; disabled mode preserves preparation behavior.
Certificate ARN derives from current account/region and reviewed certificate ID.
No certificate, public application DNS record, broader reviewer role, workload
activation or staff endpoint is created. Input helper checks the reviewed identity
redirects and emits only disabled parameters, refusing overwrite. Eleven offline
contracts and all independent template combinations are mandatory alongside the
existing no-skip/image/audit checks. Actual TLS/IAM/DNS/browser/tunnel evidence
requires authorized staging; reviewer PKCE/client handling remains next.
AppConfig dual approval, C3.1/C3.2 operations and live-money gates remain pending.


C4.2b5b preparation evidence: 11 focused HTTPS tests and all 99 offline
infrastructure contracts, 12 key/session/HTTPS template variants and CA hash
passed. Pint and PHPStan passed. Required full-suite attempt remains blocked
here by unavailable PostgreSQL/Redis: 595 cases, 329 database errors and 50
Redis skips. Docker is unavailable. Audit refresh reached a Packagist proxy
timeout; cached advisory data reported none but cannot satisfy fresh acceptance.
Complete Windows no-skip/image/audit checks and both CI jobs remain required.

C4.2b5b complete user local acceptance passed: focused HTTPS 11 tests,
HTTP 41 / 314, full suite 595 / 3,770 with no skips, Pint, PHPStan, all
99 infrastructure contracts/12 variants, fresh audit and both isolated image
checks. The user confirmed both CI jobs green/progression on 2026-10-06.
Actual certificate/tunnel/DNS/IAM/browser staging evidence remains pending.

### C4.2b5c private reviewer PKCE client — locally and CI verified

ADR-036 introduces a dependency-free backend-served client with S256/state/nonce,
in-memory tokens, bounded token/config calls, serialized rotating refresh, original
actor/subject/auth_time pinning, logout generation guards and a read-only actual
staff identity route. Signed ID correlation uses current trusted keys alongside
existing uncached access/session/local-binding checks; no ID/email/group permission
or auto-provisioning is introduced. Routes and API workload remain disabled. The
workload helper consumes reviewed identity outputs without activation. Redirects
must now be canonical exact /staff/callback and /staff/signed-out URLs; reprepare
incompatible reviewed input files without silently rewriting deployments.
Apache access logs exclude OAuth query codes; CI adds mandatory Node 24 protocol
tests on every branch push alongside existing real Redis/no-skip and image checks.
Complete user local acceptance and both CI jobs are required before advancing.

Actual browser/Cognito CORS, MFA, token/refresh/logout/revocation and private HTTPS
staging drills are pending; app activation is not part of this batch. AppConfig
dual approval, C3.1/C3.2 operations, enforced limiter/monitoring and live-money
readiness remain pending. Passing mocks/offline checks is not operational evidence.

C4.2b5c preparation evidence: 39 Node protocol tests, 116 focused PHP tests /
556 assertions (including real RSA ID verification and reviewer route guards),
Pint and PHPStan passed. All 106 offline infrastructure contracts, 12 template
variants and CA hash passed; fresh locked Composer audit reported no advisories.
The complete-suite attempt cannot satisfy acceptance in this workspace: 610 cases,
332 database errors (no PostgreSQL service; SQLite fallback has no driver) and
50 real Redis skips. Docker is unavailable. New runtime-role tests remain required,
with no skipped integrations accepted. Complete Windows checks and both CI jobs
are pending, followed by separately authorized real browser/AWS staging evidence.

C4.2b5c user local acceptance passed after the time-fixture repair: full suite
610 / 3,971 without skips, PHPStan, all 106 offline contracts/template variants,
audit and both image checks. The complete fail-fast verifier reached success.
The user authorized progression after the commit/push/two-job CI checkpoint on
2026-10-19; no commit hash was supplied here. Actual staging remains pending.

### C4.2b5d reviewer browser acceptance — locally and CI verified

ADR-037 adds a locked, test-only Chromium suite using actual controller page/asset
responses and fake Cognito/identity boundaries, with unexpected requests aborted.
Browser execution exposed the native fetch receiver defect; Node fetch had not
revealed it. The production fix invokes the transport standalone and also restores
retry after callback failure, contains storage cleanup errors, clears memory and
resets restored-page UI. No auth check, IAM/network resource, default flag or
workload count is enabled. CI requires browser installation, npm audit and executed
zero-skip browser tests alongside existing mandatory real Redis/no-skip/image checks.

Complete user local/CI acceptance remains required. Actual TLS/Cognito/MFA/CORS,
revocation and private staging drills are not established by intercepted browser
requests. AppConfig two-person deployment approval, C3.1/C3.2 operations, enforced
limiter/monitoring and live-money gates remain pending.

C4.2b5d preparation evidence: 18 real Chromium tests and 43 Node tests passed;
116 focused PHP tests / 556 assertions, Pint and PHPStan passed. All 106 offline
infrastructure tests, 12 template variants and CA hash passed. npm audit reported
zero vulnerabilities for the pinned browser tooling. The full PHP suite attempt
remains blocked here: 610 cases, 332 DB errors (no PostgreSQL test service and no
SQLite fallback driver) and 50 real-Redis skips. Docker is unavailable. Fresh
Composer audit could not complete because Packagist's proxy connection timed out;
that is not a successful audit. No dependencies were upgraded to bypass it.
Complete user local no-skip/image/audit acceptance and both CI jobs are required.

C4.2b5d complete user local acceptance passed after Redis recovery: 18 browser
tests, 43 Node tests, full PHP 610 / 3,971 with no skips, audits, all 106
infrastructure contracts/variants and both isolated image checks. The complete
verifier reached its final success message. The user confirmed all green at the
two-job CI checkpoint on 2026-10-19. Actual AWS staging remains pending.

### C4.3a false-only AppConfig author/checker foundation — prepared; acceptance pending

ADR-038 uses Systems Manager Automation plus separate Identity Center author/checker
roles. AWS Change Manager is closed to new customers; no new-account availability
is assumed. Default-disabled definitions bind exact numeric document/version,
execution metadata, checker role and original candidate SHA-256. One approval is
required in addition to the author; false-only bytes are revalidated before
submission. Interactive/nested/targeted/overridden execution and stale/missing
approval deny. There is no automatic deployment or notification, no IAM assignment
change and no application activation. Helper output is offline, disabled and
exclusive. Real credentials come only from the SSM execution role.

Only the defined roles are scoped here: actual distinct human assignments, broader
identity permissions/guardrails and account administrator exceptions need independent
review. Offline tests do not prove AWS IAM/SSM behavior. Complete local/CI acceptance
and separately authorized false-deployment/refresher evidence are required. C4
operational approval completion, future true flag changes, C3.1/C3.2 operational
drills, R1 hardening and live-money gates remain pending.

C4.3a preparation evidence: 22 focused approval tests and all 128 offline
infrastructure contracts, template variants and CA hash passed. Existing browser
18 and Node 43 tests passed; Pint, PHPStan and a fresh Composer audit passed.
The full PHP attempt remains blocked in this preparation environment: 610 cases,
332 database errors and 50 real-Redis skips; Docker is unavailable. These are not
successful full-suite/image checks. User local no-skip/image acceptance and both
CI jobs are required before code acceptance; no actual AWS behavior was verified.

C4.3a user local acceptance reached its final success message: PHP 610 tests /
3,971 assertions with no skips, 128 infrastructure contracts, Pint, PHPStan, audit
and container checks passed. Both CI jobs were confirmed green by the user.
Actual approval execution, distinct human assignments and AWS staging remain pending.

### Staging preflight and evidence handoff — prepared; acceptance pending

Offline disabled-input inventory/review now binds six source templates and resolved
inputs by SHA-256, lists missing inputs, rejects activation and malformed inputs,
and reports every operational evidence item pending. No AWS SDK calls, deployments,
permissions, workloads or notifications are introduced. A complete local report is
not authorization, remote validation, or live-money readiness. The consolidated
runbook documents dependency order and corrects the old instruction to fix runtime
code already accepted locally/CI; staging execution remains required.

Preflight preparation evidence: 12 focused tests and all 140 infrastructure
contracts passed. The first infrastructure invocation exited with a local library
error; a clean rerun passed all templates/variants and CA validation without any
validator change or skipped check. Pint, PHPStan and fresh Composer audit passed.
The full PHP attempt here remains blocked: 610 cases, 332 database errors and
50 real-Redis skips; Docker is unavailable. User local no-skip/container acceptance
and both CI jobs are still required for this batch. No AWS calls were made.

The preflight/evidence batch passed user local acceptance (PHP 610 / 3,971,
140 infrastructure contracts and complete verifier) and both CI jobs, confirmed
by the user. Staging remains unprovisioned.

### First AWS setup checklist and cost approval — prepared; review pending

User confirmed every real account/access/domain/certificate/author-checker/budget
input is not set up. Ordered owner-versus-repository checklist and current public
af-south-1 catalog excerpts now support budget review. Disabled foundation is
estimated US$320-380/month; active low-traffic staging US$450-600/month. Proposed
US$750/month pre-tax envelope is not approved or a spending cap. No accounts,
resources, identities, DNS records, certificates or notifications were created.
Next dependency is owner budget/organization/domain/identity decisions, followed
by separately authorized setup and actual staging proof. No operational/live-money
completion is claimed.

Setup/cost preparation validation: eight captured regional rate records, estimate
arithmetic and template quantity checks passed. All 140 infrastructure contracts,
template variants and CA hash passed; Pint and PHPStan passed. The full PHP attempt
remains blocked here (610 cases, 332 DB errors and 50 real-Redis skips); Docker is
unavailable. No application/infrastructure behavior or dependency files changed.
Complete local/CI acceptance remains separate from owner budget and setup approval.

## Business Finance and backend completion — AWS deferred (2026-10-20)

User requested business-account-holder contacts/quotations/invoices/payment links
alongside remaining backend completion. Actual AWS account, identity, domain,
certificate and budget setup remain not set up/deferred; no deployment or send is
authorized. Staff HTTP business APIs, production customer authentication, enforced
limiting, reconciliation scheduling, monitoring/recovery and dashboard workflow
mapping are still outstanding workstreams; AWS is not the only missing backend work.

### BF1 — foundation accepted locally and in CI (2026-10-20)

ADR-039 and docs/business-finance/implementation-plan.md inventory reusable contracts
and missing capabilities, data/state machines, authorization, exact arithmetic and
BF1-BF8 acceptance. BF1 adds operator-provisioned business/membership/account-approval
registry, settings, archive-only contacts and exact nonmonetary preview. Services
enforce current tenant/business/customer/grants and approved owner-account scope.
Lock-only functions preserve runtime boundary grants; ledger permissions unchanged.
Mutations use existing transactional idempotency/audit and optimistic versions.
Seven OpenAPI operations, offline official schema/route validation and actual HTTP
response contract checks are mandatory in CI; all-push/two-job and real Redis checks
remain. Two real PostgreSQL sessions exercise revocation and locked-claim behavior.

BF2 quotes/revisions/numbering/acceptance; BF3 immutable invoices/PDF/share and
idempotent quote conversion; BF4 enforced public limits/hash-only links/fake checkout;
BF5 confirmed-event allocation/partial/excess/receipts/reversals; BF6 credits/refunds
and privileged staff HTTP controls; BF7 reminders/currency-separated receivables/ops
visibility; BF8 full contracts/dashboard guide/concurrency-security acceptance.
Conversion implementation waits for BF3 instead of shipping a broken BF2 dependency.
Real provider/KYC/e-invoicing certification and staging/operational completion remain
separate, unverified milestones. No invoice, link, payment, receipt or report endpoint
is advertised as implemented in BF1.

BF1 preparation evidence (not local acceptance): exact calculator 23 tests / 27
assertions passed; Pint, PHPStan, official OpenAPI/component schemas and all seven
Laravel route mappings passed. All 140 existing infrastructure contracts/variants
and CA hash passed. Composer locked audit reported no advisories. Focused attempt
was 39 cases with 16 PostgreSQL-dependent errors; full mandatory attempt was 649
cases with 348 database errors and 50 real-Redis skips in this environment. Docker
is unavailable. PostgreSQL package installation was blocked by environment privilege
restrictions. No integration skip or SQLite substitute was introduced; runtime-role,
actual HTTP response and two-session concurrency tests must pass on the user's
existing PostgreSQL/Redis setup and both CI jobs before BF2. No invoices, provider
notifications, AWS resources or money effects were created.

BF1 first user focused run: 39 tests / 152 assertions, one failure in archive
response serialization. The reused Query Builder retained first()'s limit; Laravel's
PostgreSQL limited-update compiler changed its select to ctid, so the following
read lacked id. Isolate lock reads with cloned builders for both contacts/settings;
add complete edit/archive/version/replay regression without weakening the original
test. User rerun and full/CI acceptance remain pending; no migration/grant change.

BF1 rerun after contact fix was blocked before feature execution: standalone
PostgreSQL functions survive migrate:fresh's table reset. Change both BF1 functions
to CREATE OR REPLACE (same signature/return type, fixed search_path and PUBLIC
revocation retained), matching existing gateway migrations. Add an actual repeated
fresh-migration regression with no manual function cleanup. Both fixes require
user focused/full rerun; neither the migration-blocked run nor prior unit checks
constitute successful integration acceptance.

### BF1 acceptance and BF2a private quotations

2026-10-20: user confirmed BF1 complete local acceptance (41 focused tests/188
assertions; full651/4159; Pint, PHPStan, OpenAPI, browser,140 infrastructure tests,
container checks and dependency audit) and both CI jobs green after the two fixes.
BF1 is local/CI complete; no provider/staging/live-money claim.

BF2 is split to keep each related batch runnable and reviewable:
- BF2a: private drafts, atomic first-issue numbering, immutable issued revision
  snapshots, explicit draft revisions and terminal cancellation. Eight private
  operations; no notifications, recipient routes or monetary effects.
- BF2b: secure recipient viewing/sharing and exact-revision acceptance/rejection,
  hashed capabilities, enforced public limits (amend ADR-004), expiry/replacement/
  cancellation races and delivery workflow. Not implemented in BF2a.
- BF3 retains accepted-revision conversion with invoices and source uniqueness.

ADR-040 describes schema, privileges, calculations and acceptance. BF2a adds real
runtime-role and two-session bounded contention tests, migration-reset regression,
actual HTTP response validation and combined BF1/BF2a official OpenAPI/route checks.
Focused mandatory finance tests added to CI; all-branch push triggers and real
Redis remain mandatory. Prepared implementation awaits user local and both CI
results; execution evidence is recorded in the delivered batch notes. No provider,
AWS staging, public checkout, production customer identity or live-money readiness
is established by this batch. AWS deployment remains deferred.

BF2a author preparation executed Pint/PHPStan,23 calculator tests,15-operation
OpenAPI inventory,140 infrastructure tests,43 Node tests and Composer audit: pass.
PostgreSQL/Redis integration and full-suite acceptance blocked by unavailable local
services; Chromium/Docker checks also need the user environment. Exact attempted
results are in docs/business-finance/bf2a-verification.md. No integration green
claim is made. Await the complete verifier and both CI jobs before advancing.

BF2a user acceptance reached infrastructure variant lint but its parent process
expired at120 seconds. The child runs12 individual lint invocations, each already
bounded at120 seconds. Fix the parent budget to12*120+60 (1500 seconds), retain
all12 checks and each individual timeout, and print progress before each variant.
Two offline orchestration regressions verify total budget coverage and that a
child lint failure/timeout still aborts with failure. Full BF2a local acceptance
and both CI results remain pending; the timeout log alone is not a full pass.
The corrected validator was then executed successfully in preparation: all12
real lint variants,142 infrastructure tests and CA hash passed. Windows complete
BF2a acceptance and both CI jobs still await user evidence.

### BF2a accepted; BF2b1 manual recipient access prepared (2026-10-21)

User confirmed complete BF2a local acceptance665 tests/4278 assertions,
12 real lint variants/142 infrastructure tests, container/dependency checks and
both CI jobs green after the bounded variant-runner timeout fix. BF2a is local/CI
complete, not provider/staging/live-money ready.

BF2b split into related runnable batches:
- BF2b1: local/testing-only manual capability create/revoke/replace; minimal public
  JSON view and exact issued revision accept/reject; immutable decision history,
  current issuer/business/member authority and real fail-closed Redis enforcement.
  Disabled by default, blocked in staging/production. ADR-004 amended for these
  public routes; all other routes retain their existing advisory policy.
- BF2b2: actual notification delivery through existing outbox contracts, routing,
  delivery attempts/failures/retries/preferences/deduplication. No placeholder send
  or falsely delivered default-dispatcher event is included in BF2b1.

BF2b1 adds21 mandatory integration/security/concurrency cases, current-revision
optional decision in private quotation response (older FINAL bodies preserved),
19-operation combined OpenAPI inventory and a complete acceptance verifier.
See ADR-041 and bf2b1-local-guide.md. Preparation results are recorded separately
from user acceptance. BF3 accepted-source invoice conversion and BF4-BF8 remain
pending. No AWS resources/sends/deployment/customer identity/provider activation.

BF2b1 executed author checks: Pint/PHPStan,23 calculator tests,19-operation
OpenAPI validation,142 infrastructure tests,43 Node tests and Composer audit pass.
Full PHP/actual PostgreSQL/Redis HTTP/runtime/concurrency acceptance is blocked by
unavailable author services; Chromium/Docker also require the user's environment.
Exact attempted results are in bf2b1-verification.md. No integration pass is
claimed. Await complete user verifier output and both CI jobs before progressing.
