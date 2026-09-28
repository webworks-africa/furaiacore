<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;
use Infrastructure\Governance\GovernanceRefresher;
use Tests\Support\FakeLogger;
use Tests\TestCase;
use Throwable;

/**
 * Unit-level tests for the refresher loop.
 *
 * Stop conditions
 * ---------------
 * Every run() call passes a shouldStop callable bounded by at least
 * two independent limits: a refresh-cycle count and an
 * acquire-attempt count. Tests that assert on the total sleep the
 * refresher chose also pass the RecordingSleeper with an
 * expected-total-seconds value; the stop condition fires once the
 * accumulated recorded durations reach that total. The FakeLogger's
 * record limit is the final backstop against an unexpected spin.
 *
 * Sleep totals
 * ------------
 * The refresher delivers a chosen interval in slices sized to allow
 * lease renewal between them (leaseTtlSeconds / 3, minimum 1). Tests
 * assert on the sum of the recorded slice durations, which equals the
 * total interval the refresher chose, regardless of slice size.
 *
 * Lease tokens
 * ------------
 * The refresher generates a fresh lease token on every acquisition.
 * The tests assert that a token from a previous holding period is
 * never used for another publication.
 */
final class GovernanceRefresherTest extends TestCase
{
    private FakeLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = new FakeLogger;
        Log::swap($this->logger);
    }

    /**
     * @param  callable(int): void|null  $sleeper
     */
    private function makeRefresher(
        FlagSource $source,
        FlagSnapshotStore $store,
        int $leaseTtlSeconds = 90,
        int $reacquireBackoffSeconds = 1,
        int $minPollSeconds = 30,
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

    /**
     * @return callable(): bool
     */
    private function boundedStop(
        FakeRefresherSource $source,
        FakeGovernanceStore $store,
        int $maxRefreshCycles = 5,
        int $maxAcquireAttempts = 20,
        ?RecordingSleeper $sleeper = null,
        int $expectedTotalSleepSeconds = 0,
    ): callable {
        return function () use (
            $source,
            $store,
            $maxRefreshCycles,
            $maxAcquireAttempts,
            $sleeper,
            $expectedTotalSleepSeconds,
        ): bool {
            if ($source->refreshCount >= $maxRefreshCycles) {
                return true;
            }

            if ($store->acquireAttempts >= $maxAcquireAttempts) {
                return true;
            }

            if (
                $sleeper !== null
                && $expectedTotalSleepSeconds > 0
                && array_sum($sleeper->durations) >= $expectedTotalSleepSeconds
            ) {
                return true;
            }

            return false;
        };
    }

    public function test_refresher_validates_configuration_at_startup(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 0,
            sleeper: new RecordingSleeper,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'governance.refresher.lease_ttl_seconds must be greater than 0.'
        );

        $refresher->run(shouldStop: fn (): bool => true);
    }

    public function test_refresher_refuses_to_start_when_lease_is_shorter_than_the_maximum_refresh(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            leaseTtlSeconds: 60,
            sleeper: new RecordingSleeper,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/must exceed the maximum total refresh duration/');

        $refresher->run(shouldStop: fn (): bool => true);
    }

    public function test_refresher_refuses_to_start_when_min_poll_seconds_is_zero(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            minPollSeconds: 0,
            sleeper: new RecordingSleeper,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'governance.appconfig.min_poll_seconds must be at least 1.'
        );

        $refresher->run(shouldStop: fn (): bool => true);
    }

    public function test_refresher_publishes_a_fresh_snapshot_on_first_successful_refresh(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $refresher = $this->makeRefresher($source, $store, sleeper: new RecordingSleeper);

        $refresher->run(shouldStop: $this->boundedStop($source, $store, maxRefreshCycles: 1));

        $this->assertCount(1, $store->successfulPuts);
        $this->assertTrue($store->successfulPuts[0]->value);
    }

    public function test_refresher_does_not_publish_on_upstream_failure(): void
    {
        $sleeper = new RecordingSleeper;
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueThrow(new MoneyWritesGateUnavailableException);

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            reacquireBackoffSeconds: 1,
            sleeper: $sleeper,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 2,
        ));

        $this->assertCount(0, $store->successfulPuts);
        $this->assertNotEmpty($sleeper->durations, 'The refresher must have slept for backoff.');
    }

    public function test_refresher_publishes_advancing_freshness_on_unchanged_response(): void
    {
        $sleeper = new RecordingSleeper;
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $t2 = new \DateTimeImmutable('2026-01-01T10:00:30+00:00');

        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: $t1,
            available: true,
        ));
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: $t2,
            available: true,
        ));

        $refresher = $this->makeRefresher($source, $store, sleeper: $sleeper);

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 2,
        ));

        $this->assertCount(2, $store->successfulPuts);
        $this->assertSame($t1->getTimestamp(), $store->successfulPuts[0]->refreshedAt->getTimestamp());
        $this->assertSame($t2->getTimestamp(), $store->successfulPuts[1]->refreshedAt->getTimestamp());
    }

    public function test_refresher_does_not_publish_an_unavailable_snapshot_and_lets_the_previous_age_out(): void
    {
        $sleeper = new RecordingSleeper;
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $valid = new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            available: true,
        );
        $source->queueSnapshot($valid);
        $source->queueSnapshot(FlagSnapshot::unavailable('furaia.money_writes_enabled'));

        $refresher = $this->makeRefresher($source, $store, sleeper: $sleeper);

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 2,
        ));

        $this->assertCount(1, $store->successfulPuts);
        $this->assertSame($valid->refreshedAt->getTimestamp(), $store->successfulPuts[0]->refreshedAt->getTimestamp());

        $current = $store->current('furaia.money_writes_enabled');
        $this->assertTrue($current->available);
        $this->assertSame($valid->refreshedAt->getTimestamp(), $current->refreshedAt->getTimestamp());

        $this->assertTrue(
            $this->logger->hasRecorded('info', 'governance.refresher.skipped_unavailable'),
            'The refresher must log that it skipped an unavailable snapshot.',
        );
    }

    public function test_refresher_releases_lease_on_graceful_stop(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $refresher = $this->makeRefresher($source, $store, sleeper: new RecordingSleeper);

        $refresher->run(shouldStop: $this->boundedStop($source, $store, maxRefreshCycles: 1));

        $this->assertTrue($store->released);
    }

    public function test_refresher_generates_a_new_token_on_reacquisition_and_never_reuses_the_old_one(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));

        $store->takeoverOnNextPutThenRelease = true;

        $refresher = $this->makeRefresher($source, $store, sleeper: new RecordingSleeper);

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 2,
            maxAcquireAttempts: 20,
        ));

        $this->assertGreaterThanOrEqual(1, count($store->rejectedPuts));
        $this->assertGreaterThanOrEqual(1, count($store->successfulPuts));

        $this->assertGreaterThanOrEqual(2, count($store->acquiredTokens));
        $firstToken = $store->acquiredTokens[0];
        $secondToken = $store->acquiredTokens[1];

        $this->assertNotSame(
            $firstToken,
            $secondToken,
            'The refresher must generate a new lease token after reacquisition.',
        );

        $firstRejectionIndex = null;

        foreach ($store->allPuts as $i => $put) {
            if ($put['token'] === $firstToken && $put['accepted'] === false) {
                $firstRejectionIndex = $i;

                break;
            }
        }

        $this->assertNotNull($firstRejectionIndex, 'The first token must have a rejected put.');

        foreach ($store->allPuts as $i => $put) {
            if ($i > $firstRejectionIndex && $put['token'] === $firstToken && $put['accepted'] === true) {
                $this->fail('The old token was used for a successful put after being rejected.');
            }
        }

        foreach ($store->allPuts as $i => $put) {
            if ($i > $firstRejectionIndex && $put['accepted'] === true) {
                $this->assertSame(
                    $secondToken,
                    $put['token'],
                    'Only the new token may publish after the takeover.',
                );
            }
        }
    }

    public function test_refresher_uses_the_advised_interval_when_it_exceeds_the_freshness_bound(): void
    {
        $sleeper = new RecordingSleeper;
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));
        $source->setNextPollSeconds(120);

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            minPollSeconds: 30,
            freshnessBoundSeconds: 90,
            sleeper: $sleeper,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 5,
            maxAcquireAttempts: 20,
            sleeper: $sleeper,
            expectedTotalSleepSeconds: 120,
        ));

        // The refresher delivers the 120-second interval in slices of
        // leaseTtlSeconds / 3 = 30 seconds, renewing the lease between
        // them. The total is 120.
        $this->assertSame(120, array_sum($sleeper->durations));

        $this->assertTrue(
            $this->logger->hasRecorded(
                'critical',
                'governance.refresher.advised_interval_exceeds_freshness',
                [
                    'advised_seconds' => 120,
                    'freshness_bound_seconds' => 90,
                ],
            ),
            'The refresher must log a critical event when the advised interval exceeds the freshness bound.',
        );
    }

    public function test_refresher_uses_the_configured_minimum_when_advised_is_zero(): void
    {
        $sleeper = new RecordingSleeper;
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;
        $source->queueSnapshot(new FlagSnapshot(
            key: 'furaia.money_writes_enabled',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        ));
        $source->setNextPollSeconds(0);

        $refresher = $this->makeRefresher(
            source: $source,
            store: $store,
            minPollSeconds: 30,
            sleeper: $sleeper,
        );

        $refresher->run(shouldStop: $this->boundedStop(
            source: $source,
            store: $store,
            maxRefreshCycles: 5,
            maxAcquireAttempts: 20,
            sleeper: $sleeper,
            expectedTotalSleepSeconds: 30,
        ));

        $this->assertSame(30, array_sum($sleeper->durations));

        $this->assertEmpty(
            $this->logger->recordsFor('critical'),
            'No critical event should be logged when the advised interval is within the freshness bound.',
        );
    }

    public function test_refresher_stops_when_stop_signal_is_observed_immediately(): void
    {
        $store = new FakeGovernanceStore;
        $source = new FakeRefresherSource;

        $refresher = $this->makeRefresher($source, $store, sleeper: new RecordingSleeper);

        $refresher->run(shouldStop: fn (): bool => true);

        $this->assertCount(0, $store->successfulPuts);
        $this->assertFalse($store->released);
    }
}

