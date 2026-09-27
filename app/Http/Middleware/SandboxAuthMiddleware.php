<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Errors\ErrorResponder;
use Closure;
use Domain\Identity\Services\ResolveSandboxToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SandboxAuthMiddleware
{
    public function __construct(
        private readonly ResolveSandboxToken $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = (bool) config('sandbox.enabled', false);
        $productionName = (string) config('sandbox.production_environment_name', 'production');
        $inProduction = app()->environment() === $productionName;

        if (! $enabled || $inProduction) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Sandbox auth is disabled. Configure real authentication.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $header = (string) $request->header('Authorization', '');

        if (! str_starts_with($header, 'Bearer ')) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Bearer token required.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $plaintext = substr($header, 7);
        $principal = $this->resolver->resolve($plaintext);

        if ($principal === null) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Invalid or expired token.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $request->attributes->set('principal', $principal);

        return $next($request);
    }
}
