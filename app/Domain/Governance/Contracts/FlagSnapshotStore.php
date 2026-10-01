<?php

declare(strict_types=1);

namespace Domain\Governance\Contracts;

use Domain\Governance\DTO\FlagSnapshot;

/**
 * Shared store for the governance money-writes flag snapshot.
 *
 * The store is written by exactly one active refresher process at a
 * time and read by every API and worker process. The invariant is
 * simple: the value a reader sees is the last snapshot that a
 * refresher successfully validated against the upstream source and
 * published while still holding the publication lease.
 *
 * Two operations:
 *
 *   put()      Atomically publishes a snapshot, but only if the
 *              caller still holds the publication lease identified
 *              by $leaseToken. Returns true if the snapshot was
 *              written, false if the lease is no longer held.
 *              A refresher that gets false MUST NOT treat the write
 *              as successful: it no longer owns the lease, and
 *              another process is now the active publisher. This is
 *              the guard against the race where a refresher loses
 *              the lease while its upstream call is in flight and
 *              then tries to publish a snapshot based on a session
 *              token it no longer authoritatively owns.
 *
 *   current()  Reads the last published snapshot. Never throws. If
 *              the snapshot is missing, unreadable, or the store is
 *              unreachable, returns FlagSnapshot::unavailable() with
 *              the given key. The caller treats unavailable as
 *              fail-closed.
 *
 * Lease ownership:
 *
 *   acquireLease()  Attempts to become the active publisher, using
 *                   $leaseToken as the holder identity. Returns true
 *                   if this caller now holds the lease, false if
 *                   another process holds it. The lease has a TTL so
 *                   that a dead holder is eventually replaced; the
 *                   active holder must renew before the TTL expires.
 *
 *   renewLease()    Extends the TTL of the current lease, but only if
 *                   the lease value still equals $leaseToken. Returns
 *                   true on success, false if the lease has been lost
 *                   or taken over. The synchronous refresher renews
 *                   before upstream calls and between sleep chunks;
 *                   put() guards ownership after an in-flight call.
 *
 *   releaseLease()  Voluntarily releases the lease if still held by
 *                   $leaseToken. Used on graceful shutdown. Best
 *                   effort: failure to release is not an error,
 *                   because the TTL will expire.
 */
interface FlagSnapshotStore
{
    public function acquireLease(string $leaseToken, int $ttlSeconds): bool;

    public function renewLease(string $leaseToken, int $ttlSeconds): bool;

    public function releaseLease(string $leaseToken): void;

    public function put(FlagSnapshot $snapshot, string $leaseToken): bool;

    public function current(string $key): FlagSnapshot;
}
