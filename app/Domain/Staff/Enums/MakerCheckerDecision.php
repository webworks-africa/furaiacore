<?php

declare(strict_types=1);

namespace Domain\Staff\Enums;

enum MakerCheckerDecision: string
{
    case APPROVED = 'APPROVED';
    case REJECTED = 'REJECTED';
    case CANCELLED = 'CANCELLED';
}
