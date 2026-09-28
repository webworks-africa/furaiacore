<?php

declare(strict_types=1);

namespace Domain\Governance\Sources;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Local development source. Reads the flag value from config/governance.php
 * and treats it as freshly refreshed on every refresh() call.
 *
 * Not used in production. Not registered as the default binding in
 * staging or production environments.
 *
 * nextPollSeconds() returns 0 because this source has no upstream poll
 * interval. The caller applies its configured minimum.
 */
final class ConfigFileFlagSource implements FlagSource
{
    private FlagSnapshot $snapshot;

    public function __construct(
        private readonly string $key = 'furaia.money_writes_enabled',
    ) {
        $this->snapshot = $this->readFromConfig();
    }

    public function snapshot(): FlagSnapshot
    {
        return $this->snapshot;
    }

    public function refresh(): FlagSnapshot
    {
        $value = config('governance.money_writes_enabled');

        if (! is_bool($value)) {
            throw new MoneyWritesGateUnavailableException;
        }

        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );

        return $this->snapshot;
    }

    public function nextPollSeconds(): int
    {
        return 0;
    }

    private function readFromConfig(): FlagSnapshot
    {
        $value = config('governance.money_writes_enabled');

        if (! is_bool($value)) {
            return FlagSnapshot::unavailable($this->key);
        }

        return new FlagSnapshot(
            key: $this->key,
            value: $value,
            refreshedAt: new \DateTimeImmutable('now'),
            available: true,
        );
    }
}
