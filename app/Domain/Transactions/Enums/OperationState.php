<?php

declare(strict_types=1);

namespace Domain\Transactions\Enums;

enum OperationState: string
{
    case RECEIVED = 'RECEIVED';
    case REJECTED = 'REJECTED';
    case RESERVED = 'RESERVED';
    case SUBMITTING = 'SUBMITTING';
    case SUBMITTED = 'SUBMITTED';
    case UNKNOWN = 'UNKNOWN';
    case SUCCEEDED = 'SUCCEEDED';
    case FAILED = 'FAILED';
    case EXCEPTION = 'EXCEPTION';
}
