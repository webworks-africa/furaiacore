<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Requests\V1\InternalTransferRequest;
use Application\Commands\PostInternalTransfer\PostInternalTransferCommand;
use Application\Commands\PostInternalTransfer\PostInternalTransferHandler;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class InternalTransferController
{
    public function __invoke(
        InternalTransferRequest $request,
        PostInternalTransferHandler $handler,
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
            'principal' => 'demo-principal',
            'tenant' => 'demo-tenant',
            'method' => 'POST',
            'route' => '/v1/transfers/internal',
            'body' => $request->validated(),
        ], JSON_THROW_ON_ERROR));

        $le = LegalEntity::query()->firstOrFail();

        $command = new PostInternalTransferCommand(
            principalId: '00000000-0000-7000-8000-000000000001',
            tenantId: '00000000-0000-7000-8000-000000000002',
            legalEntityId: $le->id,
            sourceAccountId: (string) $request->input('source_account_id'),
            destinationAccountId: (string) $request->input('destination_account_id'),
            currency: (string) $request->input('amount.currency'),
            amountMinor: (int) $request->input('amount.amount_minor'),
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
