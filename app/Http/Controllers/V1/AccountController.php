<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use Application\Queries\GetStatement\GetStatementHandler;
use Application\Queries\ListAccounts\ListAccountsHandler;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AccountController
{
    public function index(ListAccountsHandler $handler): JsonResponse
    {
        $le = LegalEntity::query()->firstOrFail();

        return new JsonResponse($handler->handle(
            tenantId: '00000000-0000-7000-8000-000000000002',
            principalId: '00000000-0000-7000-8000-000000000001',
            legalEntityId: $le->id,
        ), 200);
    }

    public function statement(string $id, Request $request, GetStatementHandler $handler): JsonResponse
    {
        $le = LegalEntity::query()->firstOrFail();
        $limit = (int) $request->query('limit', '20');
        $limit = max(1, min(100, $limit));

        $result = $handler->handle(
            tenantId: '00000000-0000-7000-8000-000000000002',
            legalEntityId: $le->id,
            principalId: '00000000-0000-7000-8000-000000000001',
            accountId: $id,
            cursor: $request->query('cursor'),
            limit: $limit,
        );

        if ($result === null) {
            return new JsonResponse([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Account not found.',
                    'retryable' => false,
                ],
            ], 404);
        }

        return new JsonResponse($result, 200);
    }
}
