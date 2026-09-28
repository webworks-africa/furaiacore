<?php

declare(strict_types=1);

namespace Domain\Governance\Exceptions;

use Domain\Errors\DomainException;

/**
 * Raised when the money-writes flag is fresh and false.
 *
 * Maps to HTTP 503 with stable code MONEY_WRITES_DISABLED. Distinct
 * from MoneyWritesGateUnavailableException so the incident runbook can
 * tell "operations turned money writes off" apart from "the gate
 * cannot reach the flag source".
 */
final class MoneyWritesDisabledException extends DomainException
{
    public function code(): string
    {
        return 'MONEY_WRITES_DISABLED';
    }

    public function httpStatus(): int
    {
        return 503;
    }

    public function retryable(): bool
    {
        return true;
    }

    public function message(): string
    {
        return 'New money writes are currently disabled.';
    }
}
