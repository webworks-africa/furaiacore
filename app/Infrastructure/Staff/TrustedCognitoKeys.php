<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use RuntimeException;

/** Reads only an operator-controlled local file; never follows a token key URL. */
final readonly class TrustedCognitoKeys
{
    public function __construct(
        private string $path,
        private string $issuer,
        private int $maxAgeSeconds = 3600,
    ) {}

    /** @return array<string, Key> */
    public function load(int $now): array
    {
        if ($this->maxAgeSeconds < 1 || $this->maxAgeSeconds > 3600
            || str_contains($this->path, '://')
            || (! str_starts_with($this->path, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/', $this->path) !== 1)
            || ! is_file($this->path) || ! is_readable($this->path)) {
            throw new RuntimeException('Trusted staff keys unavailable.');
        }

        $raw = file_get_contents($this->path, false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            throw new RuntimeException('Trusted staff keys unavailable.');
        }
        $bundle = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($bundle) || ($bundle['issuer'] ?? null) !== $this->issuer
            || ! isset($bundle['fetched_at']) || ! is_int($bundle['fetched_at'])
            || $bundle['fetched_at'] < 0 || $bundle['fetched_at'] > $now
            || $now - $bundle['fetched_at'] > $this->maxAgeSeconds
            || ! isset($bundle['keys']) || ! is_array($bundle['keys'])
            || ! array_is_list($bundle['keys']) || count($bundle['keys']) < 1 || count($bundle['keys']) > 8) {
            throw new RuntimeException('Trusted staff keys invalid or stale.');
        }

        $keys = [];
        foreach ($bundle['keys'] as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA'
                || ($jwk['alg'] ?? null) !== 'RS256' || ($jwk['use'] ?? null) !== 'sig'
                || ! isset($jwk['kid']) || ! is_string($jwk['kid'])
                || preg_match('/^[A-Za-z0-9_+=\/.-]{1,128}$/D', $jwk['kid']) !== 1
                || isset($keys[$jwk['kid']]) || array_intersect(['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth'], array_keys($jwk)) !== []) {
                throw new RuntimeException('Trusted staff key invalid.');
            }
            foreach (['n', 'e'] as $component) {
                if (! isset($jwk[$component]) || ! is_string($jwk[$component])
                    || preg_match('/^[A-Za-z0-9_-]{1,1024}$/D', $jwk[$component]) !== 1) {
                    throw new RuntimeException('Trusted staff RSA component invalid.');
                }
            }
            $key = JWK::parseKey($jwk);
            if ($key === null) {
                throw new RuntimeException('Trusted staff RSA key invalid.');
            }
            $material = $key->getKeyMaterial();
            $public = is_string($material) ? openssl_pkey_get_public($material) : $material;
            $details = $public instanceof \OpenSSLAsymmetricKey ? openssl_pkey_get_details($public) : false;
            if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA
                || $details['bits'] < 2048 || $details['bits'] > 4096) {
                throw new RuntimeException('Trusted staff RSA strength invalid.');
            }
            $keys[$jwk['kid']] = $key;
        }

        return $keys;
    }
}
