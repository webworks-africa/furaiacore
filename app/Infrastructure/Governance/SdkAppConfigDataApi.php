<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Aws\AppConfigData\AppConfigDataClient as AwsAppConfigDataClient;
use Aws\Result;
use Infrastructure\Governance\Contracts\AwsAppConfigDataApi;

/**
 * AwsAppConfigDataApi implementation backed by the AWS SDK for PHP.
 *
 * This is a pure delegation: it exists to satisfy the interface and to
 * be the single place in the repository that constructs or references
 * the SDK's AppConfigDataClient. AwsSdkAppConfigDataClient depends on
 * the interface, not on the SDK class, so tests never construct an SDK
 * client.
 *
 * The class is intentionally trivial. It holds no state, does no
 * validation, and does not catch exceptions. Anything more here would
 * duplicate the adapter's responsibility.
 */
final class SdkAppConfigDataApi implements AwsAppConfigDataApi
{
    public function __construct(
        private readonly AwsAppConfigDataClient $client,
    ) {}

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
        return $this->client->startConfigurationSession($args);
    }

    /**
     * @param  array{ConfigurationToken: string}  $args
     * @return Result<string, mixed>
     */
    public function getLatestConfiguration(array $args): Result
    {
        return $this->client->getLatestConfiguration($args);
    }
}
