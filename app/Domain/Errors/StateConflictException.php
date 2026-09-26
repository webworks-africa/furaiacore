<?php

declare(strict_types=1);

namespace Domain\Errors;

final class StateConflictException extends DomainException
{
    public function code(): string
    {
        return 'STATE_CONFLICT';
    }

    public function httpStatus(): int
    {
        return 409;
    }
}
