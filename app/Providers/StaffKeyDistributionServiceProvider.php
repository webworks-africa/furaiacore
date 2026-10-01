<?php

declare(strict_types=1);

namespace App\Providers;

use Aws\Credentials\CredentialProvider;
use Aws\S3\S3Client;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Staff\CognitoKeyBundleInstaller;
use Infrastructure\Staff\Contracts\CognitoKeyBundleSource;
use Infrastructure\Staff\S3CognitoKeyBundleSource;
use RuntimeException;

final class StaffKeyDistributionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CognitoKeyBundleInstaller::class, fn () => new CognitoKeyBundleInstaller(
            path: (string) config('staff_cognito.jwks_bundle_path', ''),
            issuer: (string) config('staff_cognito.issuer', ''),
            maxAgeSeconds: (int) config('staff_cognito.jwks_max_age_seconds', 3600),
        ));
        $this->app->singleton(CognitoKeyBundleSource::class, function (): CognitoKeyBundleSource {
            if (! $this->app->environment('staging') || ! config('staff_cognito.key_distribution_enabled', false)
                || (! getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI') && ! getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI'))) {
                throw new RuntimeException('Enabled staging and ECS workload credentials are required for trusted staff keys.');
            }

            return new S3CognitoKeyBundleSource(
                client: new S3Client([
                    'region' => 'af-south-1', 'version' => '2006-03-01',
                    'credentials' => CredentialProvider::memoize(CredentialProvider::ecsCredentials()),
                    'retries' => 0, 'http' => ['timeout' => 5, 'connect_timeout' => 2],
                ]),
                bucket: (string) config('staff_cognito.key_bucket', ''),
                owner: (string) config('staff_cognito.key_bucket_owner', ''),
            );
        });
    }
}
