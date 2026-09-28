<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Services\SandboxVerifyCustomer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SandboxVerificationController
{
    public function __invoke(
        string $id,
        Request $request,
        SandboxVerifyCustomer $verifier,
    ): JsonResponse {
        if (! (bool) config('sandbox.enabled', false)) {
            return ErrorResponder::respond(
                code: 'SANDBOX_DISABLED',
                message: 'Sandbox verification is disabled.',
                httpStatus: 404,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal || $principal->subjectKind !== 'CUSTOMER') {
            return ErrorResponder::respond(
                code: 'FORBIDDEN',
                message: 'Customer principal required.',
                httpStatus: 403,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $customer = $verifier->verify($principal, $id);

        return new JsonResponse([
            'id' => $customer->id,
            'state' => $customer->state->value,
            'kyc_version' => $customer->kyc_version,
            'risk_tier' => $customer->risk_tier,
            'verified_at' => now()->toIso8601String(),
            'synthetic' => true,
        ], 200);
    }
}
