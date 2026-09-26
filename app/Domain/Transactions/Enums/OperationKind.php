<?php

declare(strict_types=1);

namespace Domain\Transactions\Enums;

enum OperationKind: string
{
    case INTERNAL_TRANSFER = 'INTERNAL_TRANSFER';
    case COLLECTION = 'COLLECTION';
    case PAYOUT = 'PAYOUT';
    case REVERSAL = 'REVERSAL';
    case ADJUSTMENT = 'ADJUSTMENT';
}
