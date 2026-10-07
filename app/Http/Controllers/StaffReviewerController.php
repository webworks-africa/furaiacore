<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Errors\ErrorResponder;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Http\Request;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\CognitoIdTokenVerifier;
use Infrastructure\Staff\TrustedCognitoKeys;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class StaffReviewerController
{
    /** @return array{origin: string, cognitoOrigin: string, issuer: string, clientId: string}|null */
    public static function settings(): ?array
    {
        $origin = (string) config('staff_reviewer.origin', '');
        $cognito = (string) config('staff_reviewer.cognito_origin', '');
        $issuer = (string) config('staff_cognito.issuer', '');
        $client = (string) config('staff_cognito.client_id', '');
        if (! app()->environment('staging') || config('app.debug') !== false
            || config('staff_reviewer.enabled') !== true || config('staff_auth.enabled') !== true
            || config('staff_auth.driver') !== 'cognito' || config('staff_cognito.session_transport') !== 'broker'
            || config('staff_cognito.session_broker_enabled') !== true || config('staff_cognito.session_check_enabled') !== true
            || preg_match('~^https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$~D', $origin) !== 1
            || strlen($origin) > 261
            || preg_match('~^https://[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])\.auth\.af-south-1\.amazoncognito\.com$~D', $cognito) !== 1
            || preg_match('~^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$~D', $issuer) !== 1
            || preg_match('/^[a-z0-9]{1,128}$/D', $client) !== 1) {
            return null;
        }

        return ['origin' => $origin, 'cognitoOrigin' => $cognito, 'issuer' => $issuer, 'clientId' => $client];
    }

    public function gate(Request $request, \Closure $next): Response
    {
        $settings = self::settings();
        if ($settings === null || $request->getHost() !== parse_url($settings['origin'], PHP_URL_HOST)) {
            return $this->secure(new Response('Reviewer unavailable.', 404));
        }

        return $this->secure($next($request));
    }

    public function page(): Response
    {
        return new Response((string) file_get_contents(resource_path('staff/reviewer.html')), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function asset(string $asset): Response
    {
        if (! in_array($asset, ['reviewer.mjs', 'core.mjs', 'reviewer.css'], true)) {
            return new Response('', 404);
        }

        return new Response((string) file_get_contents(resource_path('staff/'.$asset)), 200, ['Content-Type' => $asset === 'reviewer.css' ? 'text/css; charset=UTF-8' : 'text/javascript; charset=UTF-8']);
    }

    public function configuration(): Response
    {
        return response()->json(self::settings());
    }

    public function identity(Request $request): Response
    {
        $principal = $request->attributes->get('staff_principal');
        $idToken = $request->input('id_token');
        $nonce = $request->input('nonce');
        $refreshed = $request->input('refreshed', false);
        try {
            $access = app(CognitoAccessTokenVerifier::class)->verify((string) $request->bearerToken());
            $settings = self::settings();
            if ($principal instanceof StaffPrincipal && $access !== null && $settings !== null
                && is_string($idToken) && is_string($nonce) && is_bool($refreshed) && array_diff(array_keys($request->all()), ['id_token', 'nonce', 'refreshed']) === []
                && (new CognitoIdTokenVerifier(app(TrustedCognitoKeys::class), $settings['issuer'], $settings['clientId']))->accepts($idToken, $nonce, $access->subject, $refreshed, (string) $request->bearerToken())) {
                return response()->json(['staff_user_id' => $principal->staffUserId, 'expires_at' => $access->expiresAt]);
            }
        } catch (Throwable) {
            // Never expose tokens, claims or SDK/database details.
        }

        return ErrorResponder::respond('UNAUTHENTICATED', 'Reviewer identity unavailable.', 401, (string) $request->attributes->get('request_id'));
    }

    private function secure(Response $response): Response
    {
        $cognito = self::settings()['cognitoOrigin'] ?? '';
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self' ".$cognito."; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; object-src 'none'");

        return $response;
    }
}
