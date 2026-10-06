<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use App\Http\Middleware\StaffAuthMiddleware;
use Domain\Staff\Services\ResolveCognitoStaffIdentity;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class CognitoHttpGuardTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function unsafeRequests(): iterable
    {
        yield 'disabled' => ['staging', ['staff_auth.enabled' => false], 'Bearer a.b.c'];
        yield 'production' => ['production', [], 'Bearer a.b.c'];
        yield 'local' => ['local', [], 'Bearer a.b.c'];
        yield 'debug' => ['staging', ['app.debug' => true], 'Bearer a.b.c'];
        yield 'direct transport' => ['staging', ['staff_cognito.session_transport' => 'direct'], 'Bearer a.b.c'];
        yield 'broker disabled' => ['staging', ['staff_cognito.session_broker_enabled' => false], 'Bearer a.b.c'];
        yield 'session disabled' => ['staging', ['staff_cognito.session_check_enabled' => false], 'Bearer a.b.c'];
        yield 'unknown driver' => ['staging', ['staff_auth.driver' => 'unknown'], 'Bearer a.b.c'];
        yield 'missing header' => ['staging', [], ''];
        yield 'lowercase scheme' => ['staging', [], 'bearer a.b.c'];
        yield 'empty token' => ['staging', [], 'Bearer '];
        yield 'extra whitespace' => ['staging', [], 'Bearer  a.b.c'];
        yield 'combined credentials' => ['staging', [], 'Bearer a.b.c, Bearer d.e.f'];
        yield 'synthetic token' => ['staging', [], 'Bearer synthetic-credential'];
        yield 'oversized' => ['staging', [], 'Bearer '.str_repeat('a', 16384).'.b.c'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('unsafeRequests')]
    public function test_unsafe_request_denies_before_resolver_initialization(string $environment, array $overrides, string $header): void
    {
        $this->app->instance('env', $environment);
        config(array_replace([
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
            'staff_cognito.session_check_enabled' => true,
        ], $overrides));
        $calls = 0;
        $this->app->bind(ResolveCognitoStaffIdentity::class, function () use (&$calls): never {
            $calls++;
            throw new \RuntimeException('Resolver must not initialize.');
        });
        $request = Request::create('/test');
        $request->headers->set('Authorization', $header);
        $request->attributes->set('request_id', 'guard-request');
        $response = app(StaffAuthMiddleware::class)->handle($request, function (): Response {
            $this->fail('Denied request reached controller.');
        });
        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('UNAUTHENTICATED', $body['error']['code']);
        $this->assertSame('guard-request', $body['error']['request_id']);
        $this->assertSame(0, $calls);
    }

    public function test_resolver_failure_is_sanitized_and_duplicate_headers_deny(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
            'staff_cognito.session_check_enabled' => true,
        ]);
        $calls = 0;
        $this->app->bind(ResolveCognitoStaffIdentity::class, function () use (&$calls): never {
            $calls++;
            throw new \RuntimeException('SECRET database/SDK details');
        });
        $request = Request::create('/test');
        $request->headers->set('Authorization', 'Bearer a.b.c');
        $middleware = app(StaffAuthMiddleware::class);
        $next = function (): Response {
            $this->fail('Denied request reached controller.');
        };
        $response = $middleware->handle($request, $next);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('SECRET', (string) $response->getContent());
        $this->assertSame(1, $calls);
        $request->headers->set('Authorization', ['Bearer a.b.c', 'Bearer d.e.f']);
        $this->assertSame(401, $middleware->handle($request, $next)->getStatusCode());
        $this->assertSame(1, $calls);
    }
}
