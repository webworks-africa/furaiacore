<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use App\Http\Requests\V1\PayoutRequest;
use Application\Commands\PostPayout\PostPayoutCommand;
use Application\Commands\PostPayout\PostPayoutHandler;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;

final class PayoutController
{
    public function __invoke(
        PayoutRequest $request,
        PostPayoutHandler $handler,
    ): JsonResponse {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Authenticated principal required.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $idempotencyKey = (string) $request->header('Idempotency-Key', '');

        if ($idempotencyKey === '') {
            return ErrorResponder::respond(
                code: 'INVALID_REQUEST',
                message: 'Idempotency-Key header is required.',
                httpStatus: 400,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $fingerprint = hash('sha256', json_encode([
            'principal' => $principal->subjectId,
            'tenant' => $principal->tenantId,
            'method' => 'POST',
            'route' => '/v1/payouts',
            'body' => $request->validated(),
        ], JSON_THROW_ON_ERROR));

        $le = LegalEntity::query()->firstOrFail();

        $command = new PostPayoutCommand(
            principal: $principal,
            legalEntityId: $le->id,
            sourceAccountId: (string) $request->input('source_account_id'),
            currency: (string) $request->input('amount.currency'),
            amountMinor: (int) $request->input('amount.amount_minor'),
            beneficiaryReference: (string) $request->input('beneficiary_reference'),
            businessReference: (string) $request->input('reference'),
            destination: (array) $request->input('destination'),
            idempotencyKey: $idempotencyKey,
            idempotencyFingerprint: $fingerprint,
        );

        $result = $handler->handle($command);

        $response = new JsonResponse($result->body, $result->httpStatus);

        if ($result->replayed) {
            $response->headers->set('Idempotent-Replayed', 'true');
        }

        return $response;
    }
}
