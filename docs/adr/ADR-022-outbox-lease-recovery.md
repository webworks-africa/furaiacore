# ADR-022: Recover outbox leases with ownership fencing

Date: 2026-10-01
Status: Accepted; locally and CI verified; staging pending

## Existing defect

The worker changed PENDING rows to LEASED before dispatch but stored no expiry or
owner identity. Its selection excluded LEASED, so termination stranded events.
Completion only checked status and exception paths updated by ID unconditionally.
Its comment claimed locked rows were skipped, but lockForUpdate waited instead.

## Decision

Add nullable UUID lease_token, timestamp-with-time-zone lease_expires_at and a
(status, lease_expires_at) index. A check requires both fields null, or both
non-null with LEASED status. Both-null legacy leases remain valid and eligible;
no invented owner or timestamp is backfilled. Existing table UPDATE grants cover
new columns; no runtime privilege widening is needed.

Inside a short claim transaction select due PENDING and expired/both-null LEASED
rows, ordered by available_at, created_at and ID, limited to the requested batch
using FOR UPDATE SKIP LOCKED. Exhausted eligible rows become DEAD_LETTERED without
consumer invocation. Each other row gets a fresh UUID holding-period token, an
incremented attempt count and database-clock expiry. available_at controls PENDING
backoff; it does not defer recovery of an expired lease. Active leases and terminal
rows are excluded. Exhausted rows count toward the inspection batch bound.

Before each dispatch, renew only a still-live holding period. Rows that expire
while earlier consumers run are skipped and later recoverable. After consume,
acknowledge only if status, token and database-clock expiry still match. Failure
retry/dead-letter uses the captured attempt count and the same ownership predicate,
never replacement-worker metadata. Clear lease fields on owned transitions to
PENDING, PUBLISHED or DEAD_LETTERED. Preserve bounded exponential retry delay.
The returned count is acknowledged publications, not raw consumer invocations.

Use PostgreSQL clock_timestamp(), not transaction-start now() or an application
clock, for due/expiry checks and holding periods. Validate positive batch,
max-attempts and lease duration before touching rows. OUTBOX_LEASE_SECONDS is
configurable, default 300; the provider passes config into the worker. There is
no asynchronous heartbeat while a consumer is running. Operators must bound
consumer durations below the chosen holding period with a margin.

## Delivery limits

Token fencing protects outbox row transitions, not arbitrary consumer side
effects. A process may finish an effect after its lease expires, and recovery
may invoke the consumer again. Delivery remains at least once; business/provider
idempotency and appropriate inbox transaction boundaries remain essential.
A claim consumes an attempt even if the process dies before invoking the consumer.
Repeated termination can exhaust attempts and requires dead-letter review.

The rail consumer currently commits an inbox claim and SUBMITTING before provider
submission; its recovery can still be suppressed by that inbox claim. This batch
does not change rail submission or promise provider reconciliation after crash.
Audit-chain concurrency and staff identity remain outstanding. Keep staging
workload counts zero until all required acceptance and explicit authorization.

## Migration and rollback

Stop all old workers and ensure in-flight consumers have ended before deploying
the migration and new worker. Legacy both-null leases can be recovered only after
old processes are stopped. Old code can clear/overwrite rows without token checks;
therefore mixed-version rollout is unsafe. Migration adds columns without changing
existing statuses. Run schema migrations as migrator, runtime work as furaia_app.
Rollback also requires all workers stopped. Inspect/reconcile leased rows and any
consumer outcomes before downgrading; dropping ownership columns loses fencing.
Never reset leases or remove inbox records blindly to force delivery.

## Tests and acceptance

Thirteen runtime-role recovery tests cover new-token expiry recovery, legacy
leases, active/future exclusion, future available_at with expired lease, exhausted
attempts, stale success, stale retry/dead-letter failure, expired-owner acknowledgement,
later batch expiry, owned backoff, batch/terminal preservation and invalid bounds.
Runtime identity is asserted before test operations. Expiry is moved into the past
as a controlled fixture; no sleeps or claimed wall-clock/process-kill evidence.

Two DatabaseMigrations tests commit fixtures and use two real PostgreSQL sessions
under furaia_app. A row lock remains held in one session while the other worker
must skip it and dispatch the next eligible event, then claim the first after
release. Both pending and expired rows are covered. lock_timeout=500ms and
statement_timeout=2s bound failures. No platform skips or database substitutes.
Existing retry/dead-letter/inbox tests remain unchanged.

Run focused outbox, rail/transaction regressions, governance, Pint, PHPStan, full
suite, audit, diff checks and both CI jobs. Real Redis remains mandatory in CI.
Staging later needs actual worker termination, lease expiry/takeover, slow-consumer
and recovery evidence. Passing these tests does not prove perfect correctness.

## Preparation evidence

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 toolchain. Focused
PHPUnit remains blocked before execution by AssertionSucceededSubscriber bootstrap.
PostgreSQL integration was not executed there; Windows PHP 8.2 and CI acceptance
remain required. No resources were created and no deployment or AWS sends occurred.


## Local and CI acceptance

On 2026-10-01, the full local suite passed: 418 tests / 2,531 assertions,
no skips. Governance passed 158 / 521. Pint (344 files), PHPStan, dependency
audit and diff checks passed. The user confirmed green CI. Staging termination,
expiry/takeover and recovery evidence remain pending.
