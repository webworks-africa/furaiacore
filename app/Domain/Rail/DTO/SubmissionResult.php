<?php

declare(strict_types=1);

namespace Domain\Rail\DTO;

use Domain\Rail\Enums\RailResultState;

final readonly class SubmissionResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public RailResultState $state,
        public ?string $providerReference,
        public ?string $providerState,
        public ?string $reasonCode,
        public array $raw,
    ) {}
}
