<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Errors\ErrorResponder;
use Domain\BusinessFinance\Services\BusinessFinanceService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\Models\SandboxToken;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

final class SandboxPortalSessionController
{
    private const COOKIE = '__Host-furaia-portal';

    private const SESSION_SECONDS = 900;

    public function __construct(private readonly BusinessFinanceService $finance) {}

    public function login(Request $request): JsonResponse
    {
        if (! $this->enabled()) {
            return $this->unauthorized();
        }

        if (! $this->validOrigin($request)) {
            return $this->forbidden();
        }

        if (! $request->isJson() || strlen($request->getContent()) > 1024) {
            return $this->unauthorized();
        }

        $identifier = $request->json('identifier');
        $challenge = $request->json('challenge');
        if (! is_string($identifier) || ! Str::isUuid($identifier) || ! is_string($challenge)
            || preg_match('/\A[a-f0-9]{64}\z/', $challenge) !== 1) {
            return $this->unauthorized();
        }

        $token = SandboxToken::query()->where('token_hash', hash('sha256', $challenge))->first();
        if ($token === null || ! $this->canAccess($token, $identifier)) {
            return $this->unauthorized();
        }

        $expires = min(now()->getTimestamp() + self::SESSION_SECONDS, $token->expires_at->getTimestamp());
        $record = [
            'id' => Str::uuid()->toString(),
            'token_id' => $token->id,
            'business_id' => strtolower($identifier),
            'csrf' => bin2hex(random_bytes(32)),
            'expires' => $expires,
        ];

        $previous = $this->cookieKey($request);
        if ($previous !== null) {
            $this->store()->forget($previous);
        }

        $secret = bin2hex(random_bytes(32));
        if (! $this->store()->put($this->cacheKey($secret), $record, $expires - now()->getTimestamp())) {
            return ErrorResponder::respond('SERVICE_UNAVAILABLE', 'Could not create session.', 503);
        }

        return $this->identity($token, $record)->withCookie($this->cookie($secret, $expires));
    }

    public function restore(Request $request): JsonResponse
    {
        $session = $this->session($request);

        return $session === null ? $this->unauthorized() : $this->identity($session['token'], $session['record']);
    }

