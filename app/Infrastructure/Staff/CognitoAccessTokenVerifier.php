<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Domain\Staff\ValueObjects\VerifiedCognitoIdentity;
use Firebase\JWT\JWT;
use stdClass;
use Throwable;

final readonly class CognitoAccessTokenVerifier
{
    public function __construct(
        private TrustedCognitoKeys $keys,
        private string $issuer,
        private string $clientId,
        private string $requiredScope = 'furaia-staff/access',
    ) {}

    public function verify(#[\SensitiveParameter] string $token): ?VerifiedCognitoIdentity
    {
        $now = time();
        if (preg_match('~^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$~D', $this->issuer) !== 1
            || preg_match('/^[a-z0-9]{1,128}$/D', $this->clientId) !== 1
            || $this->requiredScope !== 'furaia-staff/access'
            || strlen($token) > 8192) {
            return null;
        }

        try {
            $segments = explode('.', $token);
            if (count($segments) !== 3 || strlen($segments[0]) > 1024 || strlen($segments[1]) > 6144) {
                return null;
            }
            foreach ($segments as $segment) {
                if (preg_match('/^[A-Za-z0-9_-]+$/D', $segment) !== 1) {
                    return null;
                }
                $decoded = JWT::urlsafeB64Decode($segment);
                if (rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $segment) {
                    return null;
                }
            }
            $headers = new stdClass;
            $claims = JWT::decode($token, $this->keys->load($now), $headers);
            if (! $headers instanceof stdClass || $headers->alg !== 'RS256' || ! isset($headers->kid) || ! is_string($headers->kid)
                || array_diff(array_keys((array) $headers), ['alg', 'kid', 'typ']) !== []
                || (isset($headers->typ) && $headers->typ !== 'JWT')
                || ($claims->iss ?? null) !== $this->issuer
                || ($claims->client_id ?? null) !== $this->clientId
                || ($claims->token_use ?? null) !== 'access'
                || ! isset($claims->scope) || ! is_string($claims->scope)
                || ! in_array($this->requiredScope, explode(' ', $claims->scope), true)
                || ! in_array('aws.cognito.signin.user.admin', explode(' ', $claims->scope), true)) {
                return null;
            }
            foreach (['sub', 'jti', 'origin_jti'] as $field) {
                if (! isset($claims->{$field}) || ! is_string($claims->{$field})
                    || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $claims->{$field}) !== 1) {
                    return null;
                }
            }
            foreach (['iat', 'exp', 'auth_time'] as $field) {
                if (! isset($claims->{$field}) || ! is_int($claims->{$field}) || $claims->{$field} < 0) {
                    return null;
                }
            }
            if ($claims->iat > $now || $claims->exp <= $now || $claims->exp <= $claims->iat
                || $claims->exp - $claims->iat > 900 || $claims->auth_time > $claims->iat
                || $now - $claims->auth_time > 28800
                || (property_exists($claims, 'nbf') && (! is_int($claims->nbf) || $claims->nbf < 0 || $claims->nbf > $now))) {
                return null;
            }

            return new VerifiedCognitoIdentity(
                issuer: $claims->iss,
                subject: $claims->sub,
                tokenId: $claims->jti,
                originTokenId: $claims->origin_jti,
                issuedAt: $claims->iat,
                expiresAt: $claims->exp,
            );
        } catch (Throwable) {
            // Do not log tokens, claims or third-party exception payloads.
            return null;
        }
    }
}
