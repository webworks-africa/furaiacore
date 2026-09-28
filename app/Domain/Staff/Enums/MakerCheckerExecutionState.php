<?php

declare(strict_types=1);

namespace Domain\Staff\Enums;

enum MakerCheckerExecutionState: string
{
    case PENDING = 'PENDING';
    case SUCCEEDED = 'SUCCEEDED';
    case FAILED = 'FAILED';
    case REJECTED_NOT_APPROVED = 'REJECTED_NOT_APPROVED';
}
