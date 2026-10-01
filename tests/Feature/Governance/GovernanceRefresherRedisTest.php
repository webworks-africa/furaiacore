<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\FlagSnapshotStore;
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
 * Every run() call passes a bounded stop condition with two
 * independent limits: a refresh-cycle count and an acquire-attempt
 * count. A refresh-count-only stop condition cannot fire while the
 * refresher is waiting to reacquire a lease, because refreshCount
 * only advances inside the main loop. That produced an unbounded
 * loop in CI until the runner was shut down. The acquire-attempt
 * bound ends the run in that case.
 *
 * The acquire-attempt count is provided by CountingFlagSnapshotStore,
 * a decorator around the real store that increments a counter on each
 * acquireLease call and delegates everything else. The real store
 * does not track its own call counts; the decorator does, without
 * changing production code.
 *
 * Locally, if Redis is not reachable, the tests skip. In CI, the
 * Redis extension and service are mandatory and the build fails if
 * any of these tests skip.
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

    public function test_single_refresh_publishes_to_real_redis_and_releases_lease(): void
    {
        $source = new FakeRedisRefresherSource;
        $snapshot = new FlagSnapshot($this->flagKey, false, new \DateTimeImmutable('now'), true);
        $source->queueSnapshot($snapshot);
        $store = $this->store();
        $this->makeRefresher($source, $store)->runOnce();

        $this->assertSame(1, $source->refreshCount);
        $actual = $store->current($this->flagKey);
        $this->assertTrue($actual->available);
        $this->assertFalse($actual->value);
        $this->assertSame($snapshot->refreshedAt->getTimestamp(), $actual->refreshedAt->getTimestamp());
        $this->assertSame(0, (int) $this->redis->command('exists', [$this->leaseKey]));
    }

    public function test_single_refresh_cannot_displace_an_existing_real_redis_holder(): void
    {
        $source = new FakeRedisRefresherSource;
        $store = $this->store();
        $this->assertTrue($store->acquireLease('other-holder', 90));
        try {
            $this->makeRefresher($source, $store)->runOnce();
            $this->fail('A held lease must fail the single refresh.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Governance publication lease is unavailable.', $e->getMessage());
        }
        $this->assertSame(0, $source->refreshCount);
        $this->assertSame('other-holder', $this->redis->command('get', [$this->leaseKey]));
        $this->assertFalse($store->current($this->flagKey)->available);
    }

    public function test_single_refresh_rejection_preserves_takeover_lease_and_previous_snapshot(): void
    {
        $source = new FakeRedisRefresherSource;
        $store = $this->store();
        $old = new FlagSnapshot($this->flagKey, false, new \DateTimeImmutable('-100 seconds'), true);
        $this->assertTrue($store->acquireLease('seed-holder', 90));
        $this->assertTrue($store->put($old, 'seed-holder'));
        $store->releaseLease('seed-holder');
        $source->queueSnapshot(new FlagSnapshot($this->flagKey, true, new \DateTimeImmutable('now'), true));
        $source->setTakeoverCallableOnce(function () use ($store): void {
            // Model loss during the upstream call without sleeping or weakening TTL checks.
            $this->redis->command('del', [$this->leaseKey]);
            $this->assertTrue($store->acquireLease('takeover-holder', 90));
        });
        try {
            $this->makeRefresher($source, $store)->runOnce();
            $this->fail('Publication under the old token must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Governance snapshot publication was rejected.', $e->getMessage());
        }
        $this->assertSame(1, $source->refreshCount);
        $this->assertSame('takeover-holder', $this->redis->command('get', [$this->leaseKey]));
        $actual = $store->current($this->flagKey);
        $this->assertFalse($actual->value);
        $this->assertSame($old->refreshedAt->getTimestamp(), $actual->refreshedAt->getTimestamp());
        $this->assertFalse($actual->isWithinMaxAge(new \DateTimeImmutable('now'), 90));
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
        FlagSnapshotStore $store,
        int $leaseTtlSeconds = 90,
        int $reacquireBackoffSeconds = 1,
        int $minPollSeconds = 1,
        int $freshnessBoundSeconds = 90,
        int $clockSkewToleranceSeconds = 5,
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
            sleeper: static function (int $seconds): void {
                if ($seconds > 0) {
                    sleep($seconds);
                }
            },
        );
    }

    /**
     * A stop condition with two independent bounds: refresh cycles
     * and acquire attempts. Either firing ends the run. This is the
     * only thing that keeps a test from hanging when the refresher
     * is stuck in the acquire loop.
     *
     * @return callable(): bool
     */
    private function boundedStop(
        FakeRedisRefresherSource $source,
        CountingFlagSnapshotStore $store,
        int $maxRefreshCycles = 5,
        int $maxAcquireAttempts = 10,
    ): callable {
        return function () use ($source, $store, $maxRefreshCycles, $maxAcquireAttempts): bool {
            if ($source->refreshCount >= $maxRefreshCycles) {
                return true;
            }

            if ($store->acquireAttempts >= $maxAcquireAttempts) {
                return true;
            }

            return false;
        };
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
        $counting = new CountingFlagSnapshotStore($this->store());

        $source = new FakeRedisRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $refresher = $this->makeRefresher(
            source: $source,
            store: $counting,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
            minPollSeconds: 1,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $counting,
            maxRefreshCycles: 2,
            maxAcquireAttempts: 10,
        ));

        $read = $counting->current($this->flagKey);
        $this->assertTrue($read->available);
    }

    // -----------------------------------------------------------------
    // Slow refresh under a long lease: publishes successfully
    // -----------------------------------------------------------------

    public function test_slow_refresh_under_a_long_lease_publishes_successfully(): void
    {
        $counting = new CountingFlagSnapshotStore($this->store());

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
            store: $counting,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
            minPollSeconds: 1,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $counting,
            maxRefreshCycles: 2,
            maxAcquireAttempts: 10,
        ));

        $read = $counting->current($this->flagKey);
        $this->assertTrue($read->available);
        $this->assertTrue($read->value);
    }

    // -----------------------------------------------------------------
    // Mid-run takeover: the refresher's token is rejected
    // -----------------------------------------------------------------

    public function test_mid_run_takeover_rejects_the_old_token_and_the_new_owner_value_remains(): void
    {
        // The refresher acquires the lease with T1, then calls
        // refresh(). While refresh() is in flight, the takeover
        // callable replaces the lease with a different token and
        // publishes a different value. When the refresher's refresh
        // returns and it tries to publish with T1, the atomic guard
        // rejects the write. The store holds the new owner's value.
        //
        // The refresher then enters the acquire loop. The bounded
        // acquire-attempt limit ends the run.
        $counting = new CountingFlagSnapshotStore($this->store());

        $source = new FakeRedisRefresherSource;
        $source->setRefreshDelaySeconds(2);
        $source->queueSnapshot(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        // Takeover fires once, on the first refresh.
        $source->setTakeoverCallableOnce(function () use ($counting): void {
            $this->redis->command('del', [$this->leaseKey]);
            $counting->acquireLease('new-owner', 2);
            $counting->put(new FlagSnapshot(
                key: $this->flagKey,
                value: false,
                refreshedAt: new \DateTimeImmutable('now'),
                available: true,
            ), 'new-owner');
        });

        $refresher = $this->makeRefresher(
            source: $source,
            store: $counting,
            leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 0,
            minPollSeconds: 1,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $counting,
            maxRefreshCycles: 3,
            maxAcquireAttempts: 5,
        ));

        // The store must hold the new owner's value (false), not the
        // refresher's (true). If the refresher had been able to
        // publish with its stale token, the value would be true.
        $read = $counting->current($this->flagKey);
        $this->assertTrue($read->available);
        $this->assertFalse($read->value, 'The new owner value must remain; the old token must be rejected.');
    }
}

