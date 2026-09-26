<?php

declare(strict_types=1);

namespace Application\Commands\PostPayout;

final readonly class PostPayoutCommand
{
    /**
     * @param  array<string, mixed>  $destination
     */
    public function __construct(
        public string $principalId,
        public string $tenantId,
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
