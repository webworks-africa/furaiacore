<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Domain\Staff\ValueObjects\VerifiedCognitoIdentity;
use Infrastructure\Staff\CognitoSessionCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\CognitoTokenFixture;
use Tests\Support\FakeCognitoUserApi;

final class CognitoSessionCheckTest extends TestCase
{
    private function identity(int $expiresAt): VerifiedCognitoIdentity
    {
        return new VerifiedCognitoIdentity(CognitoTokenFixture::ISSUER, CognitoTokenFixture::SUBJECT, 'token-id', 'origin-id', time() - 10, $expiresAt);
    }

    public function test_disabled_or_expired_check_never_calls_aws(): void
    {
        $api = new FakeCognitoUserApi;
        $this->assertFalse((new CognitoSessionCheck($api))->accepts('test-token', $this->identity(time() + 60)));
        $this->assertFalse((new CognitoSessionCheck($api, true))->accepts('test-token', $this->identity(time())));
        $this->assertSame(0, $api->calls);
    }

    public function test_each_resolution_rechecks_and_service_failure_fails_closed_then_recovers(): void
    {
        $api = new FakeCognitoUserApi;
        $check = new CognitoSessionCheck($api, true);
        $identity = $this->identity(time() + 60);
        $this->assertTrue($check->accepts('test-token', $identity));
        $api->failure = new RuntimeException('Simulated service error');
        $this->assertFalse($check->accepts('test-token', $identity));
        $this->assertFalse($check->accepts('test-token', $identity));
        $api->failure = null;
        $this->assertTrue($check->accepts('test-token', $identity));
        $this->assertSame(4, $api->calls);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidResponses(): iterable
    {
        yield 'missing attributes' => [[]];
        yield 'null attributes' => [['UserAttributes' => null]];
        yield 'string attributes' => [['UserAttributes' => 'invalid']];
        yield 'associative attributes' => [['UserAttributes' => ['sub' => CognitoTokenFixture::SUBJECT]]];
        yield 'empty attributes' => [['UserAttributes' => []]];
        yield 'no subject' => [['UserAttributes' => [['Name' => 'email', 'Value' => 'ignored@example.test']]]];
        yield 'wrong subject' => [['UserAttributes' => [['Name' => 'sub', 'Value' => '44444444-4444-4444-8444-444444444444']]]];
        yield 'null subject' => [['UserAttributes' => [['Name' => 'sub', 'Value' => null]]]];
        yield 'missing value' => [['UserAttributes' => [['Name' => 'sub']]]];
        yield 'duplicate subject' => [['UserAttributes' => [
            ['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT],
            ['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT],
        ]]];
        yield 'malformed attribute' => [['UserAttributes' => ['invalid']]];
        yield 'missing attribute name' => [['UserAttributes' => [['Value' => CognitoTokenFixture::SUBJECT]]]];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('invalidResponses')]
    public function test_malformed_or_mismatched_response_is_denied(array $response): void
    {
        $api = new FakeCognitoUserApi;
        $api->response = $response;
        $this->assertFalse((new CognitoSessionCheck($api, true))->accepts('test-token', $this->identity(time() + 60)));
        $this->assertSame(1, $api->calls);
    }
}
