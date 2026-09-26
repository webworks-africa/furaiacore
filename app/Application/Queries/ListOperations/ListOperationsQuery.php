<?php

declare(strict_types=1);

namespace Application\Queries\ListOperations;

final readonly class ListOperationsQuery
{
    public function __construct(
        public string $tenantId,
        public ?string $cursor,
        public int $limit,
        public ?string $kind,
        public ?string $state,
    ) {}
}
