<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Application\Queries\GetOperation\GetOperationHandler;
use Application\Queries\GetOperation\GetOperationQuery;
use Application\Queries\ListOperations\ListOperationsHandler;
use Application\Queries\ListOperations\ListOperationsQuery;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OperationController
{
    public function show(string $id, Request $request, GetOperationHandler $handler): JsonResponse
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Authenticated principal required.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $result = $handler->handle(new GetOperationQuery(
            principal: $principal,
            operationId: $id,
        ));

        if ($result === null) {
            return ErrorResponder::respond(
                code: 'RESOURCE_NOT_FOUND',
                message: 'Operation not found.',
                httpStatus: 404,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        return new JsonResponse($result, 200);
    }

    public function index(Request $request, ListOperationsHandler $handler): JsonResponse
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof SandboxPrincipal) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Authenticated principal required.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $limit = (int) $request->query('limit', '20');
        $limit = max(1, min(100, $limit));

        $result = $handler->handle(new ListOperationsQuery(
            principal: $principal,
            cursor: $request->query('cursor'),
            limit: $limit,
            kind: $request->query('kind'),
            state: $request->query('state'),
        ));

        return new JsonResponse($result, 200);
    }
}
