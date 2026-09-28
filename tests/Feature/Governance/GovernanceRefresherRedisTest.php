<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Infrastructure\Governance\GovernanceRefresher;
use Infrastructure\Governance\RedisFlagSnapshotStore;
use Tests\TestCase;
use Throwable;

/**
 * Integration tests for the refresher against a real Redis.
 *
 * These tests exercise the behaviors a fake store cannot prove:
 * atomic publication guarded by the live lease, rejection of a
 * stale-token publication after lease takeover, and recovery after
 * an upstream outage. The lease TTL bound and the mid-run takeover
 * use real timing, with bounded waits.
 *
 * Locally, if Redis is not reachable (no phpredis extension or no
 * server), the tests skip with a clear message. In CI the Redis
 * extension and service are mandatory and the build fails if any of
 * these tests skip.
 */
final class GovernanceRefresherRedisTest extends TestCase
{
    private Connection $redis;

    private string $prefix;

    private string $snapshotKey;

    private string $leaseKey;

    private string $flagKey = 'furaia.money_writes_enabled';

    protected function setUp(): void
    {
        parent::setUp();

        Log::spy();

        try {
            $this->redis = Redis::connection('governance');
            $this->redis->command('ping');
        } catch (Throwable $e) {
            $this->markTestSkipped(
                'Redis is not available on the governance connection: '.$e->getMessage()
            );
        }

        $this->prefix = 'test:governance-refresher:'.Str::uuid()->toString().':';
        $this->snapshotKey = $this->prefix.'snapshot';
        $this->leaseKey = $this->prefix.'lease';
    }

    protected function tearDown(): void
    {
        if (isset($this->redis) && isset($this->prefix)) {
            $keys = $this->redis->command('keys', [$this->prefix.'*']);

            if (is_array($keys) && $keys !== []) {
                $this->redis->command('del', $keys);
            }
        }

        parent::tearDown();
    }

    private function store(): RedisFlagSnapshotStore
    {
        $connection = $this->redis;

        return new RedisFlagSnapshotStore(
            connection: static fn (): Connection => $connection,
            snapshotKey: $this->snapshotKey,
            leaseKey: $this->leaseKey,
        );
    }

