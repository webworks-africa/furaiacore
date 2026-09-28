<?php

declare(strict_types=1);

namespace Domain\Staff\Enums;

enum MakerCheckerState: string
{
    case PROPOSED = 'PROPOSED';
    case APPROVED = 'APPROVED';
    case REJECTED = 'REJECTED';
    case CANCELLED = 'CANCELLED';
    case EXPIRED = 'EXPIRED';

    public function isTerminal(): bool
    {
        return $this !== self::PROPOSED;
    }
}
