<?php

declare(strict_types=1);

namespace App\Providers;

use Aws\Credentials\CredentialProvider;
use Aws\Sns\SnsClient;
use Domain\Governance\Contracts\GovernanceNotificationTransport;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Governance\SdkSnsApi;
use Infrastructure\Governance\SnsGovernanceNotificationTransport;
use RuntimeException;

final class GovernanceNotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GovernanceNotificationTransport::class, function (): GovernanceNotificationTransport {
            if (! $this->app->environment('staging')
                || ! config('governance_notifications.staging_probe_enabled')
            ) {
                throw new RuntimeException('SNS staging probe is disabled outside explicitly configured staging.');
            }

            // Use ECS workload credentials explicitly. Static environment keys,
            // local profiles and instance credentials are not fallbacks here.
            if (! getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI')
                && ! getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI')
            ) {
                throw new RuntimeException('ECS workload credentials are required for the SNS staging probe.');
            }

            $region = (string) config('governance_notifications.region');
            $client = new SnsClient([
                'region' => $region,
                'version' => '2010-03-31',
                'credentials' => CredentialProvider::memoize(CredentialProvider::ecsCredentials()),
                'retries' => 0,
                'http' => ['timeout' => 5, 'connect_timeout' => 2],
            ]);

            return new SnsGovernanceNotificationTransport(
                api: new SdkSnsApi($client),
                topicArn: (string) config('governance_notifications.topic_arn'),
                region: $region,
            );
        });
    }
}
