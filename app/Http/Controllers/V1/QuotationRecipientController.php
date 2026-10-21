<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\BusinessFinance\Services\QuotationRecipientService;
use Domain\Errors\DomainException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class QuotationRecipientController
{
    public function __invoke(Request $request, QuotationRecipientService $service): JsonResponse
    {
        $action = $request->route()?->defaults['recipient_action'];
        $requestId = $request->attributes->get('request_id');
        $requestId = is_string($requestId) ? $requestId : null;
        if (in_array($action, ['view', 'decision'], true)) {
            if ($action === 'view' && $request->all() !== []) {
                throw new InvalidFinanceInput('View request body must be empty.');
            }

            try {
                return new JsonResponse($service->recipient((string) $request->header('X-Quotation-Token', ''), $action === 'view' ? null : $request->all(),
                    (string) $request->header('Idempotency-Key', ''), $requestId));
            } catch (DomainException $e) {
                return ErrorResponder::fromDomain($e, $requestId);
            } catch (Throwable) {
                // Handle before Laravel's debug/exception renderer can include capability headers.
                return ErrorResponder::respond('RECIPIENT_ACCESS_UNAVAILABLE', 'Recipient access temporarily unavailable.', 503, $requestId, retryable: true);
            }
        }
        $p = $request->attributes->get('principal');
        $business = $request->route('business');
        $id = $request->route('quotation');
        if (! $p instanceof SandboxPrincipal || ! is_string($business) || ! is_string($id)) {
            throw new ResourceNotFoundException('Quotation not found.');
        }
        if (strlen($request->getContent()) > 8192) {
            throw new InvalidFinanceInput('Share request too large.');
        }
        $response = new JsonResponse($service->manage($p, $business, $id, $action === 'revoke', $request->all(),
            (string) $request->header('Idempotency-Key', ''), $requestId), $action === 'share' ? 201 : 200);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
