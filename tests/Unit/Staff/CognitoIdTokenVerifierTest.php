<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Firebase\JWT\JWT;
use Infrastructure\Staff\CognitoIdTokenVerifier;
use Infrastructure\Staff\TrustedCognitoKeys;
use PHPUnit\Framework\TestCase;
use Tests\Support\CognitoTokenFixture;

final class CognitoIdTokenVerifierTest extends TestCase
{
    private const NONCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $path;

    private CognitoTokenFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = CognitoTokenFixture::shared();
        $path = tempnam(sys_get_temp_dir(), 'furaia-id-');
        $this->assertIsString($path);
        $this->path = $path;
        file_put_contents($path, $this->fixture->bundle());
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function verifier(string $issuer = CognitoTokenFixture::ISSUER, string $client = CognitoTokenFixture::CLIENT): CognitoIdTokenVerifier
    {
        return new CognitoIdTokenVerifier(new TrustedCognitoKeys($this->path, $issuer), $issuer, $client);
    }

    /** @param array<string, mixed> $overrides */
    private function token(array $overrides = []): string
    {
        return $this->fixture->token(array_replace(['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT, 'nonce' => self::NONCE], $overrides));
    }

    public function test_real_signature_requires_initial_nonce_and_access_subject(): void
    {
        $token = $this->token(['cognito:groups' => ['ADMIN'], 'email' => 'staff@example.test']);
        $this->assertTrue($this->verifier()->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
        $this->assertFalse($this->verifier()->accepts($token, str_repeat('b', 43), CognitoTokenFixture::SUBJECT));
        $this->assertFalse($this->verifier()->accepts($token, self::NONCE, 'other-subject'));
        $this->assertFalse($this->verifier()->accepts($token, 'short', CognitoTokenFixture::SUBJECT));
    }

    public function test_refresh_can_omit_nonce_but_cannot_change_a_present_nonce(): void
    {
        [$header, $payload] = explode('.', $this->token());
        $claims = json_decode(JWT::urlsafeB64Decode($payload), true, 4, JSON_THROW_ON_ERROR);
        $this->assertIsArray($claims);
        unset($claims['nonce']);
        $without = $this->sign($header, json_encode($claims, JSON_THROW_ON_ERROR));
        $this->assertFalse($this->verifier()->accepts($without, self::NONCE, CognitoTokenFixture::SUBJECT));
        $this->assertTrue($this->verifier()->accepts($without, self::NONCE, CognitoTokenFixture::SUBJECT, true));
        $this->assertFalse($this->verifier()->accepts($this->token(['nonce' => null]), self::NONCE, CognitoTokenFixture::SUBJECT, true));
        $this->assertFalse($this->verifier()->accepts($this->token(['nonce' => str_repeat('b', 43)]), self::NONCE, CognitoTokenFixture::SUBJECT, true));
    }

    public function test_optional_access_hash_binds_to_exact_bearer_bytes(): void
    {
        $access = $this->fixture->token();
        $hash = rtrim(strtr(base64_encode(substr(hash('sha256', $access, true), 0, 16)), '+/', '-_'), '=');
        $token = $this->token(['at_hash' => $hash]);
        $this->assertTrue($this->verifier()->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT, false, $access));
        $this->assertFalse($this->verifier()->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT, false, $access.'other'));
        $this->assertFalse($this->verifier()->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
    }

    public function test_signed_invalid_claims_and_time_boundaries_fail_closed(): void
    {
        $now = time();
        foreach ([
            ['iss' => 'https://evil.example.test'], ['aud' => 'anotherclient'], ['aud' => [CognitoTokenFixture::CLIENT]],
            ['token_use' => 'access'], ['sub' => 'another'], ['nonce' => null], ['iat' => $now + 60],
            ['exp' => $now - 1], ['exp' => $now + 891], ['exp' => (string) ($now + 100)],
            ['auth_time' => $now - 28801], ['auth_time' => $now + 1], ['auth_time' => null],
            ['nested' => ['profile' => 'value']], ['groups' => [1]],
        ] as $claims) {
            $this->assertFalse($this->verifier()->accepts($this->token(array_replace([
                'iat' => $now - 10, 'exp' => $now + 890, 'auth_time' => $now - 20,
            ], $claims)), self::NONCE, CognitoTokenFixture::SUBJECT), json_encode($claims, JSON_THROW_ON_ERROR));
        }
    }

    public function test_rejects_signed_duplicate_and_escaped_duplicate_claims_and_headers(): void
    {
        [$header, $payload] = explode('.', $this->token());
        $raw = JWT::urlsafeB64Decode($payload);
        foreach (['"nonce"', '"n\\u006fnce"'] as $key) {
            $duplicate = substr($raw, 0, -1).','.$key.':"'.self::NONCE.'"}';
            $this->assertFalse($this->verifier()->accepts($this->sign($header, $duplicate), self::NONCE, CognitoTokenFixture::SUBJECT));
        }
        $duplicateHeader = CognitoTokenFixture::base64('{"alg":"RS256","kid":"test-key-1","kid":"test-key-1"}');
        $this->assertFalse($this->verifier()->accepts($this->sign($duplicateHeader, $raw), self::NONCE, CognitoTokenFixture::SUBJECT));
    }

    public function test_unknown_key_other_signer_header_injection_and_malformed_input_fail_closed(): void
    {
        $token = $this->token();
        $other = new CognitoTokenFixture;
        foreach (['', 'a.b.c', $token.'=', str_repeat('x', 8193),
            $this->fixture->token(['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT, 'nonce' => self::NONCE], ['jku' => 'https://evil.example.test/keys']),
            $this->fixture->token(['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT, 'nonce' => self::NONCE], ['kid' => 'other']),
            $other->token(['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT, 'nonce' => self::NONCE]),
        ] as $invalid) {
            $this->assertFalse($this->verifier()->accepts($invalid, self::NONCE, CognitoTokenFixture::SUBJECT));
        }
    }

    public function test_trusted_bundle_is_reloaded_and_stale_future_invalid_or_missing_keys_deny(): void
    {
        $verifier = $this->verifier();
        $token = $this->token();
        $this->assertTrue($verifier->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
        foreach ([$this->fixture->bundle(time() - 3601), $this->fixture->bundle(time() + 60), '{', $this->fixture->bundle(keys: [])] as $bundle) {
            file_put_contents($this->path, $bundle);
            $this->assertFalse($verifier->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
        }
        file_put_contents($this->path, $this->fixture->bundle());
        $this->assertTrue($verifier->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
        unlink($this->path);
        $this->assertFalse($verifier->accepts($token, self::NONCE, CognitoTokenFixture::SUBJECT));
    }

    public function test_invalid_configuration_denies_before_adoption(): void
    {
        $this->assertFalse($this->verifier(client: '')->accepts($this->token(), self::NONCE, CognitoTokenFixture::SUBJECT));
        $this->assertFalse($this->verifier('https://evil.example.test')->accepts($this->token(), self::NONCE, CognitoTokenFixture::SUBJECT));
    }

    private function sign(string $encodedHeader, string $rawClaims): string
    {
        $input = $encodedHeader.'.'.CognitoTokenFixture::base64($rawClaims);
        $this->assertTrue(openssl_sign($input, $signature, $this->fixture->privateKey, OPENSSL_ALGO_SHA256));

        return $input.'.'.CognitoTokenFixture::base64($signature);
    }
}
