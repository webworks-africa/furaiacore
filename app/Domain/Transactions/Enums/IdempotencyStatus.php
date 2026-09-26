<?php

declare(strict_types=1);

namespace Domain\Transactions\Enums;

enum IdempotencyStatus: string
{
    case PROCESSING = 'PROCESSING';
    case FINAL = 'FINAL';
}
