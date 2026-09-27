<?php

declare(strict_types=1);

namespace Domain\Identity\ValueObjects;

final readonly class SandboxPrincipal
{
    public function __construct(
        public string $subjectKind,
        public string $subjectId,
        public string $tenantId,
    ) {
        if (! in_array($subjectKind, ['CUSTOMER', 'STAFF'], true)) {
            throw new \InvalidArgumentException('Invalid subject kind.');
        }
        if ($subjectId === '' || $tenantId === '') {
            throw new \InvalidArgumentException('subject_id and tenant_id are required.');
        }
    }

    public function isCustomer(): bool
    {
        return $this->subjectKind === 'CUSTOMER';
    }

    public function isStaff(): bool
    {
        return $this->subjectKind === 'STAFF';
    }
}
