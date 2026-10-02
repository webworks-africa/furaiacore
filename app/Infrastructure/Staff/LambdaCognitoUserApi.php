<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Aws\Credentials\CredentialProvider;
use Aws\Lambda\LambdaClient;
use Infrastructure\Staff\Contracts\CognitoUserApi;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use stdClass;
use Throwable;

final readonly class LambdaCognitoUserApi implements CognitoUserApi
{
    public function __construct(private LambdaClient $client, private string $functionArn, private string $account) {}

    /** @return array<string, mixed> */
    public static function workloadOptions(string $environment, bool $enabled, bool $debug, string $account, string $functionArn): array
    {
        self::validateTarget($account, $functionArn);
        if ($environment !== 'staging' || ! $enabled || $debug
            || preg_match('#^/v2/credentials/[A-Za-z0-9-]+$#D', (string) getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI')) !== 1
            || getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI')) {
            throw new RuntimeException('Enabled staging and ECS workload credentials are required for staff session invocation.');
        }

        return [
            'region' => 'af-south-1', 'version' => '2015-03-31',
            'endpoint' => 'https://lambda.af-south-1.amazonaws.com',
            // Only ECS credentials: never the default static-key/profile chain.
            'credentials' => CredentialProvider::memoize(CredentialProvider::ecsCredentials([
                'timeout' => 1.0, 'retries' => 0,
            ])),
            'retries' => 0,
            'http' => ['timeout' => 8, 'connect_timeout' => 2, 'proxy' => '', 'allow_redirects' => false, 'verify' => true],
        ];
    }

    public function getUser(#[\SensitiveParameter] string $accessToken): array
    {
        try {
            self::validateTarget($this->account, $this->functionArn);
            if (strlen($accessToken) > 16384
                || preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $accessToken) !== 1) {
                throw new RuntimeException('Invalid staff session token.');
            }
            $result = $this->client->invoke([
                'FunctionName' => $this->functionArn,
                'InvocationType' => 'RequestResponse', 'LogType' => 'None',
                // No ClientContext, qualifier, async queue, log tail or request ID token copy.
                'Payload' => json_encode(['access_token' => $accessToken], JSON_THROW_ON_ERROR),
            ]);
            $payload = $result['Payload'] ?? null;
            try {
                if ($result['StatusCode'] !== 200 || array_key_exists('FunctionError', $result->toArray()) || array_key_exists('LogResult', $result->toArray())
                    || ! $payload instanceof StreamInterface) {
                    throw new RuntimeException('Invalid staff session invocation response.');
                }
                $raw = '';
                while (strlen($raw) <= 4096) {
                    $chunk = $payload->read(4097 - strlen($raw));
                    if ($chunk === '' && $payload->eof()) {
                        break;
                    }
                    if ($chunk === '') {
                        throw new RuntimeException('Incomplete staff session response.');
                    }
                    $raw .= $chunk;
                }
                if ($raw === '' || strlen($raw) > 4096) {
                    throw new RuntimeException('Invalid staff session response size.');
                }
                $response = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
                if (! $response instanceof stdClass) {
                    throw new RuntimeException('Invalid staff session response shape.');
                }
                // The protocol is a flat object with scalar values. Inspect original
                // key tokens as well: json_decode alone silently overwrites duplicates.
                preg_match_all('/("(?:[^"\\\\]|\\\\.)*")\s*:/s', $raw, $matches);
                $keys = array_map(static fn (string $key): mixed => json_decode($key, true, 2, JSON_THROW_ON_ERROR), $matches[1]);
                sort($keys);
                if ($keys !== ['schema', 'subject', 'valid'] || ($response->schema ?? null) !== 1
                    || ($response->valid ?? null) !== true || ! is_string($response->subject ?? null)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $response->subject) !== 1) {
                    throw new RuntimeException('Staff session denied or response invalid.');
                }

                return ['UserAttributes' => [['Name' => 'sub', 'Value' => $response->subject]]];
            } finally {
                if ($payload instanceof StreamInterface) {
                    $payload->close();
                }
            }
        } catch (Throwable) {
            // The SDK exception can contain the bearer request. Do not chain or log it.
            throw new RuntimeException('Staff session check unavailable or denied.');
        }
    }

    private static function validateTarget(string $account, string $functionArn): void
    {
        if (preg_match('/^[0-9]{12}$/D', $account) !== 1
            || $functionArn !== 'arn:aws:lambda:af-south-1:'.$account.':function:furaia-staff-session-'.$account.'-af-south-1') {
            throw new RuntimeException('Staff session broker target is not configured.');
        }
    }
}
