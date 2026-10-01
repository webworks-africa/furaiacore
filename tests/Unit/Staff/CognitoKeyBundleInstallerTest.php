<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\CognitoKeyBundleInstaller;
use Infrastructure\Staff\TrustedCognitoKeys;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\CognitoTokenFixture;

final class CognitoKeyBundleInstallerTest extends TestCase
{
    private string $directory;

    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/furaia-key-install-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->directory));
        $this->path = $this->directory.'/keys.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    private function installer(): CognitoKeyBundleInstaller
    {
        return new CognitoKeyBundleInstaller($this->path, CognitoTokenFixture::ISSUER);
    }

    public function test_installs_original_bytes_and_real_signature_rotation_is_observed(): void
    {
        $first = CognitoTokenFixture::shared();
        $second = new CognitoTokenFixture('rotated-key');
        $verifier = new CognitoAccessTokenVerifier(new TrustedCognitoKeys($this->path, CognitoTokenFixture::ISSUER), CognitoTokenFixture::ISSUER, CognitoTokenFixture::CLIENT);
        $raw = $first->bundle(time() - 30);
        $this->installer()->install($raw);
        $this->assertSame($raw, file_get_contents($this->path));
        $this->assertNotNull($verifier->verify($first->token()));
        $this->installer()->install($second->bundle());
        $this->assertNull($verifier->verify($first->token()));
        $this->assertNotNull($verifier->verify($second->token()));
        $this->assertSame([], glob($this->path.'.tmp-*'));
    }

    public function test_failed_validation_preserves_previous_bundle_and_cleans_temporary_files(): void
    {
        $fixture = CognitoTokenFixture::shared();
        $old = $fixture->bundle();
        $this->installer()->install($old);
        $invalid = ['{', str_repeat('x', 65537), $fixture->bundle(time() - 3601), $fixture->bundle(time() + 30), $fixture->bundle(keys: [])];
        $wrong = json_decode($old, true, 16, JSON_THROW_ON_ERROR);
        $wrong['issuer'] = 'https://wrong.example.test';
        $invalid[] = json_encode($wrong, JSON_THROW_ON_ERROR);
        $invalid[] = $fixture->bundle(keys: [$fixture->jwk, $fixture->jwk]);
        foreach ($invalid as $raw) {
            try {
                $this->installer()->install($raw);
                $this->fail('Invalid key bundle was accepted.');
            } catch (\JsonException|RuntimeException) {
                $this->assertSame($old, file_get_contents($this->path));
                $this->assertSame([], glob($this->path.'.tmp-*'));
            }
        }
        $fresh = $fixture->bundle(time() - 1);
        $this->installer()->install($fresh);
        $this->assertSame($fresh, file_get_contents($this->path));
    }

    public function test_stale_original_timestamp_is_not_renewed_by_successful_installation(): void
    {
        $fixture = CognitoTokenFixture::shared();
        $fetchedAt = time() - 3590;
        $this->installer()->install($fixture->bundle($fetchedAt));
        $reader = new TrustedCognitoKeys($this->path, CognitoTokenFixture::ISSUER);
        $this->assertCount(1, $reader->load($fetchedAt + 3600));
        $this->expectException(RuntimeException::class);
        $reader->load($fetchedAt + 3601);
    }

    public function test_missing_directory_or_remote_destination_never_creates_bundle(): void
    {
        foreach ([$this->directory.'/missing/keys.json', 'https://evil.example.test/keys', 'relative.json'] as $path) {
            try {
                (new CognitoKeyBundleInstaller($path, CognitoTokenFixture::ISSUER))->install(CognitoTokenFixture::shared()->bundle());
                $this->fail('Invalid path accepted.');
            } catch (RuntimeException) {
                $this->assertFileDoesNotExist($this->path);
            }
        }
    }

    public function test_real_concurrent_reader_observes_only_complete_old_or_new_bytes(): void
    {
        $first = CognitoTokenFixture::shared()->bundle();
        $second = (new CognitoTokenFixture('concurrent-rotation'))->bundle();
        file_put_contents($this->directory.'/first.json', $first);
        file_put_contents($this->directory.'/second.json', $second);
        $stop = $this->directory.'/stop';
        $this->installer()->install($first);
        $reader = new Process([
            PHP_BINARY, '-n', dirname(__DIR__, 2).'/Support/cognito-key-reader.php',
            $this->path, $this->directory.'/first.json', $this->directory.'/second.json', $stop,
        ], timeout: 7);
        $reader->start();
        try {
            $ready = $reader->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY'));
            $this->assertTrue($ready, $reader->getErrorOutput());
            for ($index = 0; $index < 40; $index++) {
                $this->installer()->install($index % 2 === 0 ? $second : $first);
            }
            file_put_contents($stop, 'stop');
            $this->assertSame(0, $reader->wait(), $reader->getErrorOutput());
            $lines = explode("\n", trim($reader->getOutput()));
            $this->assertGreaterThan(1, (int) end($lines));
            $this->assertSame([], glob($this->path.'.tmp-*'));
        } finally {
            if ($reader->isRunning()) {
                $reader->stop(0);
            }
        }
    }

    public function test_contending_publication_fails_promptly_without_replacing_lock_inode(): void
    {
        $raw = CognitoTokenFixture::shared()->bundle();
        $this->installer()->install($raw);
        $lock = fopen($this->path.'.lock', 'c+b');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            try {
                $this->installer()->install($raw);
                $this->fail('Concurrent publisher accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('already running', $exception->getMessage());
                $this->assertSame($raw, file_get_contents($this->path));
            }
        } finally {
            fclose($lock);
        }
        $this->installer()->install($raw);
        $this->assertFileExists($this->path.'.lock');
    }
}
