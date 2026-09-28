<?php

declare(strict_types=1);

namespace Infrastructure\Governance\Contracts;

use Aws\Result;

/**
 * Thin seam over the subset of the AWS AppConfig Data API that this
 * repository uses.
 *
 * The purpose of this interface is to keep AwsSdkAppConfigDataClient
 * testable without the Mockery-of-a-concrete-class pattern, which the
 * repository does not use elsewhere and which does not fit PHPStan
 * level 8 cleanly. Every other test double in this repository is a
 * hand-written fake implementing an interface; this interface follows
 * the same convention.
 *
 * The interface deliberately mirrors the two SDK methods the adapter
 * calls, and only those two. It is not a general AppConfig Data
 * abstraction; it is exactly what the adapter needs.
 *
 * Both methods may throw any exception the SDK raises, including
 * Aws\Exception\AwsException. The adapter is responsible for
 * translating those to MoneyWritesGateUnavailableException. This
 * interface makes no promise about exception types.
 */
interface AwsAppConfigDataApi
{
    /**
     * Start a new configuration session.
     *
     * @param  array{
     *     ApplicationIdentifier: string,
     *     EnvironmentIdentifier: string,
     *     ConfigurationProfileIdentifier: string,
     *     RequiredMinimumPollIntervalInSeconds: int
     * }  $args
     * @return Result<string, mixed>
     */
    public function startConfigurationSession(array $args): Result;

    /**
     * Fetch the latest configuration for the current session token.
     *
     * @param  array{ConfigurationToken: string}  $args
     * @return Result<string, mixed>
     */
    public function getLatestConfiguration(array $args): Result;
}
