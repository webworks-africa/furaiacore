<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Aws\AppConfigData\AppConfigDataClient as AwsAppConfigDataClient;
use Aws\Exception\AwsException;
use Aws\Result;
use Domain\Governance\Contracts\AppConfigClient;
use Domain\Governance\DTO\AppConfigValue;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * AppConfigClient implementation backed by the AWS SDK for PHP,
 * against the AppConfig Data API.
 *
 * This is the only class in the repository that imports anything from
 * the Aws\ namespace. It exists so that Domain\Governance never has a
 * compile-time dependency on the SDK, and so that AppConfigFlagSource
 * can be tested with a fake AppConfigClient and make no AWS calls.
 *
 * Protocol, as implemented here
 * -----------------------------
 * The AppConfig Data API is session-based. The first call must start a
 * configuration session, which returns an InitialConfigurationToken.
 * Subsequent calls pass the current token and receive either:
 *
 *   - a non-empty Configuration payload with a NextPollConfigurationToken
 *     and a NextPollIntervalInSeconds, or
 *   - an empty Configuration payload with the same token fields, meaning
 *     the previously returned configuration has not changed.
 *
 * The token is opaque. This class stores the latest token and the
 * latest poll interval, and exposes them via sessionToken() and
 * nextPollSeconds(). It does not sleep on the interval.
 *
 * Token expiry
 * ------------
 * If GetLatestConfiguration returns a BadRequestException indicating
 * the token is invalid or expired, this class starts a new session
 * once and retries the get. A failure on the retry — whether the retry
 * fails with another BadRequestException, a different AwsException, or
 * any other Throwable — is surfaced as
 * MoneyWritesGateUnavailableException. The retry is attempted exactly
 * once. There is no loop.
 *
 * The retry is inside a try/catch so that a second rejection cannot
 * escape as a raw AwsException. That was a defect in the first version
 * of this class: the retry call sat outside the outer try block, so a
 * second BadRequestException propagated out of fetch() as an SDK
 * exception, violating the AppConfigClient error contract and leaving
 * the gate's fail-closed behavior dependent on DefaultMoneyWritesGate
 * catching \Throwable rather than on this class honoring its own
 * contract. The retry is now inside its own try/catch.
 *
 * Credentials
 * -----------
 * The SDK resolves credentials from its default provider chain. In
 * ECS that is the task role via the container credential endpoint.
 * This class does not accept a role name, an access key, or a secret
 * access key as constructor arguments, and no such values are placed
 * in config. There is deliberately no way to configure static
 * credentials through this repository.
 *
 * Failure contract
 * ----------------
 * Every failure path — missing or unreadable payload, malformed JSON,
 * missing key, SDK transport error, auth error, session that could
 * not be established or re-established, response that does not match
 * the expected shape — is surfaced as MoneyWritesGateUnavailableException.
 * The caller relies on this to fail closed.
 *
 * Diagnostics
 * -----------
 * MoneyWritesGateUnavailableException carries a fixed message and a
 * fixed error code; it does not accept a cause. Diagnostic detail
 * (SDK error code, underlying message) is therefore written to the
 * application log at warning level on each failure, with the flag
 * key and the failure category. It is not attached to the exception.
 */
final class AwsSdkAppConfigDataClient implements AppConfigClient
{
    private ?string $token = null;

    private int $nextPollSeconds;

    public function __construct(
        private readonly AwsAppConfigDataClient $client,
        private readonly int $defaultNextPollSeconds = 30,
    ) {
        $this->nextPollSeconds = $defaultNextPollSeconds;
    }

