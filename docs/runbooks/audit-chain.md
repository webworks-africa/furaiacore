# Audit-chain ordering and migration

## Before a later authorized deployment

This batch is prepared; local and CI acceptance remain pending. It does not
provide permission to deploy or alter shared/external accounts.

1. Stop every old audit-writing API, worker and administrative process. Wait for
   in-flight business transactions to finish; do not use a mixed-version rollout.
2. Back up the database and preserve an immutable export of existing audit evidence.
3. As migrator, apply the new migration. It takes an exclusive audit table lock,
   validates topology, assigns positions from links and adds structural constraints.
4. If AUDIT_CHAIN_INVALID occurs, stop. Preserve rows and original hashes, examine
   duplicate genesis/hashes/successors and disconnected links with finance/security.
   Do not choose a branch, delete events, rehash payloads or bypass the migration.
5. Verify all prior hash/payload fields are unchanged and position/link order agrees.
   This is topology verification, not full historical hash recomputation.
6. Configure/review database transaction timeouts and measured workload budget as
   part of the later operational batch. Test audit lock contention and business
   rollback under timeout/deadlock; avoid long transactions holding the global lock.
7. Start only compatible new code after explicit deployment authorization.

For local application use outside the suite, `php artisan migrate` applies the
schema. Tests use disposable PostgreSQL and apply migrations themselves; do not
run the suite against shared or live-money data.

## Reading and diagnosing

Read chronological append order using chain_position, never occurred_at/id alone.
Timestamps remain event metadata and can move backward. Normal sink positions
start at 1 and are contiguous across committed appends; a rolled-back append
does not leave a gap. Verify each previous_hash equals its preceding event hash.

Audit lock pair (1179992641, 1096107081) is reserved for this chain in each database.
A sink call inside an outer transaction holds its transaction lock until that
outer transaction ends. A returning sink call does not mean the lock was released.
Monitor pg_stat_activity/pg_locks and blockers through an authorized operations
role. Bound investigations; do not terminate financial transactions indiscriminately.

Audit insertion errors must fail the enclosing business operation. Do not catch
and ignore them, skip the audit or retry only the audit after a business commit.
READ COMMITTED is the ordinary supported append path. Other isolation levels may
raise serialization/uniqueness errors; any retry must cover the complete authorized
business transaction and preserve its idempotency semantics.

## Staging evidence and rollback

Record concurrent workload ordering, lock duration, failed/rolled-back business
effects and recovery after process termination. Verify existing runtime UPDATE /
DELETE denial remains and no unaudited business commit occurs on audit failure.
The two-session tests prove bounded locking behavior; they do not replace staging
throughput, deadlock, timeout or process-kill evidence.

Before rollback stop all audit writers and preserve export/backup evidence. Down
removes positions and structural constraints. It does not rewrite existing hashes,
but old append code again has the timestamp/concurrent fork defect. Do not label
that downgrade safe for operational activation.

A valid topology is not proof of original payload authenticity. Historical key
ordering may not be reconstructible from JSONB; independent versioned hash
verification and external anchoring remain separate work. Privileged database
administrators remain outside the runtime immutability boundary.
