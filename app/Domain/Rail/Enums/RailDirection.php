<?php

declare(strict_types=1);

namespace Domain\Rail\Enums;

enum RailDirection: string
{
    case IN = 'IN';
    case OUT = 'OUT';
}
