<?php

declare(strict_types=1);

namespace Domain\Governance\Sources;

use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;

/**
 * FlagSource for API and worker processes in staging and production.
 *
 * This source reads from the shared Redis snapshot that the governance
 * refresher publishes. It never calls AppConfig. The refresher owns
 * the upstream session; every API and worker process is a reader.
 *
 * snapshot() returns whatever the shared store currently holds. It
 * never throws. If the store is empty, unreachable, or holds a
 * snapshot that is unavailable, snapshot() returns
 * FlagSnapshot::unavailable(key), and the gate fails closed.
 *
 * refresh() re-reads the shared store. It does not call AppConfig. A
 * re-read is meaningful because between snapshot() and refresh() the
 * refresher may have published a newer value; the re-read picks that
 * up. If the re-read does not produce a snapshot that is within the
 * caller's maximum age, the caller denies.
 *
 * The store's current() call can block if Redis is unreachable. The
 * bound on that blocking is a read timeout on the Redis connection
 * itself, configured in config/database.php, not a value on this
 * class. A config value here alone would not prevent a blocking call
 * from exceeding it.
 *
 * Fail-closed semantics: any failure surfaces as
 * FlagSnapshot::unavailable(key). This source never throws.
 *
 * nextPollSeconds() returns 0 because this source has no upstream poll
 * interval. Readers do not poll the upstream; the refresher does.
 */
final class RedisBackedFlagSource implements FlagSource
{
    public function __construct(
        private readonly FlagSnapshotStore $store,
        private readonly string $key,
    ) {}

    public function snapshot(): FlagSnapshot
    {
        return $this->store->current($this->key);
    }

    public function refresh(): FlagSnapshot
    {
        return $this->store->current($this->key);
    }

    public function nextPollSeconds(): int
    {
        return 0;
    }
}
