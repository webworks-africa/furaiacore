<?php

declare(strict_types=1);

namespace Domain\Errors;

final class InsufficientFundsException extends DomainException
{
    public function code(): string
    {
        return 'INSUFFICIENT_AVAILABLE_FUNDS';
    }

    public function httpStatus(): int
    {
        return 422;
    }
}
