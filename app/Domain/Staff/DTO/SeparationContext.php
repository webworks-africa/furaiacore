<?php

declare(strict_types=1);

namespace Domain\Staff\DTO;

final readonly class SeparationContext
{
    /**
     * @param  list<string>  $priorActorIds
     */
    public function __construct(
        public ?string $proposerId = null,
        public array $priorActorIds = [],
    ) {}
}
