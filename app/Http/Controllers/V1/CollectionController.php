<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Requests\V1\CollectionRequest;
use Application\Commands\PostCollection\PostCollectionCommand;
use Application\Commands\PostCollection\PostCollectionHandler;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class CollectionController
{
    public function __invoke(
        CollectionRequest $request,
        PostCollectionHandler $handler,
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
            'route' => '/v1/collections',
            'body' => $request->validated(),
        ], JSON_THROW_ON_ERROR));

        $le = LegalEntity::query()->firstOrFail();

        $command = new PostCollectionCommand(
            principalId: '00000000-0000-7000-8000-000000000001',
            tenantId: '00000000-0000-7000-8000-000000000002',
            legalEntityId: $le->id,
            destinationAccountId: (string) $request->input('destination_account_id'),
            currency: (string) $request->input('amount.currency'),
            amountMinor: (int) $request->input('amount.amount_minor'),
            payerReference: (string) $request->input('payer_reference'),
            businessReference: (string) $request->input('reference'),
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
