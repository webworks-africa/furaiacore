<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Application\Queries\GetStatement\GetStatementHandler;
use Application\Queries\ListAccounts\ListAccountsHandler;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AccountController
{
    public function index(Request $request, ListAccountsHandler $handler): JsonResponse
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

        $le = LegalEntity::query()->firstOrFail();

        return new JsonResponse($handler->handle($principal, $le->id), 200);
    }

    public function statement(string $id, Request $request, GetStatementHandler $handler): JsonResponse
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

        $le = LegalEntity::query()->firstOrFail();
        $limit = (int) $request->query('limit', '20');
        $limit = max(1, min(100, $limit));

        $result = $handler->handle(
            principal: $principal,
            legalEntityId: $le->id,
            accountId: $id,
            cursor: $request->query('cursor'),
            limit: $limit,
        );

        if ($result === null) {
            return ErrorResponder::respond(
                code: 'RESOURCE_NOT_FOUND',
                message: 'Account not found.',
                httpStatus: 404,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        return new JsonResponse($result, 200);
    }
}
