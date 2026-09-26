<?php

declare(strict_types=1);

namespace Domain\Ledger\Enums;

enum JournalStatus: string
{
    case DRAFT = 'DRAFT';
    case POSTED = 'POSTED';
}
