<?php

declare(strict_types=1);

namespace Domain\Identity\Enums;

enum CustomerState: string
{
    case NOT_STARTED = 'NOT_STARTED';
    case EVIDENCE_PENDING = 'EVIDENCE_PENDING';
    case PROVIDER_PENDING = 'PROVIDER_PENDING';
    case REVIEW = 'REVIEW';
    case VERIFIED = 'VERIFIED';
    case REJECTED = 'REJECTED';
    case EXPIRED = 'EXPIRED';
    case SUSPENDED = 'SUSPENDED';
}
