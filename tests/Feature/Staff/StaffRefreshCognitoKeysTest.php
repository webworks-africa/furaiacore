<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Illuminate\Support\Facades\Artisan;
use Infrastructure\Staff\Contracts\CognitoKeyBundleSource;
use Tests\Support\CognitoTokenFixture;
use Tests\Support\FakeCognitoKeyBundleSource;
use Tests\TestCase;

final class StaffRefreshCognitoKeysTest extends TestCase
{
    private string $directory;

    private string $path;

    private FakeCognitoKeyBundleSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/furaia-key-command-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->directory));
        $this->path = $this->directory.'/keys.json';
        $this->source = new FakeCognitoKeyBundleSource(CognitoTokenFixture::shared()->bundle());
        $this->app->instance(CognitoKeyBundleSource::class, $this->source);
        config(['staff_cognito.issuer' => CognitoTokenFixture::ISSUER, 'staff_cognito.jwks_bundle_path' => $this->path]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_default_invocation_performs_no_source_or_file_operation(): void
    {
        $this->assertSame(0, Artisan::call('staff:refresh-cognito-keys'));
        $this->assertStringContainsString('No AWS calls or file changes made', Artisan::output());
        $this->assertSame(0, $this->source->calls);
        $this->assertSame([], glob($this->directory.'/*'));
    }

    public function test_disabled_staging_and_other_environments_deny_before_fetch(): void
    {
        foreach (['testing', 'local', 'production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            config(['staff_cognito.key_distribution_enabled' => $environment !== 'staging']);
            $this->assertSame(1, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
            $this->assertSame(0, $this->source->calls);
            $this->assertFileDoesNotExist($this->path);
        }
    }

    public function test_real_source_provider_requires_workload_credentials_before_client_creation(): void
    {
        $relative = getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');
        $full = getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI');
        putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');
        putenv('AWS_CONTAINER_CREDENTIALS_FULL_URI');
        $this->app->instance('env', 'staging');
        config(['staff_cognito.key_distribution_enabled' => true]);
        $this->app->forgetInstance(CognitoKeyBundleSource::class);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Enabled staging and ECS workload credentials are required');
            $this->app->make(CognitoKeyBundleSource::class);
        } finally {
            putenv($relative === false ? 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' : 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI='.$relative);
            putenv($full === false ? 'AWS_CONTAINER_CREDENTIALS_FULL_URI' : 'AWS_CONTAINER_CREDENTIALS_FULL_URI='.$full);
        }
    }

    public function test_enabled_staging_installs_one_original_bundle(): void
    {
        $this->app->instance('env', 'staging');
        config(['staff_cognito.key_distribution_enabled' => true]);
        $this->assertSame(0, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
        $this->assertSame(1, $this->source->calls);
        $this->assertSame($this->source->raw, file_get_contents($this->path));
    }

    public function test_source_failure_and_stale_data_preserve_last_bundle_without_extending_age(): void
    {
        $this->app->instance('env', 'staging');
        config(['staff_cognito.key_distribution_enabled' => true]);
        $original = $this->source->raw;
        $this->assertSame(0, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
        $this->source->fail = true;
        $this->assertSame(1, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
        $this->assertStringNotContainsString('simulated S3 failure', Artisan::output());
        $this->assertSame($original, file_get_contents($this->path));
        $this->source->fail = false;
        $this->source->raw = CognitoTokenFixture::shared()->bundle(time() - 3601);
        $this->assertSame(1, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
        $this->assertSame($original, file_get_contents($this->path));
        $this->source->raw = CognitoTokenFixture::shared()->bundle();
        $this->assertSame(0, Artisan::call('staff:refresh-cognito-keys', ['--fetch' => true]));
        $this->assertSame(4, $this->source->calls);
    }
}
