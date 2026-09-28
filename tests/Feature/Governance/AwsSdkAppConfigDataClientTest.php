<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Domain\Governance\DTO\AppConfigValue;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;
use Infrastructure\Governance\AwsSdkAppConfigDataClient;
use Infrastructure\Governance\Contracts\AwsAppConfigDataApi;
use Tests\TestCase;
use Throwable;

/**
 * Tests for the AWS AppConfig Data-backed AppConfigClient.
 *
 * The adapter is tested against a hand-written FakeAppConfigDataApi
 * that implements AwsAppConfigDataApi. No AWS SDK client is mocked
 * and no AWS calls are made. This mirrors the repository's convention
 * for every other test double: a fake that implements an interface,
 * not a mocking library.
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
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-2',
            'NextPollIntervalInSeconds' => 30,
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $value = $this->fetch($client);

        $this->assertTrue($value->changed);
        $this->assertTrue($value->value);
        $this->assertSame('tok-2', $client->sessionToken());
        $this->assertSame(30, $client->nextPollSeconds());
    }

    public function test_session_token_is_null_before_first_fetch(): void
    {
        $api = new FakeAppConfigDataApi;
        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->assertNull($client->sessionToken());
        $this->assertSame(30, $client->nextPollSeconds());
    }

    public function test_cold_start_with_missing_initial_token_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse([]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_cold_start_with_non_string_token_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 12345]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_cold_start_throwing_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartThrow(new \RuntimeException('transport error'));

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    // -----------------------------------------------------------------
    // Token propagation and rotation
    // -----------------------------------------------------------------

    public function test_warm_fetch_passes_the_supplied_session_token(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueGetResponse([
            'Configuration' => json_encode([$this->key => false], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-next',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $value = $this->fetch($client, sessionToken: 'tok-existing');

        $this->assertTrue($value->changed);
        $this->assertFalse($value->value);
        $this->assertSame('tok-next', $client->sessionToken());
        $this->assertSame([], $api->startCalls, 'Cold start must not be triggered when a token is supplied.');
        $this->assertSame(['tok-existing'], $api->getTokens);
    }

    public function test_response_rotates_the_token_and_updates_poll_interval(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-rotated',
            'NextPollIntervalInSeconds' => 60,
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->fetch($client);

        $this->assertSame('tok-rotated', $client->sessionToken());
        $this->assertSame(60, $client->nextPollSeconds());
    }

    // -----------------------------------------------------------------
    // Empty payload
    // -----------------------------------------------------------------

    public function test_empty_payload_returns_unchanged_and_does_not_throw(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => '',
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $value = $this->fetch($client);

        $this->assertFalse($value->changed);
        $this->assertSame('tok-2', $client->sessionToken());
    }

    public function test_null_configuration_returns_unchanged(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $value = $this->fetch($client);

        $this->assertFalse($value->changed);
    }

    // -----------------------------------------------------------------
    // Malformed payloads
    // -----------------------------------------------------------------

    public function test_payload_missing_flag_key_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => json_encode(['other.key' => true], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_flag_not_boolean_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => json_encode([$this->key => 'yes'], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_invalid_json_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => '{not json',
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_payload_json_not_object_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => json_encode([true, false], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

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
            $api = new FakeAppConfigDataApi;
            $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
            $api->queueGetResponse([
                'Configuration' => $stream,
                'NextPollConfigurationToken' => 'tok-2',
            ]);

            $client = new AwsSdkAppConfigDataClient($api, 30);

            $value = $this->fetch($client);

            $this->assertTrue($value->changed);
            $this->assertTrue($value->value);
        } finally {
            fclose($stream);
        }
    }

    public function test_unexpected_configuration_type_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetResponse([
            'Configuration' => 12345,
            'NextPollConfigurationToken' => 'tok-2',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    // -----------------------------------------------------------------
    // Token rejection and retry
    // -----------------------------------------------------------------

    public function test_token_rejection_triggers_exactly_one_session_restart_and_retry(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-old']);
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-new']);

        $badRequest = new AwsException(
            'token expired',
            new Command('GetLatestConfiguration'),
            ['code' => 'BadRequestException'],
        );

        $api->queueGetThrow($badRequest);
        $api->queueGetResponse([
            'Configuration' => json_encode([$this->key => true], JSON_THROW_ON_ERROR),
            'NextPollConfigurationToken' => 'tok-after-retry',
        ]);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $value = $this->fetch($client);

        $this->assertTrue($value->changed);
        $this->assertTrue($value->value);
        $this->assertSame('tok-after-retry', $client->sessionToken());
        $this->assertCount(2, $api->startCalls, 'The session must be started exactly twice: cold start and one retry.');
    }

    public function test_second_token_rejection_on_retry_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-old']);
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-new']);

        $badRequest = new AwsException(
            'token expired',
            new Command('GetLatestConfiguration'),
            ['code' => 'BadRequestException'],
        );

        $api->queueGetThrow($badRequest);
        $api->queueGetThrow($badRequest);

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }

    public function test_non_token_aws_exception_fails_closed_without_retry(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetThrow(new AwsException(
            'access denied',
            new Command('GetLatestConfiguration'),
            ['code' => 'AccessDeniedException'],
        ));

        $client = new AwsSdkAppConfigDataClient($api, 30);

        try {
            $this->fetch($client);
            $this->fail('Expected MoneyWritesGateUnavailableException was not thrown.');
        } catch (MoneyWritesGateUnavailableException) {
            // expected
        }

        $this->assertCount(1, $api->startCalls, 'A non-token AWS error must not trigger a session restart.');
    }

    public function test_non_aws_exception_from_get_fails_closed(): void
    {
        $api = new FakeAppConfigDataApi;
        $api->queueStartResponse(['InitialConfigurationToken' => 'tok-1']);
        $api->queueGetThrow(new \RuntimeException('network down'));

        $client = new AwsSdkAppConfigDataClient($api, 30);

        $this->expectException(MoneyWritesGateUnavailableException::class);

        $this->fetch($client);
    }
}

/**
 * Hand-written fake for AwsAppConfigDataApi.
 *
 * The fake is deterministic: the test queues the responses and
 * exceptions it wants, in order, and asserts on the calls the adapter
 * made. This mirrors the repository's FakeFlagSource and
 * FakeAppConfigClient conventions. No mocking library is used.
 */
