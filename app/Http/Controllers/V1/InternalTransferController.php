<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use App\Http\Requests\V1\InternalTransferRequest;
use Application\Commands\PostInternalTransfer\PostInternalTransferCommand;
use Application\Commands\PostInternalTransfer\PostInternalTransferHandler;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;

final class InternalTransferController
{
    public function __invoke(
        InternalTransferRequest $request,
        PostInternalTransferHandler $handler,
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
            'route' => '/v1/transfers/internal',
            'body' => $request->validated(),
        ], JSON_THROW_ON_ERROR));

        $le = LegalEntity::query()->firstOrFail();

        $command = new PostInternalTransferCommand(
            principal: $principal,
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

        return $response;
    }
}
