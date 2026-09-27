<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Staff\Models\StaffCredential;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\ValueObjects\StaffPrincipal;

final class ResolveStaffCredential
{
    public function resolve(string $plaintext): ?StaffPrincipal
    {
        if ($plaintext === '') {
            return null;
        }

        $hash = hash('sha256', $plaintext);

        /** @var StaffCredential|null $credential */
        $credential = StaffCredential::query()
            ->where('token_hash', $hash)
            ->first();

        if ($credential === null) {
            return null;
        }

        if (! $credential->isActive(now())) {
            return null;
        }

        $user = StaffUser::query()->find($credential->staff_user_id);

        if ($user === null || $user->status !== 'ACTIVE') {
            return null;
        }

        return new StaffPrincipal(
            staffUserId: $user->id,
            credentialId: $credential->id,
        );
    }
}
