<?php

declare(strict_types=1);

namespace Domain\BusinessFinance;

use Domain\Errors\DomainException;

final class InvalidFinanceInput extends DomainException
{
    public function code(): string
    {
        return 'BUSINESS_FINANCE_INVALID_INPUT';
    }
}
