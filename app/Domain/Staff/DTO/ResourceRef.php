<?php

declare(strict_types=1);

namespace Domain\Staff\DTO;

final readonly class ResourceRef
{
    public function __construct(
        public string $resourceKind,
        public ?string $resourceId,
        public string $tenantId,
        public string $legalEntityId,
    ) {}
}
