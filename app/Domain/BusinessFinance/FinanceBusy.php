<?php

declare(strict_types=1);

namespace Domain\BusinessFinance;

use Domain\Errors\DomainException;

final class FinanceBusy extends DomainException
{
    public function code(): string
    {
        return 'BUSINESS_FINANCE_BUSY';
    }

    public function httpStatus(): int
    {
        return 503;
    }

    public function retryable(): bool
    {
        return true;
    }
}
