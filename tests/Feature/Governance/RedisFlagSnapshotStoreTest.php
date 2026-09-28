<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\DTO\FlagSnapshot;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Infrastructure\Governance\RedisFlagSnapshotStore;
use Tests\TestCase;
use Throwable;

/**
 * Integration tests for RedisFlagSnapshotStore against a real Redis.
 *
 * No FLUSHDB. Each test uses a unique key prefix and deletes only the
 * keys it created. Locally, if Redis is not reachable, the tests
 * skip. In CI the Redis service is mandatory and the build fails if
 * these tests skip.
 */
final class RedisFlagSnapshotStoreTest extends TestCase
{
    private Connection $redis;

    private string $prefix;

    private string $snapshotKey;

    private string $leaseKey;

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

        $this->prefix = 'test:governance:'.Str::uuid()->toString().':';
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

    public function test_acquire_lease_succeeds_when_no_lease_held(): void
    {
        $this->assertTrue($this->store()->acquireLease('tok-a', 30));
    }

    public function test_acquire_lease_fails_when_another_holder_owns_it(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));
        $this->assertFalse($store->acquireLease('tok-b', 30));
    }

    public function test_renew_lease_extends_ttl_when_held(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $this->redis->command('expire', [$this->leaseKey, 5]);

        $this->assertTrue($store->renewLease('tok-a', 60));

        $ttl = (int) $this->redis->command('ttl', [$this->leaseKey]);
        $this->assertGreaterThan(30, $ttl);
    }

    public function test_renew_lease_fails_when_not_held(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));
        $this->assertFalse($store->renewLease('tok-b', 30));
    }

    public function test_release_lease_removes_key_when_held(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));
        $store->releaseLease('tok-a');

        $this->assertNull($this->redis->command('get', [$this->leaseKey]));
    }

    public function test_release_lease_does_nothing_when_not_held(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));
        $store->releaseLease('tok-b');

        $this->assertSame('tok-a', $this->redis->command('get', [$this->leaseKey]));
    }

    public function test_put_writes_snapshot_when_lease_held(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $snapshot = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            available: true,
        );

        $this->assertTrue($store->put($snapshot, 'tok-a'));

        $stored = $this->redis->command('hgetall', [$this->snapshotKey]);
        $this->assertIsArray($stored);
        $this->assertNotEmpty($stored);
    }

    public function test_put_rejects_when_lease_not_held(): void
    {
        $store = $this->store();

        $snapshot = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        $this->assertFalse($store->put($snapshot, 'tok-a'));
        $this->assertSame(0, (int) $this->redis->command('exists', [$this->snapshotKey]));
    }

    public function test_put_rejects_when_lease_was_taken_over_while_request_in_flight(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $this->redis->command('del', [$this->leaseKey]);
        $this->assertTrue($store->acquireLease('tok-b', 30));

        $snapshot = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        $this->assertFalse($store->put($snapshot, 'tok-a'));
        $this->assertSame(0, (int) $this->redis->command('exists', [$this->snapshotKey]));
    }

    public function test_current_returns_unavailable_when_key_missing(): void
    {
        $snapshot = $this->store()->current('furaia.money_writes_enabled');

        $this->assertFalse($snapshot->available);
        $this->assertSame('furaia.money_writes_enabled', $snapshot->key);
        $this->assertSame(0, $snapshot->refreshedAt->getTimestamp());
    }

    public function test_current_returns_stored_snapshot(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $written = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            available: true,
        );

        $this->assertTrue($store->put($written, 'tok-a'));

        $read = $store->current('furaia.money_writes_enabled');

        $this->assertTrue($read->available);
        $this->assertTrue($read->value);
        $this->assertSame('furaia.money_writes_enabled', $read->key);
        $this->assertSame($written->refreshedAt->getTimestamp(), $read->refreshedAt->getTimestamp());
    }

    public function test_current_returns_unavailable_when_value_is_malformed(): void
    {
        $this->redis->command('hset', [
            $this->snapshotKey,
            'value', 'not-a-bool',
            'available', 'yes',
            'refreshed_at', 'not-a-number',
            'key', 'furaia.money_writes_enabled',
        ]);

        $snapshot = $this->store()->current('furaia.money_writes_enabled');

        $this->assertFalse($snapshot->available);
    }

    public function test_current_returns_unavailable_when_available_is_zero(): void
    {
        $this->redis->command('hset', [
            $this->snapshotKey,
            'value', '1',
            'available', '0',
            'refreshed_at', (string) (new \DateTimeImmutable('now'))->getTimestamp(),
            'key', 'furaia.money_writes_enabled',
        ]);

        $snapshot = $this->store()->current('furaia.money_writes_enabled');

        $this->assertFalse($snapshot->available);
    }

    public function test_snapshot_round_trips_all_fields(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $written = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: false,
            refreshedAt: new \DateTimeImmutable('2026-06-15T12:34:56+00:00'),
            available: true,
        );

        $this->assertTrue($store->put($written, 'tok-a'));

        $read = $store->current('furaia.money_writes_enabled');

        $this->assertFalse($read->value);
        $this->assertTrue($read->available);
        $this->assertSame('furaia.money_writes_enabled', $read->key);
        $this->assertSame($written->refreshedAt->getTimestamp(), $read->refreshedAt->getTimestamp());
    }

    public function test_refreshed_at_is_stored_in_utc(): void
    {
        $store = $this->store();

        $this->assertTrue($store->acquireLease('tok-a', 30));

        $written = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-06-15T12:34:56+03:00'),
            available: true,
        );

        $this->assertTrue($store->put($written, 'tok-a'));

        $read = $store->current('furaia.money_writes_enabled');

        $this->assertSame(
            $written->refreshedAt->getTimestamp(),
            $read->refreshedAt->getTimestamp(),
        );
        $this->assertSame('UTC', $read->refreshedAt->getTimezone()->getName());
    }

    public function test_current_returns_unavailable_when_refreshed_at_is_out_of_range(): void
    {
        $this->redis->command('hset', [
            $this->snapshotKey,
            'value', '1',
            'available', '1',
            'refreshed_at', '999999999999999999999',
            'key', 'furaia.money_writes_enabled',
        ]);

        $snapshot = $this->store()->current('furaia.money_writes_enabled');

        $this->assertFalse($snapshot->available);
    }
}
