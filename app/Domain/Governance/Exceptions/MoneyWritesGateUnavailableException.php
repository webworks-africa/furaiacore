<?php

declare(strict_types=1);

namespace Domain\Governance\Exceptions;

use Domain\Errors\DomainException;

/**
 * Raised when the gate cannot obtain a fresh, valid flag value: the
 * snapshot is missing, its age exceeds the configured maximum, or the
 * synchronous refresh failed.
 *
 * Maps to HTTP 503 with stable code MONEY_WRITES_GATE_UNAVAILABLE.
 * Fail-closed: a cached true whose age exceeds the maximum is not
 * authorization.
 */
final class MoneyWritesGateUnavailableException extends DomainException
{
    public function code(): string
    {
        return 'MONEY_WRITES_GATE_UNAVAILABLE';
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
        return 'Money-writes governance gate is unavailable.';
    }
}
