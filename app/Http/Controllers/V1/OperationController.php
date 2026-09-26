<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use Application\Queries\GetOperation\GetOperationHandler;
use Application\Queries\GetOperation\GetOperationQuery;
use Application\Queries\ListOperations\ListOperationsHandler;
use Application\Queries\ListOperations\ListOperationsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OperationController
{
    public function show(string $id, GetOperationHandler $handler): JsonResponse
    {
        $result = $handler->handle(new GetOperationQuery(
            tenantId: '00000000-0000-7000-8000-000000000002',
            operationId: $id,
        ));

        if ($result === null) {
            return new JsonResponse([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Operation not found.',
                    'retryable' => false,
                ],
            ], 404);
        }

        return new JsonResponse($result, 200);
    }

    public function index(Request $request, ListOperationsHandler $handler): JsonResponse
    {
        $limit = (int) $request->query('limit', '20');
        $limit = max(1, min(100, $limit));

        $result = $handler->handle(new ListOperationsQuery(
            tenantId: '00000000-0000-7000-8000-000000000002',
            cursor: $request->query('cursor'),
            limit: $limit,
            kind: $request->query('kind'),
            state: $request->query('state'),
        ));

        return new JsonResponse($result, 200);
    }
}
