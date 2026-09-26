<?php

declare(strict_types=1);

namespace Domain\Transactions\Enums;

enum HoldState: string
{
    case ACTIVE = 'ACTIVE';
    case CAPTURED = 'CAPTURED';
    case RELEASED = 'RELEASED';
    case EXPIRED = 'EXPIRED';
}
