<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Errors\ErrorResponder;
use Closure;
use Domain\Staff\Services\ResolveStaffCredential;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StaffAuthMiddleware
{
    public function __construct(
        private readonly ResolveStaffCredential $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = (bool) config('staff_auth.enabled', false);
        $productionName = (string) config('sandbox.production_environment_name', 'production');
        $inProduction = app()->environment() === $productionName;

        if (! $enabled || $inProduction) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Staff auth is disabled. Configure real SSO.',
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

        $principal = $this->resolver->resolve(substr($header, 7));

        if ($principal === null) {
            return ErrorResponder::respond(
                code: 'UNAUTHENTICATED',
                message: 'Invalid or expired staff credential.',
                httpStatus: 401,
                requestId: (string) $request->attributes->get('request_id'),
            );
        }

        $request->attributes->set('staff_principal', $principal);

        return $next($request);
    }
}
