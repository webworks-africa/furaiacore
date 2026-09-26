<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class RequestIdMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header('X-Request-Id', '');

        if ($this->isValidUuid($incoming)) {
            $requestId = $incoming;
        } else {
            $requestId = Uuid::v7()->toRfc4122();
        }

        $request->attributes->set('request_id', $requestId);

        $response = $next($request);

        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }

    private function isValidUuid(string $value): bool
    {
        return $value !== '' && Uuid::isValid($value);
    }
}
