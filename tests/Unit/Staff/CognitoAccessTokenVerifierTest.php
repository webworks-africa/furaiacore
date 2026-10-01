<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Firebase\JWT\JWT;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\TrustedCognitoKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CognitoTokenFixture;

final class CognitoAccessTokenVerifierTest extends TestCase
{
    private string $path;

    private CognitoTokenFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = CognitoTokenFixture::shared();
        $path = tempnam(sys_get_temp_dir(), 'furaia-keys-');
        $this->assertIsString($path);
        $this->path = $path;
        file_put_contents($this->path, $this->fixture->bundle());
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function verifier(string $issuer = CognitoTokenFixture::ISSUER, string $client = CognitoTokenFixture::CLIENT): CognitoAccessTokenVerifier
    {
        return new CognitoAccessTokenVerifier(new TrustedCognitoKeys($this->path, $issuer), $issuer, $client);
    }

    public function test_accepts_real_rsa_signature_and_returns_only_identity_fields(): void
    {
        $identity = $this->verifier()->verify($this->fixture->token(['email' => 'admin@example.test', 'cognito:groups' => ['ADMIN']]));
        $this->assertNotNull($identity);
        $this->assertSame(CognitoTokenFixture::ISSUER, $identity->issuer);
        $this->assertSame(CognitoTokenFixture::SUBJECT, $identity->subject);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $identity->tokenId);
        $this->assertArrayNotHasKey('email', get_object_vars($identity));
        $this->assertArrayNotHasKey('groups', get_object_vars($identity));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidClaims(): iterable
    {
        yield 'wrong issuer' => [['iss' => 'https://evil.example.test/pool']];
        yield 'wrong client' => [['client_id' => 'anotherclient']];
        yield 'ID token' => [['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT]];
        yield 'missing use' => [['token_use' => null]];
        yield 'scope substring' => [['scope' => 'furaia-staff/access-extra']];
        yield 'scope array' => [['scope' => ['furaia-staff/access']]];
        yield 'session scope absent' => [['scope' => 'openid email furaia-staff/access']];
        yield 'session scope substring' => [['scope' => 'furaia-staff/access aws.cognito.signin.user.admin-extra']];
        yield 'scope absent' => [['scope' => null]];
        yield 'subject not UUID' => [['sub' => 'email@example.test']];
        yield 'no subject' => [['sub' => null]];
        yield 'no token identifier' => [['jti' => null]];
        yield 'no revocation family' => [['origin_jti' => null]];
        yield 'numeric expiry string' => [['exp' => '9999999999']];
        yield 'fractional issued time' => [['iat' => 1.5]];
        yield 'boolean auth time' => [['auth_time' => false]];
        yield 'no expiry' => [['exp' => null]];
        yield 'no issued time' => [['iat' => null]];
        yield 'no auth time' => [['auth_time' => null]];
        yield 'negative auth time' => [['auth_time' => -1]];
        yield 'invalid nbf type' => [['nbf' => '1']];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('invalidClaims')]
    public function test_rejects_signed_invalid_claims(array $claims): void
    {
        $this->assertNull($this->verifier()->verify($this->fixture->token($claims)));
    }

    public function test_enforces_expiry_future_times_lifetime_and_session_age(): void
    {
        $now = time();
        foreach ([
            ['exp' => $now - 1], ['iat' => $now + 60, 'nbf' => $now - 1],
            ['nbf' => $now + 60], ['auth_time' => $now + 60],
            ['iat' => $now - 10, 'exp' => $now + 891],
            ['auth_time' => $now - 28801], ['iat' => $now - 10, 'exp' => $now - 11],
        ] as $claims) {
            $this->assertNull($this->verifier()->verify($this->fixture->token($claims)));
        }
    }

    public function test_rejects_signature_tampering_unknown_key_and_other_signer(): void
    {
        $token = $this->fixture->token();
        [$header, $payload, $signature] = explode('.', $token);
        $decoded = json_decode(JWT::urlsafeB64Decode($payload), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $decoded['sub'] = '44444444-4444-4444-8444-444444444444';
        $tampered = $header.'.'.CognitoTokenFixture::base64(json_encode($decoded, JSON_THROW_ON_ERROR)).'.'.$signature;
        $this->assertNull($this->verifier()->verify($tampered));
        $this->assertNull($this->verifier()->verify($this->fixture->token([], ['kid' => 'unknown-key'])));
        $other = new CognitoTokenFixture;
        $this->assertNull($this->verifier()->verify($other->token()));
    }

    public function test_rejects_hmac_confusion_none_and_header_key_injection(): void
    {
        $this->assertNull($this->verifier()->verify(JWT::encode(['iss' => CognitoTokenFixture::ISSUER], str_repeat('x', 64), 'HS256', 'test-key-1')));
        $none = CognitoTokenFixture::base64('{"alg":"none","kid":"test-key-1"}').'.'.CognitoTokenFixture::base64('{}').'.';
        $this->assertNull($this->verifier()->verify($none));
        foreach ([['jku' => 'https://evil.example.test/jwks'], ['jwk' => $this->fixture->jwk], ['crit' => []], ['x5u' => 'https://evil.example.test/key'], ['b64' => false], ['typ' => 'other']] as $headers) {
            $this->assertNull($this->verifier()->verify($this->fixture->token([], $headers)));
        }
    }

    public function test_rejects_malformed_oversized_and_noncanonical_tokens(): void
    {
        foreach (['', 'not-a-token', 'a.b.c.d', 'a.b.c', str_repeat('a', 8193), $this->fixture->token().'=', '[]..x'] as $token) {
            $this->assertNull($this->verifier()->verify($token));
        }
    }

    public function test_invalid_configuration_and_missing_file_fail_closed(): void
    {
        $this->assertNull($this->verifier('https://evil.example.test')->verify($this->fixture->token()));
        $this->assertNull($this->verifier(client: '')->verify($this->fixture->token()));
        unlink($this->path);
        $this->assertNull($this->verifier()->verify($this->fixture->token()));
        $remote = new CognitoAccessTokenVerifier(new TrustedCognitoKeys('https://evil.example.test/key', CognitoTokenFixture::ISSUER), CognitoTokenFixture::ISSUER, CognitoTokenFixture::CLIENT);
        $this->assertNull($remote->verify($this->fixture->token()));
    }

    public function test_stale_future_wrong_issuer_and_invalid_bundle_fail_closed(): void
    {
        foreach ([
            $this->fixture->bundle(time() - 3601), $this->fixture->bundle(time() + 60),
            '{"issuer":"evil","fetched_at":1,"keys":[]}', '{',
            str_repeat('x', 65537), $this->fixture->bundle(keys: []),
            json_encode(['issuer' => CognitoTokenFixture::ISSUER, 'fetched_at' => (string) time(), 'keys' => [$this->fixture->jwk]], JSON_THROW_ON_ERROR),
        ] as $bundle) {
            file_put_contents($this->path, $bundle);
            $this->assertNull($this->verifier()->verify($this->fixture->token()));
        }
    }

    public function test_duplicate_weak_private_or_wrong_algorithm_keys_fail_closed(): void
    {
        $weak = new CognitoTokenFixture(bits: 1024);
        foreach ([
            [$this->fixture->jwk, $this->fixture->jwk], [$weak->jwk],
            [array_replace($this->fixture->jwk, ['alg' => 'HS256'])],
            [array_replace($this->fixture->jwk, ['use' => 'enc'])],
            [array_replace($this->fixture->jwk, ['d' => 'private'])],
            [array_replace($this->fixture->jwk, ['n' => '!invalid'])],
        ] as $keys) {
            file_put_contents($this->path, $this->fixture->bundle(keys: $keys));
            $this->assertNull($this->verifier()->verify($this->fixture->token()));
        }
    }

    public function test_rotation_reads_new_bundle_and_removed_key_is_no_longer_trusted(): void
    {
        $verifier = $this->verifier();
        $second = new CognitoTokenFixture('test-key-2');
        $this->assertNull($verifier->verify($second->token()));
        file_put_contents($this->path, $this->fixture->bundle(keys: [$this->fixture->jwk, $second->jwk]));
        $this->assertNotNull($verifier->verify($second->token()));
        $this->assertNotNull($verifier->verify($this->fixture->token()));
        file_put_contents($this->path, $this->fixture->bundle(keys: [$second->jwk]));
        $this->assertNull($verifier->verify($this->fixture->token()));
        $this->assertNotNull($verifier->verify($second->token()));
    }

    public function test_key_age_boundary_is_measured_against_each_read(): void
    {
        $timestamp = time();
        file_put_contents($this->path, $this->fixture->bundle($timestamp - 3600));
        $reader = new TrustedCognitoKeys($this->path, CognitoTokenFixture::ISSUER);
        $this->assertCount(1, $reader->load($timestamp));
        $this->expectException(\RuntimeException::class);
        $reader->load($timestamp + 1);
    }

    public function test_key_freshness_configuration_cannot_disable_the_bound(): void
    {
        foreach ([0, -1, 3601] as $maxAge) {
            $verifier = new CognitoAccessTokenVerifier(
                new TrustedCognitoKeys($this->path, CognitoTokenFixture::ISSUER, $maxAge),
                CognitoTokenFixture::ISSUER, CognitoTokenFixture::CLIENT,
            );
            $this->assertNull($verifier->verify($this->fixture->token()));
        }
    }
}
