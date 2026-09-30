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
 * Command shape
 * -------------
 * Laravel's PhpRedisConnection::command($name, $parameters) is a
 * one-line wrapper: $this->client->{$name}(...$parameters). It does
 * NOT translate wire-protocol argument order into the client's method
 * signature. So the arguments passed here must match phpredis's
 * method signatures, not the Redis command's documented argument
 * order. In particular:
 *
 *   set($key, $value, $options)              — three args; $options
 *                                              is ['NX', 'EX' => n]
 *   eval($script, $args, $numKeys)           — three args; $args is
 *                                              [keys..., arguments...]
 *   hgetall($key)                            — one arg
 *
 * Passing the wire-protocol argument order (e.g. five args to set)
 * raises ArgumentCountError, which the try/catch below would swallow
 * as a generic failure, hiding the real cause. The arguments here are
 * shaped to match the client.
 *
 * Atomicity of publication
 * ------------------------
 * put() checks the current lease value against the caller's token and
 * writes the snapshot only if they match, in one atomic Lua script.
 * A refresher whose AppConfig call was in flight while its lease
 * expired will find that the token no longer matches, put() returns
 * false, and the refresher treats that as "I am no longer the active
 * publisher."
 *
 * Failure behavior
 * ----------------
 * current() never throws. Any failure returns
 * FlagSnapshot::unavailable($key). acquireLease and renewLease return
 * false rather than throw.
 */
final class RedisFlagSnapshotStore implements FlagSnapshotStore
{
    private ?Connection $resolved = null;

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
                ['NX', 'EX' => $ttlSeconds],
            ]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.lease_acquire_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        // SET with NX returns the status reply 'OK' on success, or
        // null (phpredis) or false when NX prevented the write.
        return $result !== null && $result !== false;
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
                [$this->leaseKey, $leaseToken, $ttlSeconds],
                1,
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
                [$this->leaseKey, $leaseToken],
                1,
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
                [
                    $this->leaseKey,
                    $this->snapshotKey,
                    $leaseToken,
                    $snapshot->value ? '1' : '0',
                    $snapshot->available ? '1' : '0',
                    (string) $snapshot->refreshedAt->getTimestamp(),
                    $snapshot->key,
                ],
                2,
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
            $stored = $this->connection()->command('hgetall', [$this->snapshotKey]);
        } catch (Throwable $e) {
            Log::warning('governance.refresher.read_failed', [
                'error' => $e->getMessage(),
            ]);

            return FlagSnapshot::unavailable($key);
        }

        if (! is_array($stored) || $stored === []) {
            return FlagSnapshot::unavailable($key);
        }

        // HGETALL on the supported phpredis connection returns an
        // associative array. A list is not a valid snapshot record.
        if (array_is_list($stored)) {
            return FlagSnapshot::unavailable($key);
        }

        $available = $stored['available'] ?? null;
        $value = $stored['value'] ?? null;
        $refreshedAtRaw = $stored['refreshed_at'] ?? null;
        $storedKey = $stored['key'] ?? null;

        // Require the complete wire format emitted by put(). Never
        // default missing fields or substitute a different flag key.
        if ($available !== '1'
            || ($value !== '0' && $value !== '1')
            || $storedKey !== $key
            || ! is_string($refreshedAtRaw)
            || preg_match('/\\A(?:0|[1-9][0-9]*)\\z/', $refreshedAtRaw) !== 1
        ) {
            return FlagSnapshot::unavailable($key);
        }

        // Reject overflow instead of silently clamping on integer cast.
        // Freshness and future rejection remain the gate's responsibility.
        if ((string) (int) $refreshedAtRaw !== $refreshedAtRaw) {
            return FlagSnapshot::unavailable($key);
        }

        try {
            $refreshedAt = new \DateTimeImmutable('@'.(int) $refreshedAtRaw);
        } catch (Throwable) {
            return FlagSnapshot::unavailable($key);
        }

        $refreshedAt = $refreshedAt->setTimezone(new \DateTimeZone('UTC'));

        return new FlagSnapshot(
            key: $key,
            value: $value === '1',
            refreshedAt: $refreshedAt,
            available: true,
        );
    }
}
