<?php

declare(strict_types=1);

namespace Domain\Identity\Services;

use Carbon\CarbonImmutable;
use Domain\Identity\Models\SandboxToken;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class IssueSandboxToken
{
    /**
     * @return array{token: string, id: string, expires_at: string}
     */
    public function issue(
        string $subjectKind,
        string $subjectId,
        string $tenantId,
        string $label,
        ?int $ttlHours = null,
        ?string $issuedBy = null,
    ): array {
        if (! $this->sandboxAllowed()) {
            throw new \RuntimeException('Sandbox auth is not enabled.');
        }

        if (! in_array($subjectKind, ['CUSTOMER', 'STAFF'], true)) {
            throw new \InvalidArgumentException('Invalid subject kind.');
        }

        $default = (int) config('sandbox.default_ttl_hours', 24);
        $max = (int) config('sandbox.max_ttl_hours', 72);

        $ttl = $ttlHours ?? $default;
        if ($ttl <= 0 || $ttl > $max) {
            throw new \InvalidArgumentException("Token lifetime must be between 1 and {$max} hours.");
        }

        $plaintext = bin2hex(random_bytes(32));
        $hash = hash('sha256', $plaintext);

        $expiresAt = CarbonImmutable::now('UTC')->addHours($ttl);

        DB::transaction(function () use (
            $hash,
            $subjectKind,
            $subjectId,
            $tenantId,
            $label,
            $expiresAt,
            $issuedBy,
        ): void {
            SandboxToken::create([
                'id' => Uuid::v7()->toRfc4122(),
                'token_hash' => $hash,
                'subject_kind' => $subjectKind,
                'subject_id' => $subjectId,
                'tenant_id' => $tenantId,
                'label' => $label,
                'issued_at' => CarbonImmutable::now('UTC'),
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'issued_by' => $issuedBy,
            ]);
        });

        return [
            'token' => $plaintext,
            'id' => $hash,
            'expires_at' => $expiresAt->format(DATE_ATOM),
        ];
    }

    private function sandboxAllowed(): bool
    {
        if ((bool) config('sandbox.enabled', false) !== true) {
            return false;
        }

        $productionName = (string) config('sandbox.production_environment_name', 'production');

        return app()->environment() !== $productionName;
    }
}
