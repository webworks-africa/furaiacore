<?php

declare(strict_types=1);

namespace Domain\Accounts\Enums;

enum AccountOwnerKind: string
{
    case CUSTOMER = 'CUSTOMER';
    case BUSINESS = 'BUSINESS';
    case MERCHANT = 'MERCHANT';
    case SETTLEMENT = 'SETTLEMENT';
    case OPERATIONAL = 'OPERATIONAL';
    case SUSPENSE = 'SUSPENSE';
}
