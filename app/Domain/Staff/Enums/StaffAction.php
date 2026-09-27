<?php

declare(strict_types=1);

namespace Domain\Staff\Enums;

enum StaffAction: string
{
    case PROPOSE = 'PROPOSE';
    case APPROVE = 'APPROVE';
    case REJECT = 'REJECT';
    case RESOLVE = 'RESOLVE';
    case VIEW = 'VIEW';
    case VIEW_EVIDENCE = 'VIEW_EVIDENCE';
    case OVERRIDE = 'OVERRIDE';
    case ADJUST = 'ADJUST';
    case SUSPEND = 'SUSPEND';
    case EXPORT = 'EXPORT';
}
