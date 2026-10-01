<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\CognitoSessionCheck;

/** Identity preparation only: HTTP activation remains gated. */
final readonly class ResolveCognitoStaffIdentity
{
    public function __construct(
        private CognitoAccessTokenVerifier $verifier,
        private CognitoSessionCheck $sessionCheck,
    ) {}

    public function resolve(#[\SensitiveParameter] string $token): ?StaffPrincipal
    {
        $identity = $this->verifier->verify($token);
        if ($identity === null || ! $this->sessionCheck->accepts($token, $identity)) {
            return null;
        }
        $binding = DB::table('staff_external_identities as identities')
            ->join('staff_users as staff', 'staff.id', '=', 'identities.staff_user_id')
            ->where('identities.issuer', $identity->issuer)
            ->where('identities.subject', $identity->subject)
            ->whereNull('identities.revoked_at')
            ->where('staff.status', 'ACTIVE')
            ->select(['identities.id', 'identities.staff_user_id'])
            ->first();

        if ($binding === null) {
            return null;
        }

        // credentialId identifies the explicit binding, not a synthetic token row.
        return new StaffPrincipal((string) $binding->staff_user_id, (string) $binding->id);
    }
}
