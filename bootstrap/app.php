<?php

declare(strict_types=1);

use App\Http\Errors\ErrorResponder;
use App\Http\Middleware\RateLimitHeadersMiddleware;
use App\Http\Middleware\RequestIdMiddleware;
use App\Http\Middleware\SandboxAuthMiddleware;
use App\Http\Middleware\StaffAuthMiddleware;
use Domain\Errors\DomainException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            require __DIR__.'/../routes/reviewer.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(RequestIdMiddleware::class);
        $middleware->append(RateLimitHeadersMiddleware::class);

        $middleware->alias([
            'sandbox.auth' => SandboxAuthMiddleware::class,
            'staff.auth' => StaffAuthMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, \Throwable $exception): bool => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (DomainException $e, Request $request) {
            $requestId = $request->attributes->get('request_id');
            $operationId = $request->attributes->get('operation_id');

            return ErrorResponder::fromDomain(
                $e,
                requestId: is_string($requestId) ? $requestId : null,
                operationId: is_string($operationId) ? $operationId : null,
            );
        });
    })->create();