/**
 * Records every sleep duration requested through the injected sleeper.
 */
final class RecordingSleeper
{
    /** @var list<int> */
    public array $durations = [];

    public function __invoke(int $seconds): void
    {
        $this->durations[] = $seconds;
    }
}

/**
 * Fake FlagSource for the refresher unit tests.
 */
final class FakeRefresherSource implements FlagSource
{
    /** @var list<FlagSnapshot> */
    private array $snapshots = [];

    /** @var list<Throwable|null> */
    private array $throws = [];

    public int $refreshCount = 0;

    private int $nextPollSecondsValue = 0;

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

    public function setNextPollSeconds(int $seconds): void
    {
        $this->nextPollSecondsValue = $seconds;
    }

    public function snapshot(): FlagSnapshot
    {
        return $this->snapshots[0] ?? FlagSnapshot::unavailable('furaia.money_writes_enabled');
    }

    public function refresh(): FlagSnapshot
    {
        $this->refreshCount++;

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
        return $this->nextPollSecondsValue;
    }
}

/**
 * Fake FlagSnapshotStore for the refresher unit tests.
 */
final class FakeGovernanceStore implements FlagSnapshotStore
{
    /** @var list<FlagSnapshot> */
    public array $successfulPuts = [];

    /** @var list<array{token: string, snapshot: FlagSnapshot, accepted: bool}> */
    public array $allPuts = [];

