<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use App\Http\Requests\V1\CreateCustomerRequest;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Services\CreateCustomer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class CustomerController
{
    public function store(
        CreateCustomerRequest $request,
        CreateCustomer $creator,
    ): JsonResponse {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal || $principal->subjectKind !== 'CUSTOMER') {
            return ErrorResponder::respond(
                code: 'FORBIDDEN',
                message: 'Customer principal required.',
                httpStatus: 403,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $idempotencyKey = (string) $request->header('Idempotency-Key', '');

        if ($idempotencyKey === '') {
            $idempotencyKey = (string) Str::uuid();
        }

        $customer = $creator->create(
            principal: $principal,
            identityRef: (string) $request->input('identity_ref'),
            currency: (string) $request->input('currency'),
            productCode: (string) $request->input('product_code'),
            idempotencyKey: $idempotencyKey,
        );

        return new JsonResponse([
            'id' => $customer->id,
            'tenant_id' => $customer->tenant_id,
            'legal_entity_id' => $customer->legal_entity_id,
            'state' => $customer->state->value,
            'kyc_version' => $customer->kyc_version,
            'risk_tier' => $customer->risk_tier,
            'created_at' => now()->toIso8601String(),
        ], 201);
    }
}
