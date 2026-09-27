<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Domain\Identity\Models\Customer;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MeController
{
    public function __invoke(Request $request): JsonResponse
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal || $principal->subjectKind !== 'CUSTOMER') {
            return ErrorResponder::respond(
                code: 'FORBIDDEN',
                message: 'Customer principal required.',
                httpStatus: 403,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $customer = Customer::query()
            ->where('id', $principal->subjectId)
            ->where('tenant_id', $principal->tenantId)
            ->first();

        if ($customer === null) {
            return ErrorResponder::respond(
                code: 'RESOURCE_NOT_FOUND',
                message: 'Customer not found.',
                httpStatus: 404,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        return new JsonResponse([
            'id' => $customer->id,
            'state' => $customer->state->value,
            'tenant_id' => $customer->tenant_id,
            'created_at' => $customer->created_at->toIso8601String(),
        ], 200);
    }
}