    /** @var list<FlagSnapshot> */
    public array $rejectedPuts = [];

    /** @var list<string> */
    public array $acquiredTokens = [];

    /** @var list<string> */
    public array $publisherTokens = [];

    public bool $released = false;

    public int $acquireAttempts = 0;

    public bool $takeoverOnNextPutThenRelease = false;

    private ?string $heldToken = null;

    public function acquireLease(string $leaseToken, int $ttlSeconds): bool
    {
        $this->acquireAttempts++;

        if ($this->heldToken !== null && $this->heldToken !== $leaseToken) {
            return false;
        }

        $this->heldToken = $leaseToken;
        $this->acquiredTokens[] = $leaseToken;

        return true;
    }

    public function renewLease(string $leaseToken, int $ttlSeconds): bool
    {
        return $this->heldToken === $leaseToken;
    }

    public function releaseLease(string $leaseToken): void
    {
        if ($this->heldToken === $leaseToken) {
            $this->heldToken = null;
        }

        $this->released = true;
    }

    public function put(FlagSnapshot $snapshot, string $leaseToken): bool
    {
        if ($this->takeoverOnNextPutThenRelease) {
            $this->takeoverOnNextPutThenRelease = false;
            $this->heldToken = 'takeover-holder-'.bin2hex(random_bytes(4));

            $this->allPuts[] = ['token' => $leaseToken, 'snapshot' => $snapshot, 'accepted' => false];
            $this->rejectedPuts[] = $snapshot;

            $this->heldToken = null;

            return false;
        }

        if ($this->heldToken !== $leaseToken) {
            $this->allPuts[] = ['token' => $leaseToken, 'snapshot' => $snapshot, 'accepted' => false];
            $this->rejectedPuts[] = $snapshot;

            return false;
        }

        $this->allPuts[] = ['token' => $leaseToken, 'snapshot' => $snapshot, 'accepted' => true];
        $this->successfulPuts[] = $snapshot;
        $this->publisherTokens[] = $leaseToken;

        return true;
    }

    public function current(string $key): FlagSnapshot
    {
        return $this->successfulPuts !== []
            ? $this->successfulPuts[array_key_last($this->successfulPuts)]
            : FlagSnapshot::unavailable($key);
    }
}
