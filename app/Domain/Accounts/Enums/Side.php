<?php

declare(strict_types=1);

namespace Domain\Accounts\Enums;

enum Side: string
{
    case DEBIT = 'DEBIT';
    case CREDIT = 'CREDIT';

    public function opposite(): self
    {
        return $this === self::DEBIT ? self::CREDIT : self::DEBIT;
    }
}
