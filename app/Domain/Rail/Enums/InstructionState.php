<?php

declare(strict_types=1);

namespace Domain\Rail\Enums;

enum InstructionState: string
{
    case PENDING = 'PENDING';
    case SUBMITTING = 'SUBMITTING';
    case SUBMITTED = 'SUBMITTED';
    case UNKNOWN = 'UNKNOWN';
    case CONFIRMED_SUCCESS = 'CONFIRMED_SUCCESS';
    case CONFIRMED_FAILURE = 'CONFIRMED_FAILURE';
    case EXCEPTION = 'EXCEPTION';
}
