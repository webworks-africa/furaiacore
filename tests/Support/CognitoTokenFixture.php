<?php

declare(strict_types=1);

namespace Tests\Support;

use Firebase\JWT\JWT;
use RuntimeException;

/** Test-only RSA credentials generated in memory, never an AWS identity. */
final class CognitoTokenFixture
{
    public const ISSUER = 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_TestPool';

    public const CLIENT = 'teststaffclient123';

    public const SUBJECT = '11111111-1111-4111-8111-111111111111';

    private static ?self $shared = null;

    public readonly string $privateKey;

    /** @var array<string, string> */
    public readonly array $jwk;

    public function __construct(string $kid = 'test-key-1', int $bits = 2048)
    {
        $options = [
            'config' => __DIR__.'/openssl-test.cnf',
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => $bits,
        ];
        $key = openssl_pkey_new($options);
        if ($key === false) {
            throw new RuntimeException('Test RSA generation failed using bundled configuration.');
        }
        if (! openssl_pkey_export($key, $private, null, $options)) {
            throw new RuntimeException('Test RSA export failed using bundled configuration.');
        }
        $details = openssl_pkey_get_details($key);
        if ($details === false || ! isset($details['rsa'])) {
            throw new RuntimeException('Test RSA details unavailable.');
        }
        $this->privateKey = $private;
        $this->jwk = [
            'kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
            'n' => self::base64($details['rsa']['n']),
            'e' => self::base64($details['rsa']['e']),
        ];
    }

    public static function shared(): self
    {
        return self::$shared ??= new self;
    }

    public static function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @param array<string, mixed> $overrides
     * @param  array<string, mixed>  $headers
     */
    public function token(array $overrides = [], array $headers = []): string
    {
        $now = time();
        $claims = array_replace([
            'iss' => self::ISSUER, 'client_id' => self::CLIENT, 'token_use' => 'access',
            'scope' => 'openid email furaia-staff/access aws.cognito.signin.user.admin', 'sub' => self::SUBJECT,
            'jti' => '22222222-2222-4222-8222-222222222222',
            'origin_jti' => '33333333-3333-4333-8333-333333333333',
            'iat' => $now - 10, 'exp' => $now + 890, 'auth_time' => $now - 20,
        ], $overrides);

        $kid = isset($headers['kid']) && is_string($headers['kid']) ? $headers['kid'] : $this->jwk['kid'];

        return JWT::encode($claims, $this->privateKey, 'RS256', $kid, $headers);
    }

    /** @param list<array<string, mixed>>|null $keys */
    public function bundle(?int $fetchedAt = null, ?array $keys = null): string
    {
        return json_encode(['issuer' => self::ISSUER, 'fetched_at' => $fetchedAt ?? time(), 'keys' => $keys ?? [$this->jwk]], JSON_THROW_ON_ERROR);
    }
}
