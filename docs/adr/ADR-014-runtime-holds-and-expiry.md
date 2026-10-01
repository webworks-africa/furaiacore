# ADR-014: Controlled hold transitions under the runtime role

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Baseline and scope

Onboarding repair d24a3f1 passed local and CI verification: full suite 297 tests,
1,022 assertions, no skips. Runtime cannot write account_balances. Existing hold
services attempted direct projection UPDATE, so reserve/capture/release/expiry
could not run as furaia_app. Existing hold rows were directly writable and did
not have a database boundary keeping their state and reserved projection aligned.

Inspection found two related defects. Accepted dispatch posted before consuming
its own hold: a full-balance debit could fail post_journal's reserved-money check.
Expiry allowed PENDING instructions to release their hold before the consumer
entered SUBMITTING. Without a submission guard, dispatch could then begin after
funds were made available. Both repairs belong with the controlled hold boundary.

## Database boundary

Add SECURITY DEFINER reserve_customer_hold and resolve_customer_hold functions,
owned by the schema owner, with fixed pg_catalog, pg_temp search paths and public-
qualified relations. PUBLIC execution is revoked. furaia_app receives explicit
execution only; direct holds INSERT/UPDATE/DELETE is revoked and SELECT retained.
Direct balance INSERT/UPDATE/DELETE stays denied. These functions never change
posted_minor. post_journal remains the sole posted-money mutation gateway.

Reservation validates a positive amount, operation kind/state/account/currency/
amount and account owner/tenant/legal entity/currency/spendability/state. It locks
operation, account and projection before checking available funds using numeric
arithmetic. Inserting the unique per-operation hold and incrementing reserved_minor
share one SQL statement/transaction. Duplicate or insufficient reservations cannot
increment the projection. Current synthetic payout fees remain zero; this is not a
new fee-reservation design.

Resolution locks the hold and projection, requires ACTIVE state and sufficient
reserved projection, decrements exactly the persisted hold amount, and changes
hold state/version/resolved_at atomically. Callers cannot pass an arbitrary amount.
Capture/release remain terminal and repeat attempts fail; expiry returns false for
missing/non-ACTIVE/not-due/blocked holds. Explicit release/capture still trust the
application's rail outcome decision as before; the unused reason parameter is kept
for interface compatibility. This batch does not establish independent provider
non-execution evidence or per-customer database isolation against a compromised
runtime process. Existing operations/rail-instruction writes remain trusted app
capabilities. A projection mismatch fails rather than silently repairing balances.

Expiry locks linked instructions in ID order, then the hold, rechecks due time
against the PostgreSQL clock, and rejects UNKNOWN, SUBMITTING and SUBMITTED.
The existing eligibility rule for other states is preserved. A SECURITY DEFINER
trigger locks and validates the ACTIVE hold on new attachment or entry into
SUBMITTING. It checks operation/currency/amount linkage. The instruction row is
locked before the hold on updates, matching expiry. If expiry wins, subsequent
submission fails before an external dispatch; if submission wins, expiry sees its
blocking state. A late instruction INSERT also waits for the hold and rejects an
expired hold. SUBMITTED after capture is valid and is not rejected by the guard.

## Application integration

PostgresBalanceGateway calls the functions inside transactions/savepoints. A
controlled insufficient-funds SQL error is mapped to the existing exact runtime
exception only after rollback, allowing the handler's existing rejection path.
No money-writes gate or idempotency ordering changes are made.

HoldExpiryService uses bounded candidate selection and the guarded transition
result. RailSubmitConsumer reads holds without direct SELECT FOR UPDATE; locking
and transition checks reside in the database function. Accepted dispatch captures
before posting, inside its existing transaction. Posting failure rolls back both
capture and ledger changes. No posted_journal validation is weakened.

## Test acceptance

Eighteen mandatory runtime tests use real PostgreSQL SET LOCAL ROLE furaia_app,
assert role identity and restore the role after bounded transaction/savepoint
scopes. Setup must successfully switch roles before negative privilege tests.
Cases cover reservation, capture/release terminality, insufficient funds,
duplicate/mismatched commands, three blocking rail states, expiry once-only,
late attachment/submission rejection, future expiry denial, projection mismatch,
direct hold/projection DML denial, rollback, full-balance accepted dispatch,
definitive reject, UNKNOWN outcome, FINAL replay while disabled, denied new keys,
posting-failure rollback, and definer owner/search-path/PUBLIC ACL boundaries.
Worker tests invoke only one runOnce with explicit batch/attempt limits.

Two additional DatabaseMigrations tests commit fixtures and use two real sessions.
The main session switches to furaia_app; the competitor logs in using pgsql_app.
A 500ms lock_timeout and 2s statement_timeout bound every competing statement.
One session expires while holding its transaction: submission must time out, then
reject after commit. The other submits while holding its transaction: expiry must
time out, then return false after commit. No sleeps, forks or platform skips are
used. Both connections must target the same disposable test database. These tests
rebuild the configured database; do not point them at retained development data.
Real Redis integration remains mandatory in CI.

Preparation verification: PHP syntax, Pint and PHPStan passed using an isolated
PHP 8.3.6 toolchain with the repository lock installed. SQL statement grammar
parsed with pglast; this is not PostgreSQL catalog/execution verification.
The preparation PHPUnit invocation failed before test execution with a dependency
bootstrap error (AssertionSucceededSubscriber missing); PostgreSQL is unavailable
there. This failure is reported, not counted as passing or skipped. The user's
Windows PHP 8.2 and CI PostgreSQL 17 runs are authoritative acceptance evidence.
No local-database/CI/staging completion is claimed by these preparation checks.

Run focused rail/hold tests, then onboarding/posting invariants, Pint, PHPStan,
full suite, blocking composer audit and infrastructure/container CI checks. Only
mark code verified after the actual local and CI results pass. Passing tests do
not prove every interleaving or live-money readiness.

## Rollout and remaining limits

Migrate as schema owner before deploying the new services; reapply runtime grants
with the complete release. Keep ECS desired counts zero until the remaining
runtime/staging acceptance evidence. The migration down removes only its trigger
and functions, not financial data. Do not roll it back under the new services.
Restoring old services/grants recreates known runtime incompatibilities; it is not
an activation workaround. Schema-owner function ownership must be preserved.

Expiry does not finalize operations, cancel outbox events or consume/refund posted
money. An expired PENDING instruction later attempted by the worker fails safely
and needs operational handling. Existing outbox leased-row recovery and the inbox
commit before dispatch can still strand retries; this is not solved here. The
posting-failure test explicitly observes SUBMITTING after failed dispatch bookkeeping.
Governed KYC, journal linkage, audit concurrency, staff Cognito, two-person AppConfig
controls, refresher --once, staging outage/takeover/recovery and actual SNS delivery
remain separate work. No resources, deployments or notification sends occur.


## Acceptance evidence — 2026-10-01

The user reported rail/holds 33 tests / 348 assertions; onboarding/posting
23 tests / 150 assertions; full suite 317 tests / 1,309 assertions with no skips;
Pint 332 files, PHPStan and locked dependency audit passed. CI was confirmed green.
FINAL replay comparison canonicalizes top-level JSON object keys before strict
comparison, because PostgreSQL JSONB does not preserve key order. Values and
types remain strictly checked. These results supersede the preparation-only
status above; they do not establish staging behavior or live-money readiness.
