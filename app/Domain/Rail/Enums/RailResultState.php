<?php

declare(strict_types=1);

namespace Domain\Rail\Enums;

enum RailResultState: string
{
    case ACCEPTED = 'ACCEPTED';
    case DEFINITIVE_REJECT = 'DEFINITIVE_REJECT';
    case UNKNOWN = 'UNKNOWN';
    case CONFIRMED_SUCCESS = 'CONFIRMED_SUCCESS';
    case CONFIRMED_FAILURE = 'CONFIRMED_FAILURE';
}
