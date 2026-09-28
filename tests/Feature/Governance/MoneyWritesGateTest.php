<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\DTO\GateDecision;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class MoneyWritesGateTest extends TestCase
{
    private FakeFlagSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = new FakeFlagSource;
    }

    private function gate(int $maxAgeSeconds = 90): DefaultMoneyWritesGate
    {
        return new DefaultMoneyWritesGate(
            source: $this->source,
            maxAgeSeconds: $maxAgeSeconds,
        );
    }

    public function test_fresh_true_allows(): void
    {
        $this->source->setFresh(true);

        $decision = $this->gate()->check();

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
        $this->assertTrue($decision->available);
    }

    public function test_fresh_false_denies_with_disabled(): void
    {
        $this->source->setFresh(false);

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
        $this->assertTrue($decision->available);
    }

    public function test_stale_true_with_successful_refresh_allows(): void
    {
        // Snapshot is stale, but refresh returns a fresh true.
        $this->source->setStale(true, 120);
        $this->source->refreshWillReturn(true, 0);

        $decision = $this->gate()->check();

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
    }

    public function test_stale_false_with_successful_refresh_denies_with_disabled(): void
    {
        $this->source->setStale(false, 120);
        $this->source->refreshWillReturn(false, 0);

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
    }

    public function test_stale_true_with_failed_refresh_denies_with_unavailable(): void
    {
        $this->source->setStale(true, 120);
        $this->source->failRefresh();

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
        $this->assertFalse($decision->available);
    }

    public function test_stale_true_with_refresh_returning_still_stale_denies(): void
    {
        $this->source->setStale(true, 200);
        // Refresh returns a value that is itself already too old.
        $this->source->refreshWillReturn(true, 150);

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_missing_snapshot_with_failed_refresh_denies_with_unavailable(): void
    {
        $this->source->setUnavailable();
        $this->source->failRefresh();

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_missing_snapshot_with_successful_refresh_allows(): void
    {
        $this->source->setUnavailable();
        $this->source->refreshWillReturn(true, 0);

        $decision = $this->gate()->check();

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
    }

    public function test_missing_snapshot_with_successful_refresh_false_denies_with_disabled(): void
    {
        $this->source->setUnavailable();
        $this->source->refreshWillReturn(false, 0);

        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
    }

    public function test_boundary_age_equal_to_max_age_is_fresh(): void
    {
        // Exactly at the boundary: 90 == 90, still allowed.
        $this->source->setStale(true, 90);

        $decision = $this->gate(90)->check();

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
    }

    public function test_age_one_second_beyond_max_age_is_stale(): void
    {
        // 91 > 90, so it must trigger refresh. Refresh returns fresh true.
        $this->source->setStale(true, 91);
        $this->source->refreshWillReturn(true, 0);

        $decision = $this->gate(90)->check();

        $this->assertTrue($decision->allowed);
    }

    public function test_age_beyond_max_age_with_no_refresh_value_denies(): void
    {
        $this->source->setStale(true, 91);
        $this->source->refreshWillReturnUnavailable();

        $decision = $this->gate(90)->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_flag_snapshot_unavailable_factory(): void
    {
        $snapshot = FlagSnapshot::unavailable('test.flag');

        $this->assertFalse($snapshot->available);
        $this->assertSame('test.flag', $snapshot->key);
        $this->assertSame(0, $snapshot->refreshedAt->getTimestamp());
    }

    public function test_gate_decision_allow_factory(): void
    {
        $snapshot = new FlagSnapshot(
            key: 'k',
            value: true,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        $decision = GateDecision::allow($snapshot, 1);

        $this->assertTrue($decision->allowed);
        $this->assertSame('MONEY_WRITES_ENABLED', $decision->code);
        $this->assertSame(1, $decision->snapshotAge);
    }

    public function test_gate_decision_unavailable_factory(): void
    {
        $decision = GateDecision::unavailable(null, null);

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
        $this->assertNull($decision->snapshot);
    }

    public function test_refresh_exception_is_not_propagated_from_gate(): void
    {
        $this->source->setStale(true, 120);
        $this->source->failRefresh();

        // The gate must return a decision, not throw.
        $decision = $this->gate()->check();

        $this->assertFalse($decision->allowed);
    }

    public function test_gate_uses_injected_max_age_not_config_default(): void
    {
        // Age 30. With maxAge=10 the snapshot is stale and refresh runs.
        $this->source->setStale(true, 30);
        $this->source->refreshWillReturn(false, 0);

        $decision = $this->gate(10)->check();

        // Refresh returned false, so we get MONEY_WRITES_DISABLED,
        // proving the gate did consult the tighter max age.
        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
    }

    public function test_gate_fails_closed_when_source_throws_a_raw_exception(): void
    {
        // A FlagSource that throws a non-MoneyWritesGateUnavailableException
        // is a contract violation. The gate must still fail closed.
        // This is the safety net that saved the C3 adapter when its
        // retry path propagated a raw AwsException. Do not narrow the
        // catch to MoneyWritesGateUnavailableException without a test
        // that replaces this one.
        $source = new class implements FlagSource
        {
            public function snapshot(): FlagSnapshot
            {
                return FlagSnapshot::unavailable('furaia.money_writes_enabled');
            }

            public function refresh(): FlagSnapshot
            {
                throw new \RuntimeException('raw exception, not wrapped');
            }

            public function nextPollSeconds(): int
            {
                return 0;
            }
        };

        $gate = new DefaultMoneyWritesGate(
            source: $source,
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }
}
