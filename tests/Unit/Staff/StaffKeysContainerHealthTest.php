<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Infrastructure\Staff\CognitoKeyBundleInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\CognitoTokenFixture;

final class StaffKeysContainerHealthTest extends TestCase
{
    private string $directory;

    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/furaia-key-health-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory));
        $this->path = $this->directory.'/keys.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    /** @param array<string, string> $overrides */
    private function health(array $overrides = []): int
    {
        $process = new Process([PHP_BINARY, __DIR__.'/../../../infrastructure/container/staff-keys-health.php'], null, [
            'STAFF_COGNITO_JWKS_BUNDLE_PATH' => $this->path,
            'STAFF_COGNITO_ISSUER' => CognitoTokenFixture::ISSUER,
            'STAFF_COGNITO_JWKS_MAX_AGE_SECONDS' => '3600',
            ...$overrides,
        ]);
        $process->setTimeout(5);
        $result = $process->run();
        self::assertSame('', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());

        return $result;
    }

    public function test_actual_installed_bundle_and_rotated_keys_are_healthy_without_modifying_bytes(): void
    {
        $installer = new CognitoKeyBundleInstaller($this->path, CognitoTokenFixture::ISSUER);
        foreach ([CognitoTokenFixture::shared(), new CognitoTokenFixture('rotation')] as $fixture) {
            $raw = $fixture->bundle(time() - 120);
            $installer->install($raw);
            self::assertSame(0, $this->health());
            self::assertSame($raw, file_get_contents($this->path));
        }
    }

    public function test_missing_bundle_is_unhealthy_and_is_not_created(): void
    {
        self::assertSame(1, $this->health());
        self::assertFileDoesNotExist($this->path);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBundles(): iterable
    {
        yield 'stale' => ['stale'];
        yield 'future' => ['future'];
        yield 'bad JSON' => ['json'];
        yield 'empty keys' => ['keys'];
        yield 'wrong issuer' => ['issuer'];
        yield 'oversized' => ['size'];
    }

    #[DataProvider('invalidBundles')]
    public function test_invalid_bundle_cannot_be_made_healthy_by_a_new_file_timestamp(string $case): void
    {
        $fixture = CognitoTokenFixture::shared();
        $raw = match ($case) {
            'stale' => $fixture->bundle(time() - 3601),
            'future' => $fixture->bundle(time() + 30),
            'json' => '{',
            'keys' => $fixture->bundle(keys: []),
            'issuer' => json_encode([...json_decode($fixture->bundle(), true, 16, JSON_THROW_ON_ERROR), 'issuer' => 'https://wrong.example.test'], JSON_THROW_ON_ERROR),
            'size' => str_repeat('x', 65537),
            default => throw new \LogicException('Unknown fixture.'),
        };
        file_put_contents($this->path, $raw);
        touch($this->path, time());
        self::assertSame(1, $this->health());
        self::assertSame($raw, file_get_contents($this->path));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidConfiguration(): iterable
    {
        foreach (['', '0', '3601', '03600', '3600x', '-1'] as $age) {
            yield 'age '.$age => [['STAFF_COGNITO_JWKS_MAX_AGE_SECONDS' => $age]];
        }
        yield 'wrong region' => [['STAFF_COGNITO_ISSUER' => 'https://cognito-idp.eu-west-1.amazonaws.com/eu-west-1_test']];
        yield 'relative path' => [['STAFF_COGNITO_JWKS_BUNDLE_PATH' => 'keys.json']];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('invalidConfiguration')]
    public function test_invalid_configuration_is_unhealthy(array $overrides): void
    {
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle());
        self::assertSame(1, $this->health($overrides));
    }

    public function test_a_stricter_configured_freshness_limit_is_honoured(): void
    {
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle(time() - 120));
        self::assertSame(1, $this->health(['STAFF_COGNITO_JWKS_MAX_AGE_SECONDS' => '60']));
    }
}
