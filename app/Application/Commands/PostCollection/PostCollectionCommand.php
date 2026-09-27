<?php

declare(strict_types=1);

namespace Application\Commands\PostCollection;

use Domain\Identity\ValueObjects\SandboxPrincipal;

final readonly class PostCollectionCommand
{
    public function __construct(
        public SandboxPrincipal $principal,
        public string $legalEntityId,
        public string $destinationAccountId,
        public string $currency,
        public int $amountMinor,
        public string $payerReference,
        public string $businessReference,
        public string $idempotencyKey,
        public string $idempotencyFingerprint,
    ) {}
}
