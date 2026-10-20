<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\BusinessFinance\Services\BusinessFinanceService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BusinessFinanceController
{
    public function __invoke(Request $request, BusinessFinanceService $finance, string $business, ?string $contact = null): JsonResponse
    {
        $contact = $request->route('contact');
        if ($contact !== null && ! is_string($contact)) {
            throw new InvalidFinanceInput('Invalid contact.');
        }
        $principal = $request->attributes->get('principal');
        if (! $principal instanceof SandboxPrincipal) {
            throw new ResourceNotFoundException('Business not found.');
        }
        if (strlen($request->getContent()) > 65536) {
            throw new InvalidFinanceInput('Request exceeds business finance size bound.');
        }
        $action = (string) $request->route()?->defaults['finance_action'];
        if ($action === 'settings.read') {
            return new JsonResponse($finance->settings($principal, $business));
        }
        if ($action === 'contacts.read') {
            $limit = $request->query('limit', '20');
            $cursor = $request->query('cursor');
            if (! is_string($limit) || ! ctype_digit($limit) || ($cursor !== null && ! is_string($cursor))) {
                throw new InvalidFinanceInput('Invalid pagination.');
            }

            return new JsonResponse($finance->contacts($principal, $business, (int) $limit, $cursor));
        }
        if ($action === 'preview') {
            return new JsonResponse($finance->preview($principal, $business, $request->all()));
        }

        return new JsonResponse($finance->mutate($principal, $business, $action, $contact, $request->all(),
            (string) $request->header('Idempotency-Key', ''), (string) $request->attributes->get('request_id')),
            $action === 'contact.create' ? 201 : 200);
    }
}
