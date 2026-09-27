<?php

declare(strict_types=1);

namespace Application\Commands\PostInternalTransfer;

use Domain\Identity\ValueObjects\SandboxPrincipal;

final readonly class PostInternalTransferCommand
{
    public function __construct(
        public SandboxPrincipal $principal,
        public string $legalEntityId,
        public string $sourceAccountId,
        public string $destinationAccountId,
        public string $currency,
        public int $amountMinor,
        public string $businessReference,
        public string $idempotencyKey,
        public string $idempotencyFingerprint,
    ) {}
}
