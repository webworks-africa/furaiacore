<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\AppConfigClient;
use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Sources\ConfigFileFlagSource;
use Domain\Governance\Sources\RedisBackedFlagSource;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests for the FlagSource container binding.
 *
 * The guard fires at the first resolve of FlagSource in a production
 * environment when APPCONFIG_ENVIRONMENT is not "production". It does
 * not fire at boot, so non-money artisan commands boot regardless of
 * APPCONFIG_ENVIRONMENT.
 *
 * In staging and production, FlagSource resolves to
 * RedisBackedFlagSource, not AppConfigFlagSource. The refresher
 * resolves AppConfigFlagSource by class name; API and worker
 * processes never reach AppConfig.
 *
 * No database access. RefreshDatabase is deliberately not used.
 */
final class FlagSourceBindingTest extends TestCase
{
    private ?string $originalAppEnv = null;

    private ?string $originalAppConfigEnv = null;

    private ?string $originalConfigEnvironment = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalAppEnv = getenv('APP_ENV') === false ? null : (string) getenv('APP_ENV');
        $this->originalAppConfigEnv = getenv('APPCONFIG_ENVIRONMENT') === false
            ? null
            : (string) getenv('APPCONFIG_ENVIRONMENT');
        $this->originalConfigEnvironment = config('governance.appconfig.environment');
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('APP_ENV', $this->originalAppEnv);
        $this->restoreEnv('APPCONFIG_ENVIRONMENT', $this->originalAppConfigEnv);

        config(['governance.appconfig.environment' => $this->originalConfigEnvironment]);

        $this->forgetGovernanceBindings();

        parent::tearDown();
    }

    private function restoreEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
        } else {
            putenv($key.'='.$value);
        }
    }

    private function forgetGovernanceBindings(): void
    {
        $this->app->forgetInstance(FlagSource::class);
        $this->app->forgetInstance(MoneyWritesGate::class);
        $this->app->forgetInstance(AppConfigClient::class);
        $this->app->forgetInstance(FlagSnapshotStore::class);
    }

    private function setEnvironment(string $appEnv, ?string $appConfigEnv): void
    {
        putenv('APP_ENV='.$appEnv);

        if ($appConfigEnv === null) {
            putenv('APPCONFIG_ENVIRONMENT');
        } else {
            putenv('APPCONFIG_ENVIRONMENT='.$appConfigEnv);
        }

        $this->app->detectEnvironment(fn (): string => $appEnv);

        if ($appConfigEnv === null) {
            config(['governance.appconfig.environment' => 'staging']);
        } else {
            config(['governance.appconfig.environment' => $appConfigEnv]);
        }

        $this->forgetGovernanceBindings();

        $this->assertSame(
            $appEnv,
            $this->app->environment(),
            'Environment change did not take effect; the assertion would be meaningless.',
        );

        $this->assertSame(
            $appConfigEnv ?? 'staging',
            config('governance.appconfig.environment'),
            'AppConfig environment config change did not take effect; the assertion would be meaningless.',
        );
    }

    public function test_flag_source_binding_throws_in_production_with_staging_appconfig_environment(): void
    {
        $this->setEnvironment('production', 'staging');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'APPCONFIG_ENVIRONMENT must be "production" when APP_ENV is production.',
        );

        $this->app->make(FlagSource::class);
    }

    public function test_flag_source_binding_resolves_in_production_with_production_appconfig_environment(): void
    {
        $this->setEnvironment('production', 'production');

        $source = $this->app->make(FlagSource::class);

        $this->assertInstanceOf(RedisBackedFlagSource::class, $source);
    }

    public function test_flag_source_binding_resolves_in_testing_without_invoking_appconfig(): void
    {
        $this->setEnvironment('testing', 'production');

        $source = $this->app->make(FlagSource::class);

        $this->assertInstanceOf(ConfigFileFlagSource::class, $source);
    }
}