    public function projection(Request $request, SandboxPortalBanking $banking): JsonResponse
    {
        $session = $this->session($request);
        if ($session === null) {
            return $this->unauthorized();
        }

        return new JsonResponse([
            'memberId' => $session['token']->subject_id,
            'name' => 'Sandbox member',
            'business' => 'Sandbox business',
            'permissions' => $banking->allowed($session['token'], $session['record']['business_id'])
                ? ['business:read', 'banking:read']
                : ['business:read'],
            'role' => 'viewer',
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function accounts(Request $request, SandboxPortalBanking $banking): JsonResponse
    {
        return $this->bankingResponse($request, $banking);
    }

    public function statement(Request $request, SandboxPortalBanking $banking, string $account): JsonResponse
    {
        return $this->bankingResponse($request, $banking, $account);
    }

    private function bankingResponse(Request $request, SandboxPortalBanking $banking, ?string $account = null): JsonResponse
    {
        $session = $this->session($request);
        if ($session === null) {
            return $this->unauthorized();
        }

        try {
            $result = $banking->read($session['token'], $session['record']['business_id'], $account);
        } catch (ResourceNotFoundException) {
            $response = ErrorResponder::respond('RESOURCE_NOT_FOUND', 'Banking resource not found.', 404);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        return new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
    }

    public function logout(Request $request): JsonResponse|Response
    {
        if (! $this->enabled()) {
            return $this->unauthorized();
        }

        if (! $this->validOrigin($request)) {
            return $this->forbidden();
        }

        $key = $this->cookieKey($request);
        $record = $key === null ? null : $this->store()->get($key);
        if ($key !== null && is_array($record)) {
            $csrf = $record['csrf'] ?? null;
            $provided = $request->header('X-CSRF-Token');
            if (! is_string($csrf) || ! is_string($provided) || ! hash_equals($csrf, $provided)) {
                return $this->forbidden();
            }
            $this->store()->forget($key);
        }

        return (new Response('', 204, ['Cache-Control' => 'no-store']))
            ->withCookie($this->cookie(null, 1));
    }

    private function enabled(): bool
    {
        return config('sandbox.enabled') === true
            && config('sandbox.portal_enabled') === true
            && app()->environment(['local', 'testing', 'staging']);
    }

    private function validOrigin(Request $request): bool
    {
        $origin = config('sandbox.portal_origin');

        return is_string($origin) && str_starts_with($origin, 'https://')
            && $request->header('Origin') === $origin;
    }

    private function canAccess(SandboxToken $token, string $business): bool
    {
        if ($token->subject_kind !== 'CUSTOMER' || $token->label !== SandboxToken::PORTAL_CHALLENGE_LABEL || ! $token->isActive(now())) {
            return false;
        }

        try {
            $principal = new SandboxPrincipal($token->subject_kind, $token->subject_id, $token->tenant_id);
            $this->finance->authorized($principal, $business, 'finance.view', static fn (): array => []);

            return true;
        } catch (ResourceNotFoundException) {
            return false;
        }
    }

    /** @return array{token: SandboxToken, record: array{id: string, token_id: string, business_id: string, csrf: string, expires: int}}|null */
    private function session(Request $request): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $key = $this->cookieKey($request);
        $record = $key === null ? null : $this->store()->get($key);
        if (! is_array($record) || ! is_string($record['id'] ?? null)
            || ! is_string($record['token_id'] ?? null) || ! is_string($record['business_id'] ?? null)
            || ! is_string($record['csrf'] ?? null) || ! is_int($record['expires'] ?? null)
            || $record['expires'] <= now()->getTimestamp()) {
            return null;
        }

        $token = SandboxToken::query()->find($record['token_id']);
        if ($token === null || ! $this->canAccess($token, $record['business_id'])) {
            return null;
        }

        return ['token' => $token, 'record' => [
            'id' => $record['id'],
            'token_id' => $record['token_id'],
            'business_id' => $record['business_id'],
            'csrf' => $record['csrf'],
            'expires' => $record['expires'],
        ]];
    }

    /** @param array{id: string, token_id: string, business_id: string, csrf: string, expires: int} $record */
    private function identity(SandboxToken $token, array $record): JsonResponse
    {
        $expires = gmdate('Y-m-d\TH:i:s\Z', $record['expires']);

        return new JsonResponse([
            'principal_id' => $token->subject_id,
            'display_name' => 'Sandbox member',
            'surface' => 'partner',
            'active_scope_id' => $record['business_id'],
            'environment' => 'sandbox',
            'scopes' => [[
                'id' => $record['business_id'],
                'name' => 'Sandbox business',
                'kind' => 'business',
                'environments' => ['sandbox'],
            ]],
            'capabilities' => ['sandbox:linked-bank-reads'],
            'csrf_token' => $record['csrf'],
            'expires_at' => $expires,
            'idle_expires_at' => $expires,
            'mfa' => 'not_required',
            'session_id' => $record['id'],
            'server_time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'idle_timeout_seconds' => self::SESSION_SECONDS,
            'warning_before_seconds' => 60,
            'authorization_version' => 1,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    private function cookieKey(Request $request): ?string
    {
        $secret = $request->cookie(self::COOKIE);

        return is_string($secret) && preg_match('/\A[a-f0-9]{64}\z/', $secret) === 1
            ? $this->cacheKey($secret)
            : null;
    }

    private function cacheKey(string $secret): string
    {
        return 'sandbox-portal-session:'.hash('sha256', $secret);
    }

    private function cookie(?string $value, int $expires): Cookie
    {
        return new Cookie(self::COOKIE, $value, $expires, '/', null, true, true, false, Cookie::SAMESITE_STRICT);
    }

    private function store(): Repository
    {
        return Cache::store(app()->environment('testing') ? 'array' : 'redis');
    }

    private function unauthorized(): JsonResponse
    {
        $response = ErrorResponder::respond('UNAUTHENTICATED', 'No active sandbox business session.', 401);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function forbidden(): JsonResponse
    {
        $response = ErrorResponder::respond('FORBIDDEN', 'Request verification failed.', 403);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
