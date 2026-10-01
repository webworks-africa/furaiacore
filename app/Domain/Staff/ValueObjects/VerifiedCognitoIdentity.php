<?php

declare(strict_types=1);

namespace Domain\Staff\ValueObjects;

/** A verified identity, never a business permission or a revocation assertion. */
final readonly class VerifiedCognitoIdentity
{
    public function __construct(
        public string $issuer,
        public string $subject,
        public string $tokenId,
        public string $originTokenId,
        public int $issuedAt,
        public int $expiresAt,
    ) {}
}
