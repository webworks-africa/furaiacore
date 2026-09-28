<?php

declare(strict_types=1);

namespace Domain\Governance\Contracts;

use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Source of a monetary flag's current value and the timestamp of the
 * last successful upstream refresh.
 *
 * Implementations must ensure that FlagSnapshot::refreshedAt represents
 * the moment the value was last fetched from the authoritative upstream
 * source, not the moment the local cache was read. A snapshot whose
 * refreshedAt is older than the caller's maximum age is not
 * authorization, even if its value is true.
 */
interface FlagSource
{
    /**
     * Return the last known snapshot without contacting the upstream
     * source. Never throws. If no snapshot has ever been obtained,
     * returns a snapshot with available = false and refreshedAt set to
     * the Unix epoch.
     */
    public function snapshot(): FlagSnapshot;

    /**
     * Attempt a synchronous refresh from the upstream source.
     * Returns the new snapshot on success.
     * Throws MoneyWritesGateUnavailableException on any failure to
     * obtain a fresh value.
     */
    public function refresh(): FlagSnapshot;

    /**
     * Return the interval in seconds that this source advises between
     * refresh attempts, or 0 if this source has no upstream advice.
     *
     * For AppConfigFlagSource this is the NextPollIntervalInSeconds
     * the upstream most recently advised. For ConfigFileFlagSource and
     * RedisBackedFlagSource it is 0; those sources have no upstream
     * poll interval and the caller applies its configured minimum.
     *
     * The caller is responsible for honoring the advice: it must not
     * poll earlier than this interval. If the advised interval cannot
     * maintain the caller's freshness bound, the caller logs a
     * critical alert and lets the snapshot age out rather than polling
     * earlier.
     */
    public function nextPollSeconds(): int;
}
