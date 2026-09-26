<?php

declare(strict_types=1);

namespace Domain\Rail\DTO;

use Domain\Rail\Enums\RailDirection;

final readonly class Instruction
{
    /**
     * @param  array<string, mixed>  $destination
     */
    public function __construct(
        public string $operationId,
        public string $providerReference,
        public RailDirection $direction,
        public string $currency,
        public int $amountMinor,
        public int $feeMinor,
        public array $destination,
    ) {}
}
