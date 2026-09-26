<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Requests\V1\PayoutRequest;
use Application\Commands\PostPayout\PostPayoutCommand;
use Application\Commands\PostPayout\PostPayoutHandler;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class PayoutController
{
    public function __invoke(
        PayoutRequest $request,
        PostPayoutHandler $handler,
    ): JsonResponse {
        $idempotencyKey = (string) $request->header('Idempotency-Key', '');

        if ($idempotencyKey === '') {
            return new JsonResponse([
                'error' => [
                    'code' => 'INVALID_REQUEST',
                    'message' => 'Idempotency-Key header is required.',
                    'request_id' => (string) Str::uuid(),
                    'retryable' => false,
                    'operation_id' => null,
                    'details' => [],
                ],
            ], 400);
        }

        $fingerprint = hash('sha256', json_encode([
            'principal' => '00000000-0000-7000-8000-000000000001',
            'tenant' => '00000000-0000-7000-8000-000000000002',
            'method' => 'POST',
            'route' => '/v1/payouts',
            'body' => $request->validated(),
        ], JSON_THROW_ON_ERROR));

        $le = LegalEntity::query()->firstOrFail();

        $command = new PostPayoutCommand(
            principalId: '00000000-0000-7000-8000-000000000001',
            tenantId: '00000000-0000-7000-8000-000000000002',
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

        $response->headers->set('X-Request-Id', (string) Str::uuid());

        return $response;
    }
}