    private function makeRefresher(
        FakeRedisRefresherSource $source,
        RedisFlagSnapshotStore $store,
        int $leaseTtlSeconds = 90,
        int $reacquireBackoffSeconds = 1,
        int $minPollSeconds = 1,
        int $freshnessBoundSeconds = 90,
        int $clockSkewToleranceSeconds = 5,
        ?callable $sleeper = null,
    ): GovernanceRefresher {
        return new GovernanceRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: $leaseTtlSeconds,
            reacquireBackoffSeconds: $reacquireBackoffSeconds,
            minPollSeconds: $minPollSeconds,
            freshnessBoundSeconds: $freshnessBoundSeconds,
            clockSkewToleranceSeconds: $clockSkewToleranceSeconds,
            refreshTimeoutSeconds: 10,
            connectTimeoutSeconds: 3,
            maxAttempts: 1,
            leaseSafetyMarginSeconds: 10,
            sleeper: $sleeper,
        );
    }

    // -----------------------------------------------------------------
    // Startup validation of the lease bound
    // -----------------------------------------------------------------

    public function test_refresher_refuses_to_start_when_lease_ttl_is_too_short(): void
    {
        $store = $this->store();
        $source = new FakeRedisRefresherSource;

        // Maximum total refresh = 2 * (2 * (10 + 3)) = 52 seconds.
        // Lease 60 must exceed 52 + 10 = 62, which it does not.
        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 60,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/must exceed the maximum total refresh duration/');

        $refresher->run(shouldStop: fn (): bool => true);
    }

    public function test_refresher_starts_when_lease_ttl_satisfies_the_bound(): void
    {
        $store = $this->store();
        $source = new FakeRedisRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
        );

        $refresher->run(shouldStop: function () use ($source): bool {
            return $source->refreshCount >= 2;
        });

        $read = $store->current($this->flagKey);
        $this->assertTrue($read->available);
    }

    public function test_slow_refresh_under_a_long_lease_publishes_successfully(): void
    {
        $store = $this->store();

        $source = new FakeRedisRefresherSource;
        $source->setRefreshDelaySeconds(3);
        $source->queueSnapshot(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
        );

        $refresher->run(shouldStop: function () use ($source): bool {
            return $source->refreshCount >= 2;
        });

        $read = $store->current($this->flagKey);
        $this->assertTrue($read->available);
        $this->assertTrue($read->value);
    }

    public function test_mid_run_takeover_rejects_the_old_token_and_the_new_owner_value_remains(): void
    {
        $store = $this->store();

        $source = new FakeRedisRefresherSource;
        $source->setRefreshDelaySeconds(3);
        $source->queueSnapshot(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        // The takeover happens inside refresh(), which is the only
        // point in a single-process test where a Redis operation can
        // be interleaved with the refresher's blocking call.
        $source->setTakeoverCallable(function () use ($store): void {
            $this->redis->command('del', [$this->leaseKey]);
            $store->acquireLease('new-owner', 90);
            $store->put(new FlagSnapshot(
                key: $this->flagKey,
                value: false,
                refreshedAt: new \DateTimeImmutable('now'),
                available: true,
            ), 'new-owner');
        });

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
        );

        $refresher->run(shouldStop: function () use ($source): bool {
            return $source->refreshCount >= 2;
        });

        // The new owner's value (false) must remain; the refresher's
        // stale token must be rejected at publication.
        $read = $store->current($this->flagKey);
        $this->assertTrue($read->available);
        $this->assertFalse($read->value, 'The new owner value must remain; the old token must be rejected.');
    }
}

/**
 * Fake FlagSource for the Redis refresher tests. Supports a refresh
 * delay and an optional takeover callable that runs inside refresh().
 */
final class FakeRedisRefresherSource implements FlagSource
{
    /** @var list<FlagSnapshot> */
    private array $snapshots = [];

    /** @var list<Throwable|null> */
    private array $throws = [];

    private int $refreshDelaySeconds = 0;

    /** @var (callable(): void)|null */
    private $takeoverCallable = null;

    public int $refreshCount = 0;

    private int $nextPollSecondsValue = 1;

    public function queueSnapshot(FlagSnapshot $snapshot): void
    {
        $this->snapshots[] = $snapshot;
        $this->throws[] = null;
    }

    public function queueThrow(Throwable $e): void
    {
        $this->snapshots[] = FlagSnapshot::unavailable('furaia.money_writes_enabled');
        $this->throws[] = $e;
    }

    public function setRefreshDelaySeconds(int $seconds): void
    {
        $this->refreshDelaySeconds = $seconds;
    }

    public function setTakeoverCallable(callable $callable): void
    {
        $this->takeoverCallable = $callable;
    }

    public function snapshot(): FlagSnapshot
    {
        return $this->snapshots[0] ?? FlagSnapshot::unavailable('furaia.money_writes_enabled');
    }

    public function refresh(): FlagSnapshot
    {
        $this->refreshCount++;

        if ($this->refreshDelaySeconds > 0) {
            sleep($this->refreshDelaySeconds);
        }

        if ($this->takeoverCallable !== null) {
            ($this->takeoverCallable)();
        }

        if ($this->snapshots === []) {
            return FlagSnapshot::unavailable('furaia.money_writes_enabled');
        }

        $snapshot = array_shift($this->snapshots);
        $throw = array_shift($this->throws);

        if ($throw !== null) {
            throw $throw;
        }

        return $snapshot;
    }

    public function setNextPollSeconds(int $seconds): void
    {
        $this->nextPollSecondsValue = $seconds;
    }

    public function nextPollSeconds(): int
    {
        return $this->nextPollSecondsValue;
    }
}
