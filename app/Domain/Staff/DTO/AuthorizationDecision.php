<?php

declare(strict_types=1);

namespace Domain\Staff\DTO;

final readonly class AuthorizationDecision
{
    private function __construct(
        public bool $allowed,
        public string $reason,
    ) {}

    public static function allow(): self
    {
        return new self(true, 'ALLOWED');
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
