<?php

declare(strict_types=1);

namespace Application\Queries\GetOperation;

use Domain\Identity\ValueObjects\SandboxPrincipal;

final readonly class GetOperationQuery
{
    public function __construct(
        public SandboxPrincipal $principal,
        public string $operationId,
    ) {}
}
