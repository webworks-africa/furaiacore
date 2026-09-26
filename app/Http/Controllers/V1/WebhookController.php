<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use App\Http\Errors\ErrorResponder;
use Domain\Rail\DTO\RawCallback;
use Domain\Rail\Exceptions\CallbackVerificationException;
use Domain\Rail\Services\RailCallbackIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebhookController
{
    public function __invoke(
        string $provider,
        Request $request,
        RailCallbackIngestor $ingestor,
    ): JsonResponse {
        $raw = (string) $request->getContent();

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[$this->canonical($name)] = (string) ($values[0] ?? '');
        }

        $callback = new RawCallback(
            body: $raw,
            headers: $headers,
            peerAddress: (string) $request->ip(),
        );

        try {
            $event = $ingestor->ingest($provider, $callback);
        } catch (CallbackVerificationException $e) {
            return ErrorResponder::respond(
                code: 'SIGNATURE_INVALID',
                message: $e->getMessage(),
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        return new JsonResponse([
            'received' => true,
            'event_id' => $event->provider_event_id,
        ], 202);
    }

    private function canonical(string $header): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($header))));
    }
}
