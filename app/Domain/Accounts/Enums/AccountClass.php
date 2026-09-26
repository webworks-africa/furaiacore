<?php

declare(strict_types=1);

namespace Domain\Accounts\Enums;

enum AccountClass: string
{
    case ASSET = 'ASSET';
    case LIABILITY = 'LIABILITY';
    case REVENUE = 'REVENUE';
    case EXPENSE = 'EXPENSE';
    case EQUITY = 'EQUITY';

    public function normalSide(): Side
    {
        return match ($this) {
            self::ASSET, self::EXPENSE => Side::DEBIT,
            self::LIABILITY, self::REVENUE, self::EQUITY => Side::CREDIT,
        };
    }
}
