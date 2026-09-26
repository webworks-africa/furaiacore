<?php

declare(strict_types=1);

namespace Application\Queries\GetOperation;

final readonly class GetOperationQuery
{
    public function __construct(
        public string $tenantId,
        public string $operationId,
    ) {}
}
