<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Domain\Staff\ValueObjects\VerifiedCognitoIdentity;
use Infrastructure\Staff\CognitoSessionCheck;
use Infrastructure\Staff\SdkCognitoUserApi;
use PHPUnit\Framework\TestCase;
use Tests\Support\CognitoTokenFixture;

final class SdkCognitoUserApiTest extends TestCase
{
    public function test_sdk_uses_get_user_with_exact_token_and_unsigned_fixed_regional_endpoint(): void
    {
        $handler = new MockHandler;
        $handler->append(new Result(['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]]));
        $client = new CognitoIdentityProviderClient([
            'region' => 'af-south-1', 'version' => '2016-04-18', 'credentials' => false,
            'retries' => 0, 'http' => ['timeout' => 5, 'connect_timeout' => 2], 'handler' => $handler,
        ]);
        $api = new SdkCognitoUserApi($client);
        $this->assertSame(CognitoTokenFixture::SUBJECT, $api->getUser('test-bearer-token')['UserAttributes'][0]['Value']);
        $command = $handler->getLastCommand();
        $this->assertSame('GetUser', $command->getName());
        $this->assertSame('test-bearer-token', $command['AccessToken']);
        $request = $handler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('https://cognito-idp.af-south-1.amazonaws.com/', (string) $request->getUri());
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame(5, $command['@http']['timeout']);
        $this->assertSame(2, $command['@http']['connect_timeout']);
    }

    public function test_sdk_revoked_token_is_denied_without_exception_payload_logging(): void
    {
        $handler = new MockHandler;
        $client = new CognitoIdentityProviderClient([
            'region' => 'af-south-1', 'version' => '2016-04-18', 'credentials' => false,
            'retries' => 0, 'handler' => $handler,
        ]);
        $handler->append(new AwsException('Access Token has been revoked', $client->getCommand('GetUser'), ['code' => 'NotAuthorizedException']));
        $identity = new VerifiedCognitoIdentity(CognitoTokenFixture::ISSUER, CognitoTokenFixture::SUBJECT, 'token-id', 'origin-id', time() - 10, time() + 60);
        $this->assertFalse((new CognitoSessionCheck(new SdkCognitoUserApi($client), true))->accepts('test-token', $identity));
        $this->assertSame('GetUser', $handler->getLastCommand()->getName());
    }
}
