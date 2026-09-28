<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Aws\AppConfigData\AppConfigDataClient as AwsAppConfigDataClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Domain\Governance\DTO\AppConfigValue;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;
use Infrastructure\Governance\AwsSdkAppConfigDataClient;
use Mockery;
use Tests\TestCase;

/**
 * Tests for the AWS SDK-backed AppConfigClient.
 *
 * These tests mock Aws\AppConfigData\AppConfigDataClient with Mockery
 * and make no AWS calls. They exercise the adapter as written,
 * covering the AppConfig Data protocol paths (session start, token
 * rotation, get-latest), the fail-closed paths (every error shape
 * surfaces as MoneyWritesGateUnavailableException), and the
 * empty-payload path (which is a success, not a failure).
 *
 * No database access. RefreshDatabase is deliberately not used.
 * Log output is silenced with Log::spy() so the tests do not depend
 * on log message strings; the adapter's logging is a diagnostic, not
 * a contract.
 */
final class AwsSdkAppConfigDataClientTest extends TestCase
{
    private string $application = 'furaia';

    private string $environment = 'staging';

    private string $profile = 'monetary-flags';

    private string $key = 'furaia.money_writes_enabled';

    protected function setUp(): void
    {
        parent::setUp();

        Log::spy();
    }

    /**
     * Return a Mockery mock of the SDK client, typed as the concrete
     * SDK class so PHPStan level 8 accepts it as a constructor
     * argument. Mockery::mock() on a concrete class returns a proxy
     * that extends the class, so the runtime type is correct; the
     *
     * @var annotation tells the static analyser what the runtime
     *                 already knows.
     */
    private function mockSdk(): AwsAppConfigDataClient
    {
        /** @var AwsAppConfigDataClient $mock */
        $mock = Mockery::mock(AwsAppConfigDataClient::class);

        return $mock;
    }

    /**
     * @param  array<string, mixed>  $startResponse
     * @param  array<string, mixed>  $getResponse
     */
    private function makeClient(
        array $startResponse,
        array $getResponse,
    ): AwsSdkAppConfigDataClient {
        $sdk = $this->mockSdk();

        $sdk->shouldReceive('startConfigurationSession')
            ->andReturn(new Result($startResponse));

        $sdk->shouldReceive('getLatestConfiguration')
            ->andReturn(new Result($getResponse));

        return new AwsSdkAppConfigDataClient(
            client: $sdk,
            defaultNextPollSeconds: 30,
        );
    }

    private function fetch(
        AwsSdkAppConfigDataClient $client,
        ?string $sessionToken = null,
    ): AppConfigValue {
        return $client->fetch(
            application: $this->application,
            environment: $this->environment,
            profile: $this->profile,
            key: $this->key,
            sessionToken: $sessionToken,
        );
    }

    // -----------------------------------------------------------------
    // Cold start and session establishment
    // -----------------------------------------------------------------