    public function fetch(
        string $application,
        string $environment,
        string $profile,
        string $key,
        ?string $sessionToken,
    ): AppConfigValue {
        $token = $sessionToken ?? $this->token;

        if ($token === null) {
            $token = $this->startSession($application, $environment, $profile);
        }

        try {
            $response = $this->getLatest($token);
        } catch (AwsException $e) {
            if (! $this->isTokenRejected($e)) {
                throw $this->unavailable(
                    category: 'get_latest_failed',
                    key: $key,
                    errorCode: $e->getAwsErrorCode(),
                    underlying: $e->getMessage(),
                );
            }

            // Token is invalid or expired. Start a new session once
            // and retry. The retry is inside its own try/catch so that
            // a second failure — of any type — is surfaced as
            // MoneyWritesGateUnavailableException rather than escaping
            // as a raw AwsException.
            Log::warning('governance.appconfig.token_rejected', [
                'flag' => $key,
                'aws_error_code' => $e->getAwsErrorCode(),
            ]);

            try {
                $token = $this->startSession($application, $environment, $profile);
                $response = $this->getLatest($token);
            } catch (Throwable $retry) {
                throw $this->unavailable(
                    category: 'token_retry_failed',
                    key: $key,
                    errorCode: $retry instanceof AwsException ? $retry->getAwsErrorCode() : null,
                    underlying: $retry->getMessage(),
                );
            }
        } catch (Throwable $e) {
            throw $this->unavailable(
                category: 'get_latest_threw',
                key: $key,
                errorCode: null,
                underlying: $e->getMessage(),
            );
        }

        $this->advanceSession($response);

        $payload = $this->configurationPayload($response, $key);

        if ($payload === '') {
            // Authenticated success with no new payload. This is not a
            // failure. Surface as unchanged; the value carried in the
            // DTO is a placeholder that the caller replaces with its
            // own last-validated value.
            return AppConfigValue::unchanged(false, new \DateTimeImmutable('now'));
        }

        $decoded = $this->decodePayload($payload, $key);

        if (! array_key_exists($key, $decoded)) {
            throw $this->unavailable(
                category: 'key_missing',
                key: $key,
                errorCode: null,
                underlying: null,
            );
        }

        $flag = $decoded[$key];

        if (! is_bool($flag)) {
            throw $this->unavailable(
                category: 'key_not_boolean',
                key: $key,
                errorCode: null,
                underlying: null,
            );
        }

        return AppConfigValue::changed($flag, new \DateTimeImmutable('now'));
    }

    public function sessionToken(): ?string
    {
        return $this->token;
    }

    public function nextPollSeconds(): int
    {
        return $this->nextPollSeconds;
    }

    private function startSession(
        string $application,
        string $environment,
        string $profile,
    ): string {
        try {
            $response = $this->client->startConfigurationSession([
                'ApplicationIdentifier' => $application,
                'EnvironmentIdentifier' => $environment,
                'ConfigurationProfileIdentifier' => $profile,
                'RequiredMinimumPollIntervalInSeconds' => $this->nextPollSeconds,
            ]);
        } catch (Throwable $e) {
            throw $this->unavailable(
                category: 'start_session_failed',
                key: '',
                errorCode: $e instanceof AwsException ? $e->getAwsErrorCode() : null,
                underlying: $e->getMessage(),
            );
        }

        $token = $response['InitialConfigurationToken'] ?? null;

        if (! is_string($token) || $token === '') {
            throw $this->unavailable(
                category: 'start_session_no_token',
                key: '',
                errorCode: null,
                underlying: null,
            );
        }

        $this->token = $token;

        return $token;
    }

    /**
     * @return Result<string, mixed>
     */
    private function getLatest(string $token): Result
    {
        return $this->client->getLatestConfiguration([
            'ConfigurationToken' => $token,
        ]);
    }

    /**
     * @param  Result<string, mixed>  $response
     */
    private function advanceSession(Result $response): void
    {
        $nextToken = $response['NextPollConfigurationToken'] ?? null;

        if (is_string($nextToken) && $nextToken !== '') {
            $this->token = $nextToken;
        }

        $interval = $response['NextPollIntervalInSeconds'] ?? null;

        if (is_int($interval) && $interval > 0) {
            $this->nextPollSeconds = $interval;
        }
    }

    /**
     * @param  Result<string, mixed>  $response
     */
    private function configurationPayload(Result $response, string $key): string
    {
        $configuration = $response['Configuration'] ?? null;

        if ($configuration === null) {
            return '';
        }

        if (is_string($configuration)) {
            return $configuration;
        }

        if (is_resource($configuration)) {
            $contents = stream_get_contents($configuration);

            return $contents === false ? '' : $contents;
        }

        throw $this->unavailable(
            category: 'configuration_unexpected_type',
            key: $key,
            errorCode: null,
            underlying: get_debug_type($configuration),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(string $payload, string $key): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw $this->unavailable(
                category: 'payload_invalid_json',
                key: $key,
                errorCode: null,
                underlying: $e->getMessage(),
            );
        }

        if (! is_array($decoded)) {
            throw $this->unavailable(
                category: 'payload_not_object',
                key: $key,
                errorCode: null,
                underlying: get_debug_type($decoded),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function isTokenRejected(AwsException $e): bool
    {
        return $e->getAwsErrorCode() === 'BadRequestException';
    }

    private function unavailable(
        string $category,
        string $key,
        ?string $errorCode,
        ?string $underlying,
    ): MoneyWritesGateUnavailableException {
        Log::warning('governance.appconfig.fetch_failed', [
            'category' => $category,
            'flag' => $key,
            'aws_error_code' => $errorCode,
            'underlying' => $underlying,
        ]);

        return new MoneyWritesGateUnavailableException;
    }
}
