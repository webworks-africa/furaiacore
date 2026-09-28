<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use App\Http\Requests\V1\OpenAccountRequest;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Services\OpenAccount;
use Illuminate\Http\JsonResponse;

final class OpenAccountController
{
    public function __invoke(
        OpenAccountRequest $request,
        OpenAccount $opener,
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

        $account = $opener->open(
            principal: $principal,
            productCode: (string) $request->input('product_code'),
            currency: (string) $request->input('currency'),
        );

        $balance = AccountBalance::query()->where('account_id', $account->id)->first();

        return new JsonResponse([
            'id' => $account->id,
            'tenant_id' => $account->tenant_id,
            'legal_entity_id' => $account->legal_entity_id,
            'currency' => $account->currency,
            'product_code' => $account->product_code,
            'class' => $account->class->value,
            'normal_side' => $account->normal_side->value,
            'spendable' => $account->spendable,
            'state' => $account->state->value,
            'balance' => [
                'posted_minor' => (int) ($balance->posted_minor ?? 0),
                'reserved_minor' => (int) ($balance->reserved_minor ?? 0),
                'available_minor' => (int) ($balance->posted_minor ?? 0) - (int) ($balance->reserved_minor ?? 0),
                'as_of' => now()->toIso8601String(),
            ],
            'created_at' => now()->toIso8601String(),
        ], 201);
    }
}