/**
 * Decorator around a FlagSnapshotStore that counts acquireLease
 * calls. Delegates everything else to the inner store. The count is
 * read by the tests' bounded stop condition to guarantee the run
 * terminates even if the refresher is stuck in the acquire loop.
 *
 * This is a test-only class. The production store does not track its
 * own call counts; the decorator adds that without changing the
 * store.
 */
final class CountingFlagSnapshotStore implements FlagSnapshotStore
{
    public int $acquireAttempts = 0;

    public function __construct(
        private readonly FlagSnapshotStore $inner,
    ) {}

    public function acquireLease(string $leaseToken, int $ttlSeconds): bool
    {
        $this->acquireAttempts++;

        return $this->inner->acquireLease($leaseToken, $ttlSeconds);
    }

    public function renewLease(string $leaseToken, int $ttlSeconds): bool
    {
        return $this->inner->renewLease($leaseToken, $ttlSeconds);
    }

    public function releaseLease(string $leaseToken): void
    {
        $this->inner->releaseLease($leaseToken);
    }

    public function put(FlagSnapshot $snapshot, string $leaseToken): bool
    {
        return $this->inner->put($snapshot, $leaseToken);
    }

    public function current(string $key): FlagSnapshot
    {
        return $this->inner->current($key);
    }
}

/**
 * Fake FlagSource for the Redis refresher tests. Supports a refresh
 * delay and a takeover callable that fires at most once.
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

    public int $nextPollSeconds = 1;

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

    public function setTakeoverCallableOnce(callable $callable): void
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

        // The takeover callable fires exactly once.
        if ($this->takeoverCallable !== null) {
            ($this->takeoverCallable)();
            $this->takeoverCallable = null;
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

    public function nextPollSeconds(): int
    {
        return $this->nextPollSeconds;
    }
}
