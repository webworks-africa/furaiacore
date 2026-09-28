<?php

declare(strict_types=1);

namespace Tests\Support;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Deterministic test double. Tests control the snapshot directly and
 * can make refresh() succeed, fail, or return a stale value.
 *
 * nextPollSeconds() returns the value the test configured, or 0 by
 * default, so tests that need to exercise the refresher's adherence
 * to the advised interval can set it explicitly.
 */
final class FakeFlagSource implements FlagSource
{
    private FlagSnapshot $snapshot;

    private bool $refreshShouldThrow = false;

    private ?FlagSnapshot $refreshResult = null;

    private int $nextPollSeconds = 0;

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
        if ($this->refreshShouldThrow) {
            throw new MoneyWritesGateUnavailableException;
        }

        if ($this->refreshResult !== null) {
            $this->snapshot = $this->refreshResult;

            return $this->snapshot;
        }

        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $this->snapshot->value,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        return $this->snapshot;
    }

    public function nextPollSeconds(): int
    {
        return $this->nextPollSeconds;
    }

    public function setNextPollSeconds(int $seconds): void
    {
        $this->nextPollSeconds = $seconds;
    }

    public function setFresh(bool $value): void
    {
        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );
        $this->refreshResult = null;
    }

    public function setStale(bool $value, int $ageSeconds): void
    {
        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: (new \DateTimeImmutable('now'))->sub(new \DateInterval('PT'.$ageSeconds.'S')),
            available: true,
        );
        $this->refreshResult = null;
    }

    public function setUnavailable(): void
    {
        $this->snapshot = FlagSnapshot::unavailable($this->key);
        $this->refreshResult = null;
    }

    public function failRefresh(): void
    {
        $this->refreshShouldThrow = true;
        $this->refreshResult = null;
    }

    public function allowRefresh(): void
    {
        $this->refreshShouldThrow = false;
    }

    public function refreshWillReturn(bool $value, int $ageSeconds = 0): void
    {
        $this->refreshShouldThrow = false;
        $this->refreshResult = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: (new \DateTimeImmutable('now'))->sub(new \DateInterval('PT'.$ageSeconds.'S')),
            available: true,
        );
    }

    public function refreshWillReturnUnavailable(): void
    {
        $this->refreshShouldThrow = false;
        $this->refreshResult = FlagSnapshot::unavailable($this->key);
    }
}
