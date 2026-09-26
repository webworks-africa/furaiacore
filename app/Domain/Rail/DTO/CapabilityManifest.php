<?php

declare(strict_types=1);

namespace Domain\Rail\DTO;

final readonly class CapabilityManifest
{
    /**
     * @param  list<string>  $currencies
     * @param  list<string>  $directions
     */
    public function __construct(
        public string $providerId,
        public string $version,
        public bool $idempotentSubmit,
        public int $idempotencyRetentionHours,
        public bool $signedCallbacks,
        public string $callbackSignatureAlgorithm,
        public bool $hasInquiry,
        public int $maxTimeoutSeconds,
        public string $settlementFinality,
        public array $currencies,
        public array $directions,
    ) {}
}
