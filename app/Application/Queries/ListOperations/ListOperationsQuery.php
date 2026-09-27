<?php

declare(strict_types=1);

namespace Application\Queries\ListOperations;

use Domain\Identity\ValueObjects\SandboxPrincipal;

final readonly class ListOperationsQuery
{
    public function __construct(
        public SandboxPrincipal $principal,
        public ?string $cursor,
        public int $limit,
        public ?string $kind,
        public ?string $state,
    ) {}
}
