<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Carbon\CarbonImmutable;
use Domain\Staff\Models\StaffCredential;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class IssueStaffCredential
{
    /**
     * @return array{token: string, id: string, expires_at: string}
     */
    public function issue(
        string $staffUserId,
        string $label,
        int $ttlHours = 8,
    ): array {
        $plaintext = bin2hex(random_bytes(32));
        $hash = hash('sha256', $plaintext);
        $expiresAt = CarbonImmutable::now('UTC')->addHours($ttlHours);

        DB::transaction(function () use ($staffUserId, $hash, $label, $expiresAt): void {
            StaffCredential::create([
                'id' => Uuid::v7()->toRfc4122(),
                'staff_user_id' => $staffUserId,
                'token_hash' => $hash,
                'label' => $label,
                'issued_at' => CarbonImmutable::now('UTC'),
                'expires_at' => $expiresAt,
                'revoked_at' => null,
            ]);
        });

        return [
            'token' => $plaintext,
            'id' => $hash,
            'expires_at' => $expiresAt->format(DATE_ATOM),
        ];
    }
}
