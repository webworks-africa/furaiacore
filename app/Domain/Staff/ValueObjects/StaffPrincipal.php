<?php

declare(strict_types=1);

namespace Domain\Staff\ValueObjects;

final readonly class StaffPrincipal
{
    public function __construct(
        public string $staffUserId,
        public string $credentialId,
    ) {}

    public function id(): string
    {
        return $this->staffUserId;
    }
}
