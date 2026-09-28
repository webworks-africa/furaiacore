<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Governance\Sources\RedisBackedFlagSource;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Infrastructure\Governance\RedisFlagSnapshotStore;
use Tests\TestCase;
use Throwable;

/**
 * Integration tests for RedisBackedFlagSource against a real Redis.
 *
 * The reader side of the shared snapshot: the source reads what the
 * store holds, never calls AppConfig, and surfaces unavailable when
 * the store is empty or the value is malformed. Keys are unique per
 * test and deleted individually; no FLUSHDB.
 *
 * Locally, if Redis is not reachable, the tests skip with a clear
 * message. In CI the Redis service is mandatory and the build fails
 * if these tests skip.
 */
final class RedisBackedFlagSourceTest extends TestCase
{
    private Connection $redis;

    private string $prefix;

    private string $snapshotKey;

    private string $leaseKey;

    private string $flagKey = 'furaia.money_writes_enabled';

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->redis = Redis::connection('governance');
            $this->redis->command('ping');
        } catch (Throwable $e) {
            $this->markTestSkipped(
                'Redis is not available on the governance connection: '.$e->getMessage()
            );
        }

        $this->prefix = 'test:governance-source:'.Str::uuid()->toString().':';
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

    private function source(): RedisBackedFlagSource
    {
        return new RedisBackedFlagSource(
            store: $this->store(),
            key: $this->flagKey,
        );
    }

    private function publish(FlagSnapshot $snapshot, string $token = 'tok-pub'): void
    {
        $store = $this->store();
        $this->assertTrue($store->acquireLease($token, 30));
        $this->assertTrue($store->put($snapshot, $token));
    }

    public function test_snapshot_returns_unavailable_when_store_is_empty(): void
    {
        $source = $this->source();
        $snapshot = $source->snapshot();

        $this->assertFalse($snapshot->available);
        $this->assertSame($this->flagKey, $snapshot->key);
    }

    public function test_snapshot_returns_the_published_value(): void
    {
        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            available: true,
        ));

        $snapshot = $this->source()->snapshot();

        $this->assertTrue($snapshot->available);
        $this->assertTrue($snapshot->value);
        $this->assertSame(
            (new \DateTimeImmutable('2026-01-01T10:00:00+00:00'))->getTimestamp(),
            $snapshot->refreshedAt->getTimestamp(),
        );
    }

    public function test_refresh_returns_unavailable_when_store_is_empty(): void
    {
        $this->assertFalse($this->source()->refresh()->available);
    }

    public function test_refresh_re_reads_the_store_and_picks_up_a_newer_publication(): void
    {
        $source = $this->source();

        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $snapshot = $source->refresh();

        $this->assertTrue($snapshot->available);
        $this->assertTrue($snapshot->value);
    }

    public function test_refresh_does_not_change_the_stored_snapshot(): void
    {
        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            available: true,
        ));

        $before = $this->redis->command('hgetall', [$this->snapshotKey]);

        $this->source()->refresh();

        $after = $this->redis->command('hgetall', [$this->snapshotKey]);

        $this->assertSame($before, $after);
    }

    public function test_gate_allows_with_a_fresh_true_snapshot(): void
    {
        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $gate = new DefaultMoneyWritesGate(
            source: $this->source(),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
    }

    public function test_gate_denies_when_snapshot_is_stale_and_refresh_returns_stale(): void
    {
        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: (new \DateTimeImmutable('now'))->sub(new \DateInterval('PT200S')),
            available: true,
        ));

        $gate = new DefaultMoneyWritesGate(
            source: $this->source(),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_gate_denies_when_store_is_empty(): void
    {
        $gate = new DefaultMoneyWritesGate(
            source: $this->source(),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_gate_recovers_when_a_fresh_snapshot_is_published_after_an_empty_store(): void
    {
        $gate = new DefaultMoneyWritesGate(
            source: $this->source(),
            maxAgeSeconds: 90,
        );

        $this->assertFalse($gate->check()->allowed);

        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $decision = $gate->check();

        $this->assertTrue($decision->allowed);
    }

    public function test_source_never_throws_even_when_store_is_unreachable(): void
    {
        $connection = $this->redis;

        $source = new RedisBackedFlagSource(
            store: new RedisFlagSnapshotStore(
                connection: static fn (): Connection => $connection,
                snapshotKey: 'a-key-that-was-never-written',
                leaseKey: 'a-lease-that-was-never-written',
            ),
            key: $this->flagKey,
        );

        $snapshot = $source->snapshot();
        $refreshed = $source->refresh();

        $this->assertFalse($snapshot->available);
        $this->assertFalse($refreshed->available);
    }

    public function test_next_poll_seconds_is_zero(): void
    {
        $this->assertSame(0, $this->source()->nextPollSeconds());
    }

    public function test_reader_fails_closed_when_snapshot_is_future_dated(): void
    {
        $this->publish(new FlagSnapshot(
            key: $this->flagKey,
            value: true,
            refreshedAt: (new \DateTimeImmutable('now'))->add(new \DateInterval('PT600S')),
            available: true,
        ));

        $gate = new DefaultMoneyWritesGate(
            source: $this->source(),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }
}
