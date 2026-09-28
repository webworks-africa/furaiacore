<?php

declare(strict_types=1);

namespace Domain\Governance\Sources;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Test and development source. Holds one snapshot in memory and
 * exposes setters to simulate fresh, stale, and unavailable states.
 *
 * Not used in production. Not registered as the default binding.
 *
 * nextPollSeconds() returns 0: this source has no upstream poll
 * interval. A caller that needs to exercise the refresher's adherence
 * to an advised interval uses FakeFlagSource, which exposes
 * setNextPollSeconds().
 */
final class InMemoryFlagSource implements FlagSource
{
    private FlagSnapshot $snapshot;

    public function __construct(
        private readonly string $key = 'furaia.money_writes_enabled',
    ) {
        $this->snapshot = FlagSnapshot::unavailable($this->key);
    }

    public function snapshot(): FlagSnapshot
    {
        return $this->snapshot;
    }

    public function refresh(): FlagSnapshot
    {
        if (! $this->snapshot->available) {
            throw new MoneyWritesGateUnavailableException;
        }

        $this->snapshot = new FlagSnapshot(
            key: $this->snapshot->key,
            value: $this->snapshot->value,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        return $this->snapshot;
    }

    public function nextPollSeconds(): int
    {
        return 0;
    }

    public function set(bool $value, ?\DateTimeImmutable $refreshedAt = null): void
    {
        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: $refreshedAt ?? new \DateTimeImmutable('now'),
            available: true,
        );
    }

    public function setUnavailable(): void
    {
        $this->snapshot = FlagSnapshot::unavailable($this->key);
    }

    public function setStale(bool $value, int $ageSeconds): void
    {
        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: (new \DateTimeImmutable('now'))->sub(new \DateInterval('PT'.$ageSeconds.'S')),
            available: true,
        );
    }
}
