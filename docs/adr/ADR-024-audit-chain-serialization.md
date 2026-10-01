# ADR-024: Serialize audit-chain appends

Date: 2026-10-01
Status: Locally and CI verified; staging verification pending

## Problem

The audit sink selected the highest occurred_at/id without a transaction lock.
Concurrent writers could both read one predecessor or an empty chain and create
separate successors/genesis. Wall-clock rollback could select a non-tail record.
SELECT/INSERT-only runtime permissions prevented modification but not append forks.

## Decision

Wrap each sink append in DB::transaction and acquire PostgreSQL transaction
advisory lock (1179992641, 1096107081) before reading the head. It is database
scoped and shared by all sink instances; reserve that pair for the audit chain.
The lock covers empty-chain creation and remains until the outer business
transaction commits or rolls back. Do not release it when a nested sink call
returns. Read the highest chain_position, assign next position and preserve the
existing JSON payload/previous-hash SHA-256 formula. Chain position is ordering
metadata, not a replacement timestamp or a new component of historical hashes.
An append failure propagates; the caller must roll back its business transaction.

Add positive non-null bigint chain_position with unique index. Also add unique
hash, unique non-null previous_hash, one-null-genesis partial index and a
previous_hash foreign key to hash. These reject duplicate branches/roots and
unknown predecessor references; runtime grants remain unchanged. No writable
head table, new sequence permissions or security-definer function is introduced.

## Legacy migration

PostgreSQL runs this migration transactionally. Take an ACCESS EXCLUSIVE table
lock, check unique hashes/successors and exactly one genesis for nonempty history,
then count nodes reachable from genesis through hash links. Reject disconnected
or cyclic history. Only after validation add/backfill positions through those
links and add constraints. Empty history is valid. Do not order legacy events
by timestamps, choose one branch, delete events or recompute any old hash.
Hashes, previous hashes, IDs, timestamps and existing payload fields are preserved.
AUDIT_CHAIN_INVALID aborts migration and requires forensic review; it is not an
automatic repair request. Backfill updates only the newly introduced position.

## Concurrency and limitations

The lock serializes trusted sink calls, including outer-transaction rollback.
Default PostgreSQL READ COMMITTED observes the preceding committed head after
lock acquisition. Higher isolation levels can fail snapshot/serialization or
uniqueness checks; retry an entire authorized business transaction according to
its contract, never bypass locking or suppress audit errors. Long outer
transactions hold the global audit lock; measure contention, latency and deadlocks
in staging. Global serialization can limit throughput. Establish consistent
resource/append ordering and keep business transactions short. This batch does
not introduce automatic deadlock retries or configure live timeout policy.

Constraints are structural defenses, not a complete SQL append authorization
boundary. The trusted runtime retains INSERT capability; privileged users can
alter schema/history. This is not protection against a compromised database
owner. Chain-position metadata is not included in the unchanged hash formula.
An attacker with arbitrary INSERT could construct unsupported structures; only
the sink is the supported application append path.

Legacy hash inputs may have relied on application metadata key order, which
JSONB does not retain. Migration validates link topology, not independent
cryptographic recomputation of every historical payload. Canonical/versioned
encoding, independent verifier and external anchoring require a separate design;
never silently rehash history to make it pass. Passing these tests does not prove
perfect audit correctness or compliance certification.

## Acceptance

Seven runtime-role cases prove contiguous links/formula, backward-clock ordering,
outer rollback without a position gap, UPDATE/DELETE denial, structural branch/
root/predecessor/position rejection and business rollback on denied audit INSERT.
Three DatabaseMigrations cases use committed fixtures and two real furaia_app
sessions to cover competing genesis, existing-head serialization through outer
commit and rolled-back genesis. lock_timeout=500ms and statement_timeout=2s bound
failure; no fork, sleep or platform skip substitutes for the sessions.
Four migration cases prove link-based valid backfill with original fields intact
and fail-closed rejection of branches, multiple roots and a disconnected cycle.
Invalid migration is tested in a savepoint so schema/history remains untouched.
Existing application audit count and permission assertions are preserved.

Run focused audit, staff/identity/adjustment/reconciliation/transaction/rail
regressions, Pint, PHPStan, full suite, dependency audit, diff checks and both CI
jobs. Real Redis remains mandatory in CI. Staging requires workload contention,
termination/rollback, timeout/deadlock and complete business-effect evidence.

## Rollout and preparation

Stop all old audit-writing API/worker/admin processes before the migration/code
switch. Old code lacks chain_position and cannot insert after this migration;
mixed versions are unsupported. Apply as migrator, run runtime work as furaia_app.
Invalid existing topology stops deployment. Rollback requires writers stopped;
down removes structural protection and position metadata, so the old concurrency
defect returns. Back up and preserve evidence before any authorized change.

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 preparation runtime.
Focused PHPUnit remains blocked before test execution by AssertionSucceededSubscriber
bootstrap; no PostgreSQL pass count is claimed. Windows PHP 8.2 and both CI jobs
remain acceptance evidence. No deployment, resources, notifications or live-money
activation occurred. Staff Cognito, AppConfig approval, callback finality and
staging/SNS operational evidence remain pending.

Local acceptance passed on 2026-10-01: focused audit 14 tests / 146 assertions;
regressions 205 / 1,935; full suite 447 / 2,997, no skips. Pint (349 files),
PHPStan, Composer audit and diff checks passed. The user confirmed green CI.
These results verify the tested behavior; staging contention/recovery, independent
historical hash verification and live-money readiness remain unverified.
