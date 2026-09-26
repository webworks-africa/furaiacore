<?php

declare(strict_types=1);

namespace Application\Commands\PostInternalTransfer;

final readonly class PostInternalTransferCommand
{
    public function __construct(
        public string $principalId,
        public string $tenantId,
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
