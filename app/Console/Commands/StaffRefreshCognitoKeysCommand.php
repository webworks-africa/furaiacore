<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Infrastructure\Staff\CognitoKeyBundleInstaller;
use Infrastructure\Staff\Contracts\CognitoKeyBundleSource;
use Throwable;

final class StaffRefreshCognitoKeysCommand extends Command
{
    protected $signature = 'staff:refresh-cognito-keys {--fetch : Explicitly fetch one bundle in configured staging}';

    protected $description = 'Validate and install one trusted Cognito key bundle.';

    public function handle(): int
    {
        if (! $this->option('fetch')) {
            $this->info('No AWS calls or file changes made. Fetching requires --fetch and explicitly enabled staging.');

            return self::SUCCESS;
        }
        if (! app()->environment('staging') || ! config('staff_cognito.key_distribution_enabled', false)) {
            $this->error('Trusted staff key distribution is disabled.');

            return self::FAILURE;
        }
        try {
            $raw = app(CognitoKeyBundleSource::class)->fetch();
            app(CognitoKeyBundleInstaller::class)->install($raw);
        } catch (Throwable) {
            // Avoid SDK request details, key contents or credential-provider errors.
            $this->error('Trusted staff key refresh failed; no successful publication was acknowledged.');

            return self::FAILURE;
        }
        $this->info('Trusted staff key bundle installed without changing publisher freshness time.');

        return self::SUCCESS;
    }
}
