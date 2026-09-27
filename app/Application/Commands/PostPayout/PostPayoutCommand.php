<?php

declare(strict_types=1);

namespace Application\Commands\PostPayout;

use Domain\Identity\ValueObjects\SandboxPrincipal;

final readonly class PostPayoutCommand
{
    /**
     * @param  array<string, mixed>  $destination
     */
    public function __construct(
        public SandboxPrincipal $principal,
        public string $legalEntityId,
        public string $sourceAccountId,
        public string $currency,
        public int $amountMinor,
        public string $beneficiaryReference,
        public string $businessReference,
        public array $destination,
        public string $idempotencyKey,
        public string $idempotencyFingerprint,
    ) {}
}