final class FakeAppConfigDataApi implements AwsAppConfigDataApi
{
    /** @var list<array<string, mixed>> */
    public array $startCalls = [];

    /** @var list<string> */
    public array $getTokens = [];

    /** @var list<array<string, mixed>> */
    private array $startResponses = [];

    /** @var list<Throwable> */
    private array $startThrows = [];

    /** @var list<array<string, mixed>> */
    private array $getResponses = [];

    /** @var list<Throwable> */
    private array $getThrows = [];

    /**
     * @param  array<string, mixed>  $response
     */
    public function queueStartResponse(array $response): void
    {
        $this->startResponses[] = $response;
    }

    public function queueStartThrow(Throwable $e): void
    {
        $this->startThrows[] = $e;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function queueGetResponse(array $response): void
    {
        $this->getResponses[] = $response;
    }

    public function queueGetThrow(Throwable $e): void
    {
        $this->getThrows[] = $e;
    }

    /**
     * @param  array{
     *     ApplicationIdentifier: string,
     *     EnvironmentIdentifier: string,
     *     ConfigurationProfileIdentifier: string,
     *     RequiredMinimumPollIntervalInSeconds: int
     * }  $args
     * @return Result<string, mixed>
     */
    public function startConfigurationSession(array $args): Result
    {
        $this->startCalls[] = $args;

        if ($this->startThrows !== []) {
            throw array_shift($this->startThrows);
        }

        if ($this->startResponses === []) {
            throw new \RuntimeException('FakeAppConfigDataApi: no queued startConfigurationSession response.');
        }

        return new Result(array_shift($this->startResponses));
    }

    /**
     * @param  array{ConfigurationToken: string}  $args
     * @return Result<string, mixed>
     */
    public function getLatestConfiguration(array $args): Result
    {
        $this->getTokens[] = $args['ConfigurationToken'];

        if ($this->getThrows !== []) {
            throw array_shift($this->getThrows);
        }

        if ($this->getResponses === []) {
            throw new \RuntimeException('FakeAppConfigDataApi: no queued getLatestConfiguration response.');
        }

        return new Result(array_shift($this->getResponses));
    }
}
