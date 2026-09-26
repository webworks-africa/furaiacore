<?php

declare(strict_types=1);

namespace Domain\Errors;

final class IdempotencyConflictException extends DomainException
{
    public function code(): string
    {
        return 'IDEMPOTENCY_CONFLICT';
    }

    public function httpStatus(): int
    {
        return 409;
    }
}
