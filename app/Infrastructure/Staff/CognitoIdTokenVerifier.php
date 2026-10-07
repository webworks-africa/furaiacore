<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Firebase\JWT\JWT;
use stdClass;
use Throwable;

/** ID token correlation only; business authorization always uses the access principal. */
final readonly class CognitoIdTokenVerifier
{
    public function __construct(private TrustedCognitoKeys $keys, private string $issuer, private string $clientId) {}

    public function accepts(#[\SensitiveParameter] string $token, string $nonce, string $subject, bool $refreshed = false, #[\SensitiveParameter] string $accessToken = ''): bool
    {
        $now = time();
        if (preg_match('~^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$~D', $this->issuer) !== 1
            || preg_match('/^[a-z0-9]{1,128}$/D', $this->clientId) !== 1
            || strlen($token) > 8192 || preg_match('/^[A-Za-z0-9_-]{43}$/D', $nonce) !== 1) {
            return false;
        }
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3 || strlen($parts[0]) > 1024 || strlen($parts[1]) > 6144) {
                return false;
            }
            foreach ($parts as $part) {
                if (preg_match('/^[A-Za-z0-9_-]+$/D', $part) !== 1) {
                    return false;
                }
                $raw = JWT::urlsafeB64Decode($part);
                if (rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $part) {
                    return false;
                }
            }
            // This reviewer supports flat Cognito claims (including string-list groups), not nested profiles.
            foreach (array_slice($parts, 0, 2) as $part) {
                $raw = JWT::urlsafeB64Decode($part);
                $object = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
                if (! $object instanceof stdClass) {
                    return false;
                }
                foreach ((array) $object as $value) {
                    if (is_object($value) || (is_array($value) && array_filter($value, static fn (mixed $v): bool => ! is_string($v)) !== [])) {
                        return false;
                    }
                }
                preg_match_all('/"(?:[^"\\\\]|\\\\.)*"\s*:/', $raw, $matches);
                $names = [];
                foreach ($matches[0] as $match) {
                    $name = json_decode(substr($match, 0, (int) strrpos($match, ':')), true, 2, JSON_THROW_ON_ERROR);
                    if (! is_string($name) || in_array($name, $names, true)) {
                        return false;
                    }
                    $names[] = $name;
                }
            }
            $headers = new stdClass;
            $claims = JWT::decode($token, $this->keys->load($now), $headers);
            if (! $headers instanceof stdClass || ($headers->alg ?? null) !== 'RS256' || ! isset($headers->kid) || ! is_string($headers->kid)
                || array_diff(array_keys((array) $headers), ['alg', 'kid', 'typ']) !== []
                || (isset($headers->typ) && $headers->typ !== 'JWT')
                || ($claims->iss ?? null) !== $this->issuer || ($claims->aud ?? null) !== $this->clientId
                || ($claims->token_use ?? null) !== 'id' || ($claims->sub ?? null) !== $subject
                || (property_exists($claims, 'nonce') ? $claims->nonce !== $nonce : ! $refreshed)) {
                return false;
            }
            if (property_exists($claims, 'at_hash') && (! is_string($claims->at_hash) || $accessToken === ''
                || ! hash_equals(rtrim(strtr(base64_encode(substr(hash('sha256', $accessToken, true), 0, 16)), '+/', '-_'), '='), $claims->at_hash))) {
                return false;
            }
            foreach (['iat', 'exp', 'auth_time'] as $field) {
                if (! isset($claims->{$field}) || ! is_int($claims->{$field}) || $claims->{$field} < 0) {
                    return false;
                }
            }

            return $claims->iat <= $now && $claims->exp > $now && $claims->exp > $claims->iat
                && $claims->exp - $claims->iat <= 900 && $claims->auth_time <= $claims->iat
                && $now - $claims->auth_time <= 28800;
        } catch (Throwable) {
            return false;
        }
    }
}
