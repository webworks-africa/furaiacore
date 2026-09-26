<?php

declare(strict_types=1);

namespace Domain\Accounts\Enums;

enum AccountState: string
{
    case OPEN = 'OPEN';
    case FROZEN = 'FROZEN';
    case CLOSED = 'CLOSED';
}
