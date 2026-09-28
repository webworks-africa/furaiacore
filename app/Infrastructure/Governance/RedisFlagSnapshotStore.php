<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Closure;
use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\DTO\FlagSnapshot;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Redis-backed FlagSnapshotStore.
 *
 * Lazy connection
 * ---------------
 * The connection is supplied as a Closure and resolved on first use,
 * not at construction. This makes the store constructible in any
 * environment — including one where the phpredis extension is not
 * loaded — as long as the store is never actually used. That matters
 * for the FlagSource binding test, which resolves the store in a
 * production environment to prove the binding works, without
 * intending to make a Redis call.
 *
 * Once resolved, the connection is cached for the lifetime of the
 * store instance. A store that is used will fail on first use if
 * Redis is unreachable; it will not fail at construction.
 *
 * Atomicity of publication
 * ------------------------
 * put() must not write a snapshot unless the caller still owns the
 * lease. That check and the write are one atomic operation, executed
 * through a small Lua script. The script compares the current lease
 * value to the caller's token, and only writes the snapshot if they
 * match. A refresher whose AppConfig call was in flight while its
 * lease expired will find that the token no longer matches, put()
 * returns false, and the refresher treats that as "I am no longer the
 * active publisher."
 *
 * Freshness and the timestamp
 * ---------------------------
 * The stored snapshot carries the moment of the last successful
 * upstream validation, not the moment of publication. An unchanged
 * response from AppConfig counts as a successful validation and
 * advances the timestamp; the refresher is responsible for setting it
 * correctly before calling put().
 *
 * Failure behavior
 * ----------------
 * current() never throws. On any failure — the key is missing, the
 * value is malformed, the connection cannot be resolved, the
 * connection is down — it returns FlagSnapshot::unavailable($key),
 * which the gate treats as fail-closed.
 *
 * acquireLease(), renewLease(), and releaseLease() return or are
 * best-effort. releaseLease() swallows failures because the TTL will
 * eventually do the work. acquireLease() and renewLease() return
 * false on failure rather than throwing, so the refresher can decide
 * what to do without catching exceptions on the hot path.
 */
final class RedisFlagSnapshotStore implements FlagSnapshotStore
{
    private ?Connection $resolved = null;

    /**
     * Atomically publish the snapshot if, and only if, the lease is
     * still held by $leaseToken. Returns true on write, false on
     * lease mismatch.
     */
    private const PUT_SCRIPT = <<<'LUA'
        local lease_value = redis.call('GET', KEYS[1])
        if lease_value == ARGV[1] then
            redis.call('HSET', KEYS[2],
                'value', ARGV[2],
                'available', ARGV[3],
                'refreshed_at', ARGV[4],
                'key', ARGV[5]
            )
            return 1
        end
        return 0
        LUA;

    /**
     * @param  Closure(): Connection  $connection
     */
    public function __construct(
        private readonly Closure $connection,
        private readonly string $snapshotKey,
        private readonly string $leaseKey,
    ) {}

    private function connection(): Connection
    {
        if ($this->resolved === null) {
            $this->resolved = ($this->connection)();
        }

        return $this->resolved;
    }

    public function acquireLease(string $leaseToken, int $ttlSeconds): bool
    {
        try {
            $result = $this->connection()->command('set', [
                $this->leaseKey,
                $leaseToken,
                'NX',
                'EX',
                $ttlSeconds,
            ]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.lease_acquire_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $result !== null;
    }

    public function renewLease(string $leaseToken, int $ttlSeconds): bool
    {
        $script = <<<'LUA'
            local lease_value = redis.call('GET', KEYS[1])
            if lease_value == ARGV[1] then
                redis.call('EXPIRE', KEYS[1], ARGV[2])
                return 1
            end
            return 0
            LUA;

        try {
            $result = $this->connection()->command('eval', [
                $script,
                1,
                $this->leaseKey,
                $leaseToken,
                $ttlSeconds,
            ]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.lease_renew_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return (int) $result === 1;
    }

    public function releaseLease(string $leaseToken): void
    {
        $script = <<<'LUA'
            local lease_value = redis.call('GET', KEYS[1])
            if lease_value == ARGV[1] then
                redis.call('DEL', KEYS[1])
                return 1
            end
            return 0
            LUA;

        try {
            $this->connection()->command('eval', [
                $script,
                1,
                $this->leaseKey,
                $leaseToken,
            ]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.lease_release_failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function put(FlagSnapshot $snapshot, string $leaseToken): bool
    {
        try {
            $result = $this->connection()->command('eval', [
                self::PUT_SCRIPT,
                2,
                $this->leaseKey,
                $this->snapshotKey,
                $leaseToken,
                $snapshot->value ? '1' : '0',
                $snapshot->available ? '1' : '0',
                (string) $snapshot->refreshedAt->getTimestamp(),
                $snapshot->key,
            ]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.put_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return (int) $result === 1;
    }

    public function current(string $key): FlagSnapshot
    {
        try {
            $stored = $this->connection()->command('HGETALL', [$this->snapshotKey]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.read_failed', [
                'error' => $e->getMessage(),
            ]);

            return FlagSnapshot::unavailable($key);
        }

        if (! is_array($stored) || $stored === []) {
            return FlagSnapshot::unavailable($key);
        }

        if (array_is_list($stored)) {
            $pairs = [];
            for ($i = 0; $i + 1 < count($stored); $i += 2) {
                $pairs[(string) $stored[$i]] = $stored[$i + 1];
            }
            $stored = $pairs;
        }

        $available = ($stored['available'] ?? '0') === '1';
        $value = ($stored['value'] ?? '0') === '1';
        $refreshedAtRaw = $stored['refreshed_at'] ?? null;
        $storedKey = $stored['key'] ?? $key;

        if (! $available || ! is_numeric($refreshedAtRaw)) {
            return FlagSnapshot::unavailable($key);
        }

        try {
            $refreshedAt = new \DateTimeImmutable('@'.(int) $refreshedAtRaw);
        } catch (Throwable) {
            return FlagSnapshot::unavailable($key);
        }

        $refreshedAt = $refreshedAt->setTimezone(new \DateTimeZone('UTC'));

        return new FlagSnapshot(
            key: (string) $storedKey,
            value: $value,
            refreshedAt: $refreshedAt,
            available: true,
        );
    }
}
