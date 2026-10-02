<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Aws\Exception\AwsException;
use Aws\Lambda\LambdaClient;
use Aws\MockHandler;
use Aws\Result;
use Domain\Staff\Services\ResolveCognitoStaffIdentity;
use Domain\Staff\ValueObjects\VerifiedCognitoIdentity;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\CognitoSessionCheck;
use Infrastructure\Staff\LambdaCognitoUserApi;
use Infrastructure\Staff\TrustedCognitoKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\Support\CognitoTokenFixture;

final class LambdaCognitoUserApiTest extends TestCase
{
    private const ACCOUNT = '123456789012';

    private const ARN = 'arn:aws:lambda:af-south-1:123456789012:function:furaia-staff-session-123456789012-af-south-1';

    private const TOKEN = 'header.payload.signature';

    /** @var array<string, string|false> */
    private array $savedEnvironment;

    protected function setUp(): void
    {
        $this->savedEnvironment = [];
        foreach (['AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', 'AWS_CONTAINER_CREDENTIALS_FULL_URI'] as $name) {
            $this->savedEnvironment[$name] = getenv($name);
            putenv($name);
        }
        putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=/v2/credentials/test-role');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }

    private function api(MockHandler $handler, string $arn = self::ARN, string $account = self::ACCOUNT): LambdaCognitoUserApi
    {
        $options = LambdaCognitoUserApi::workloadOptions('staging', true, false, self::ACCOUNT, self::ARN);
        // Mock SDK handler and static credentials exist only in automated tests.
        $options['credentials'] = ['key' => 'test-key', 'secret' => 'test-secret', 'token' => 'test-session'];
        $options['handler'] = $handler;

        return new LambdaCognitoUserApi(new LambdaClient($options), $arn, $account);
    }

    private function response(string $subject = CognitoTokenFixture::SUBJECT): string
    {
        return json_encode(['schema' => 1, 'valid' => true, 'subject' => $subject], JSON_THROW_ON_ERROR);
    }

    public function test_signed_sdk_invokes_exact_function_synchronously_with_no_logs_or_context(): void
    {
        $handler = new MockHandler;
        $body = Utils::streamFor($this->response());
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => $body]));
        $this->assertSame(['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]], $this->api($handler)->getUser(self::TOKEN));
        $this->assertFalse($body->isReadable());
        $command = $handler->getLastCommand();
        $this->assertSame('Invoke', $command->getName());
        $this->assertSame(self::ARN, $command['FunctionName']);
        $this->assertSame('RequestResponse', $command['InvocationType']);
        $this->assertSame('None', $command['LogType']);
        $this->assertSame(['access_token' => self::TOKEN], json_decode($command['Payload'], true, 8, JSON_THROW_ON_ERROR));
        $this->assertNull($command['Qualifier']);
        $this->assertNull($command['ClientContext']);
        $request = $handler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('https', $request->getUri()->getScheme());
        $this->assertSame('lambda.af-south-1.amazonaws.com', $request->getUri()->getHost());
        $this->assertSame('/2015-03-31/functions/'.self::ARN.'/invocations', rawurldecode($request->getUri()->getPath()));
        $this->assertStringStartsWith('AWS4-HMAC-SHA256', $request->getHeaderLine('Authorization'));
        $this->assertSame(8, $command['@http']['timeout']);
        $this->assertSame(2, $command['@http']['connect_timeout']);
        $this->assertSame('', $command['@http']['proxy']);
        $this->assertFalse($command['@http']['allow_redirects']);
        $this->assertTrue($command['@http']['verify']);
    }

    public function test_real_sdk_http_response_parser_produces_the_protocol_payload(): void
    {
        $options = LambdaCognitoUserApi::workloadOptions('staging', true, false, self::ACCOUNT, self::ARN);
        $options['credentials'] = ['key' => 'test-key', 'secret' => 'test-secret'];
        $calls = 0;
        $raw = $this->response();
        $options['http_handler'] = static function (RequestInterface $request, array $http) use (&$calls, $raw): FulfilledPromise {
            $calls++;
            self::assertSame('RequestResponse', $request->getHeaderLine('X-Amz-Invocation-Type'));
            self::assertSame('None', $request->getHeaderLine('X-Amz-Log-Type'));
            self::assertSame(8, $http['timeout']);
            self::assertFalse($http['allow_redirects']);

            return new FulfilledPromise(new Response(200, ['X-Amz-Executed-Version' => '$LATEST', 'Content-Type' => 'application/json'], $raw));
        };
        $api = new LambdaCognitoUserApi(new LambdaClient($options), self::ARN, self::ACCOUNT);
        $this->assertSame(CognitoTokenFixture::SUBJECT, $api->getUser(self::TOKEN)['UserAttributes'][0]['Value']);
        $this->assertSame(1, $calls);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        $subject = CognitoTokenFixture::SUBJECT;
        yield 'disabled denial' => ['{"schema":1,"valid":false}'];
        yield 'empty' => [''];
        yield 'oversized' => [str_repeat('x', 4097)];
        yield 'invalid JSON' => ['not-json'];
        yield 'array' => ['[]'];
        yield 'numeric valid' => ['{"schema":1,"valid":1,"subject":"'.$subject.'"}'];
        yield 'string schema' => ['{"schema":"1","valid":true,"subject":"'.$subject.'"}'];
        yield 'unknown schema' => ['{"schema":2,"valid":true,"subject":"'.$subject.'"}'];
        yield 'invalid subject' => ['{"schema":1,"valid":true,"subject":"not-a-subject"}'];
        yield 'attributes instead of subject' => ['{"schema":1,"valid":true,"attributes":[]}'];
        yield 'extra field' => ['{"schema":1,"valid":true,"subject":"'.$subject.'","email":"secret"}'];
        yield 'duplicate plain key' => ['{"schema":1,"valid":false,"valid":true,"subject":"'.$subject.'"}'];
        yield 'duplicate escaped key' => ['{"schema":1,"valid":false,"\u0076alid":true,"subject":"'.$subject.'"}'];
        yield 'nested subject' => ['{"schema":1,"valid":true,"subject":{"subject":"'.$subject.'"}}'];
    }

    #[DataProvider('invalidBodies')]
    public function test_denied_malformed_duplicate_or_oversized_response_fails_closed_and_closes_payload(string $raw): void
    {
        $handler = new MockHandler;
        $body = Utils::streamFor($raw);
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => $body]));
        try {
            $this->api($handler)->getUser(self::TOKEN);
            $this->fail('Invalid response accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Staff session check unavailable or denied.', $error->getMessage());
            $this->assertNull($error->getPrevious());
            $this->assertFalse($body->isReadable());
        }
    }

    public function test_transport_status_function_error_and_log_result_are_not_authorization_success(): void
    {
        foreach ([['StatusCode' => 202], ['StatusCode' => 204], ['StatusCode' => '200'], [],
            ['StatusCode' => 200, 'FunctionError' => 'Unhandled'], ['StatusCode' => 200, 'FunctionError' => null],
            ['StatusCode' => 200, 'LogResult' => 'sensitive-tail']] as $metadata) {
            $handler = new MockHandler;
            $body = Utils::streamFor($this->response());
            $handler->append(new Result($metadata + ['Payload' => $body]));
            try {
                $this->api($handler)->getUser(self::TOKEN);
                $this->fail('Invalid invocation status accepted.');
            } catch (RuntimeException) {
                $this->assertFalse($body->isReadable());
            }
        }
    }

    public function test_wrong_account_region_name_qualifier_or_token_is_denied_before_invocation(): void
    {
        foreach ([[self::ARN, '123', self::TOKEN], [str_replace('af-south-1', 'eu-west-1', self::ARN), self::ACCOUNT, self::TOKEN],
            [self::ARN.':alias', self::ACCOUNT, self::TOKEN], [str_replace('furaia-staff-session-', 'another-', self::ARN), self::ACCOUNT, self::TOKEN],
            [str_replace(self::ACCOUNT, '999999999999', self::ARN), self::ACCOUNT, self::TOKEN],
            [self::ARN, self::ACCOUNT, 'bad-token'], [self::ARN, self::ACCOUNT, str_repeat('x', 16385)]] as [$arn, $account, $token]) {
            $handler = new MockHandler;
            $handler->append(new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor($this->response())]));
            try {
                $this->api($handler, $arn, $account)->getUser($token);
                $this->fail('Invalid target or token accepted.');
            } catch (RuntimeException) {
                $this->assertCount(1, $handler); // The queued response was never consumed.
            }
        }
    }

    public function test_sdk_failure_is_redacted_denied_and_not_cached_before_recovery(): void
    {
        $handler = new MockHandler;
        $api = $this->api($handler);
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor($this->response())]));
        $this->assertNotEmpty($api->getUser(self::TOKEN));
        $client = new LambdaClient(['region' => 'af-south-1', 'version' => '2015-03-31', 'credentials' => false]);
        $handler->append(new AwsException('SECRET TOKEN '.$this->response(), $client->getCommand('Invoke'), ['code' => 'TooManyRequestsException']));
        try {
            $api->getUser(self::TOKEN);
            $this->fail('Throttled session accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Staff session check unavailable or denied.', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        $this->assertCount(0, $handler);
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor($this->response())]));
        $this->assertNotEmpty($api->getUser(self::TOKEN));
    }

    public function test_invalid_or_stalled_payload_fails_without_unbounded_read_loop(): void
    {
        $closed = false;
        $body = FnStream::decorate(Utils::streamFor(''), [
            'read' => static fn (int $length): string => '',
            'eof' => static fn (): bool => false,
            'close' => static function () use (&$closed): void {
                $closed = true;
            },
        ]);
        $handler = new MockHandler;
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => $body]));
        try {
            $this->api($handler)->getUser(self::TOKEN);
            $this->fail('Stalled payload accepted.');
        } catch (RuntimeException) {
            $this->assertTrue($closed);
        }
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => 'not-a-stream']));
        $this->expectException(RuntimeException::class);
        $this->api($handler)->getUser(self::TOKEN);
    }

    public function test_session_checker_rejects_mismatched_subject_and_expiry_during_invocation(): void
    {
        $handler = new MockHandler;
        $check = new CognitoSessionCheck($this->api($handler), true);
        $identity = new VerifiedCognitoIdentity(CognitoTokenFixture::ISSUER, CognitoTokenFixture::SUBJECT, 'token', 'origin', time() - 10, time() + 60);
        $handler->append(new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor($this->response('44444444-4444-4444-8444-444444444444'))]));
        $this->assertFalse($check->accepts(self::TOKEN, $identity));
        $handler->append(static function (): Result {
            usleep(1100000); // Bounded network stand-in; crosses the one-second expiry.

            return new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor(json_encode(['schema' => 1, 'valid' => true, 'subject' => CognitoTokenFixture::SUBJECT], JSON_THROW_ON_ERROR))]);
        });
        $identity = new VerifiedCognitoIdentity(CognitoTokenFixture::ISSUER, CognitoTokenFixture::SUBJECT, 'token', 'origin', time() - 10, time() + 1);
        $this->assertFalse($check->accepts(self::TOKEN, $identity));
    }

    public function test_invalid_signature_is_rejected_before_broker_or_database_access(): void
    {
        $fixture = CognitoTokenFixture::shared();
        $path = tempnam(sys_get_temp_dir(), 'furaia-broker-');
        $this->assertIsString($path);
        file_put_contents($path, $fixture->bundle());
        try {
            $handler = new MockHandler;
            $handler->append(new Result(['StatusCode' => 200, 'Payload' => Utils::streamFor($this->response())]));
            $verifier = new CognitoAccessTokenVerifier(new TrustedCognitoKeys($path, CognitoTokenFixture::ISSUER), CognitoTokenFixture::ISSUER, CognitoTokenFixture::CLIENT);
            $resolver = new ResolveCognitoStaffIdentity($verifier, new CognitoSessionCheck($this->api($handler), true));
            $segments = explode('.', $fixture->token());
            $segments[2] = str_repeat('a', strlen($segments[2]));
            $this->assertNull($resolver->resolve(implode('.', $segments)));
            $this->assertCount(1, $handler); // The queued response was never consumed.
        } finally {
            unlink($path);
        }
    }

    public function test_workload_factory_refuses_nonstaging_disabled_debug_missing_or_full_uri_credentials(): void
    {
        foreach ([['local', true, false], ['testing', true, false], ['production', true, false], ['staging', false, false], ['staging', true, true]] as [$environment, $enabled, $debug]) {
            try {
                LambdaCognitoUserApi::workloadOptions($environment, $enabled, $debug, self::ACCOUNT, self::ARN);
                $this->fail('Unsafe factory accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Enabled staging and ECS workload credentials', $error->getMessage());
            }
        }
        foreach (['', '/wrong/path', '/v2/credentials/../../other'] as $uri) {
            putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI='.$uri);
            try {
                LambdaCognitoUserApi::workloadOptions('staging', true, false, self::ACCOUNT, self::ARN);
                $this->fail('Unsafe credentials URI accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Enabled staging and ECS workload credentials', $error->getMessage());
            }
        }
        putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=/v2/credentials/test-role');
        putenv('AWS_CONTAINER_CREDENTIALS_FULL_URI=http://evil.example.test');
        $this->expectException(RuntimeException::class);
        LambdaCognitoUserApi::workloadOptions('staging', true, false, self::ACCOUNT, self::ARN);
    }

    public function test_factory_pins_region_endpoint_and_explicit_credential_provider_without_network(): void
    {
        $options = LambdaCognitoUserApi::workloadOptions('staging', true, false, self::ACCOUNT, self::ARN);
        $this->assertSame('af-south-1', $options['region']);
        $this->assertSame('https://lambda.af-south-1.amazonaws.com', $options['endpoint']);
        $this->assertSame(0, $options['retries']);
        $this->assertSame(['timeout' => 8, 'connect_timeout' => 2, 'proxy' => '', 'allow_redirects' => false, 'verify' => true], $options['http']);
        $this->assertIsCallable($options['credentials']);
        $this->assertArrayNotHasKey('profile', $options);
    }
}