    public function test_cold_start_establishes_a_session_and_returns_changed_value(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-2',
                'NextPollIntervalInSeconds' => 30,
            ],
        );

        $value = $this->fetch($client);

        $this->assertTrue($value->changed);
        $this->assertTrue($value->value);
        $this->assertSame('tok-2', $client->sessionToken());
        $this->assertSame(30, $client->nextPollSeconds());
    }

    public function test_session_token_is_null_before_first_fetch(): void
    {
        $sdk = $this->mockSdk();
        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->assertNull($client->sessionToken());
        $this->assertSame(30, $client->nextPollSeconds());
    }

    public function test_cold_start_with_missing_initial_token_fails_closed(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldReceive('startConfigurationSession')
            ->andReturn(new Result([]));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_cold_start_with_non_string_token_fails_closed(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldReceive('startConfigurationSession')
            ->andReturn(new Result(['InitialConfigurationToken' => 12345]));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_cold_start_throwing_fails_closed(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldReceive('startConfigurationSession')
            ->andThrow(new \RuntimeException('transport error'));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    // -----------------------------------------------------------------
    // Token propagation and rotation
    // -----------------------------------------------------------------

    public function test_warm_fetch_passes_the_supplied_session_token(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldNotReceive('startConfigurationSession');
        $sdk->shouldReceive('getLatestConfiguration')
            ->once()
            ->with(['ConfigurationToken' => 'tok-existing'])
            ->andReturn(new Result([
                'Configuration' => json_encode([$this->key => false], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-next',
            ]));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $value = $this->fetch($client, sessionToken: 'tok-existing');

        $this->assertTrue($value->changed);
        $this->assertFalse($value->value);
        $this->assertSame('tok-next', $client->sessionToken());
    }

    public function test_response_rotates_the_token_and_updates_poll_interval(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-rotated',
                'NextPollIntervalInSeconds' => 60,
            ],
        );

        $this->fetch($client);

        $this->assertSame('tok-rotated', $client->sessionToken());
        $this->assertSame(60, $client->nextPollSeconds());
    }

    // -----------------------------------------------------------------
    // Empty payload
    // -----------------------------------------------------------------

    public function test_empty_payload_returns_unchanged_and_does_not_throw(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => '',
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $value = $this->fetch($client);

        $this->assertFalse($value->changed);
        $this->assertSame('tok-2', $client->sessionToken());
    }

    public function test_null_configuration_returns_unchanged(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $value = $this->fetch($client);

        $this->assertFalse($value->changed);
    }

    // -----------------------------------------------------------------
    // Malformed payloads
    // -----------------------------------------------------------------

    public function test_payload_missing_flag_key_fails_closed(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => json_encode(['other.key' => true], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_flag_not_boolean_fails_closed(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => json_encode([$this->key => 'yes'], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_invalid_json_fails_closed(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => '{not json',
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_json_not_object_fails_closed(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => json_encode([true, false], JSON_THROW_ON_ERROR),
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    // -----------------------------------------------------------------
    // Stream bodies
    // -----------------------------------------------------------------

    public function test_stream_configuration_body_is_read(): void
    {
        $stream = fopen('php://temp', 'r+');

        $this->assertIsResource($stream);

        fwrite($stream, json_encode([$this->key => true], JSON_THROW_ON_ERROR));
        rewind($stream);

        try {
            $client = $this->makeClient(
                startResponse: ['InitialConfigurationToken' => 'tok-1'],
                getResponse: [
                    'Configuration' => $stream,
                    'NextPollConfigurationToken' => 'tok-2',
                ],
            );

            $value = $this->fetch($client);

            $this->assertTrue($value->changed);
            $this->assertTrue($value->value);
        } finally {
            fclose($stream);
        }
    }

    public function test_unexpected_configuration_type_fails_closed(): void
    {
        $client = $this->makeClient(
            startResponse: ['InitialConfigurationToken' => 'tok-1'],
            getResponse: [
                'Configuration' => 12345,
                'NextPollConfigurationToken' => 'tok-2',
            ],
        );

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    // -----------------------------------------------------------------
    // Token rejection and retry
    // -----------------------------------------------------------------

    public function test_token_rejection_triggers_exactly_one_session_restart_and_retry(): void
    {
        $sdk = $this->mockSdk();

        $sdk->shouldReceive('startConfigurationSession')
            ->twice()
            ->andReturn(
                new Result(['InitialConfigurationToken' => 'tok-old']),
                new Result(['InitialConfigurationToken' => 'tok-new']),
            );

        $badRequest = new AwsException(
            'token expired',
            new Command('GetLatestConfiguration'),
            ['code' => 'BadRequestException'],
        );

        $sdk->shouldReceive('getLatestConfiguration')
            ->twice()
            ->andReturnUsing(
                function () use ($badRequest): Result {
                    static $calls = 0;
                    $calls++;

                    if ($calls === 1) {
                        throw $badRequest;
                    }

                    return new Result([
                        'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
                        'NextPollConfigurationToken' => 'tok-after-retry',
                    ]);
                },
            );

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $value = $this->fetch($client);

        $this->assertTrue($value->changed);
        $this->assertTrue($value->value);
        $this->assertSame('tok-after-retry', $client->sessionToken());
    }

    public function test_second_token_rejection_on_retry_fails_closed(): void
    {
        $sdk = $this->mockSdk();

        $sdk->shouldReceive('startConfigurationSession')
            ->twice()
            ->andReturn(
                new Result(['InitialConfigurationToken' => 'tok-old']),
                new Result(['InitialConfigurationToken' => 'tok-new']),
            );

        $badRequest = new AwsException(
            'token expired',
            new Command('GetLatestConfiguration'),
            ['code' => 'BadRequestException'],
        );

        $sdk->shouldReceive('getLatestConfiguration')
            ->twice()
            ->andThrow($badRequest);

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_non_token_aws_exception_fails_closed_without_retry(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldReceive('startConfigurationSession')
            ->once()
            ->andReturn(new Result(['InitialConfigurationToken' => 'tok-1']));

        $sdk->shouldReceive('getLatestConfiguration')
            ->once()
            ->andThrow(new AwsException(
                'access denied',
                new Command('GetLatestConfiguration'),
                ['code' => 'AccessDeniedException'],
            ));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_non_aws_exception_from_get_fails_closed(): void
    {
        $sdk = $this->mockSdk();
        $sdk->shouldReceive('startConfigurationSession')
            ->andReturn(new Result(['InitialConfigurationToken' => 'tok-1']));
        $sdk->shouldReceive('getLatestConfiguration')
            ->andThrow(new \RuntimeException('network down'));

        $client = new AwsSdkAppConfigDataClient($sdk, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }
}
