<?php

declare(strict_types=1);

namespace Domain\Identity\Services;

use Domain\Identity\Models\SandboxToken;
use Domain\Identity\ValueObjects\SandboxPrincipal;

final class ResolveSandboxToken
{
    public function resolve(string $plaintext): ?SandboxPrincipal
    {
        if ($plaintext === '') {
            return null;
        }

        $hash = hash('sha256', $plaintext);

        /** @var SandboxToken|null $token */
        $token = SandboxToken::query()
            ->where('token_hash', $hash)
            ->first();

        if ($token === null || $token->label === SandboxToken::PORTAL_CHALLENGE_LABEL) {
            return null;
        }

        if (! $token->isActive(now())) {
            return null;
        }

        return new SandboxPrincipal(
            subjectKind: $token->subject_kind,
            subjectId: $token->subject_id,
            tenantId: $token->tenant_id,
        );
    }
}
