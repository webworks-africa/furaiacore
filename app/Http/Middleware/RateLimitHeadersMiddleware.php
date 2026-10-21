<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RateLimitHeadersMiddleware
{
    /**
     * Default quotas. Real limits depend on deployment configuration and are
     * enforced at the gateway; these are advisory headers for clients.
     */
    private const DEFAULT_LIMIT = 60;

    private const DEFAULT_WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Enforced route middleware owns these headers, including its Retry-After.
        if ($response->headers->has('RateLimit-Limit')) {
            return $response;
        }

        $limit = self::DEFAULT_LIMIT;
        $remaining = max(0, $limit - 1);
        $reset = now()->addSeconds(self::DEFAULT_WINDOW_SECONDS)->getTimestamp();

        $response->headers->set('RateLimit-Limit', (string) $limit);
        $response->headers->set('RateLimit-Remaining', (string) $remaining);
        $response->headers->set('RateLimit-Reset', (string) $reset);

        if ($response->getStatusCode() === 429) {
            $response->headers->set('Retry-After', (string) self::DEFAULT_WINDOW_SECONDS);
        }

        return $response;
    }
}
