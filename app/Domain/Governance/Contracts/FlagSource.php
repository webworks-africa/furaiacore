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
}
