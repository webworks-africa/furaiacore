<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\BusinessFinance\Services\QuotationService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class QuotationController
{
    public function __invoke(Request $request, QuotationService $quotes, string $business): JsonResponse
    {
        $principal = $request->attributes->get('principal');
        if (! $principal instanceof SandboxPrincipal) {
            throw new ResourceNotFoundException('Business not found.');
        }
        if (strlen($request->getContent()) > 65536) {
            throw new InvalidFinanceInput('Request exceeds business finance size bound.');
        }
        $id = $request->route('quotation');
        if ($id !== null && ! is_string($id)) {
            throw new InvalidFinanceInput('Invalid quotation.');
        }
        $action = (string) $request->route()?->defaults['quote_action'];
        if ($action === 'read') {
            $limit = $request->query('limit', '20');
            $cursor = $request->query('cursor');
            $revision = $request->route('revision');
            if (! is_string($limit) || ! ctype_digit($limit) || ($cursor !== null && ! is_string($cursor))
                || ($revision !== null && (! is_string($revision) || ! preg_match('/^[1-9][0-9]{0,8}$/D', $revision)))) {
                throw new InvalidFinanceInput('Invalid pagination or revision.');
            }

            return new JsonResponse($quotes->read($principal, $business, $id, $revision === null ? null : (int) $revision, (int) $limit, $cursor));
        }

        return new JsonResponse($quotes->mutate($principal, $business, $action, $id, $request->all(),
            (string) $request->header('Idempotency-Key', ''), (string) $request->attributes->get('request_id')), $action === 'create' ? 201 : 200);
    }
}
