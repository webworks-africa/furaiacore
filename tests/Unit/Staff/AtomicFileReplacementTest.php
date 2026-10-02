<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Infrastructure\Staff\AtomicFileReplacement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AtomicFileReplacementTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/furaia-rename-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory));
        file_put_contents($this->directory.'/source', 'new complete bytes');
        file_put_contents($this->directory.'/target', 'old complete bytes');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function test_transient_failure_retains_old_bytes_then_performs_real_rename(): void
    {
        $calls = 0;
        $validations = 0;
        $replacement = new AtomicFileReplacement(true, function (string $source, string $target) use (&$calls): bool {
            $calls++;
            if ($calls < 3) {
                self::assertSame('old complete bytes', file_get_contents($target));
                self::assertSame('new complete bytes', file_get_contents($source));

                return false;
            }

            return rename($source, $target);
        });
        $replacement->replace($this->directory.'/source', $this->directory.'/target', static function () use (&$validations): void {
            $validations++;
        });
        self::assertSame(3, $calls);
        self::assertSame(3, $validations);
        self::assertSame('new complete bytes', file_get_contents($this->directory.'/target'));
        self::assertFileDoesNotExist($this->directory.'/source');
    }

    public function test_persistent_failure_is_bounded_and_preserves_both_files(): void
    {
        $calls = 0;
        $replacement = new AtomicFileReplacement(true, static function () use (&$calls): bool {
            $calls++;

            return false;
        });
        try {
            $replacement->replace($this->directory.'/source', $this->directory.'/target', static function (): void {});
            self::fail('Persistent failure accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('25 attempt(s)', $error->getMessage());
        }
        self::assertSame(25, $calls);
        self::assertSame('old complete bytes', file_get_contents($this->directory.'/target'));
        self::assertSame('new complete bytes', file_get_contents($this->directory.'/source'));
    }

    public function test_non_windows_policy_does_not_retry_a_failed_rename(): void
    {
        $calls = 0;
        $replacement = new AtomicFileReplacement(false, static function () use (&$calls): bool {
            $calls++;

            return false;
        });
        try {
            $replacement->replace($this->directory.'/source', $this->directory.'/target', static function (): void {});
            self::fail('Failed rename accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('1 attempt(s)', $error->getMessage());
        }
        self::assertSame(1, $calls);
    }

    public function test_expiry_during_retry_aborts_without_publishing(): void
    {
        $calls = 0;
        $validations = 0;
        $replacement = new AtomicFileReplacement(true, static function () use (&$calls): bool {
            $calls++;

            return false;
        });
        try {
            $replacement->replace($this->directory.'/source', $this->directory.'/target', static function () use (&$validations): void {
                if (++$validations === 2) {
                    throw new RuntimeException('Expired between attempts.');
                }
            });
            self::fail('Expired publication accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Expired between attempts.', $error->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertSame(2, $validations);
        self::assertSame('old complete bytes', file_get_contents($this->directory.'/target'));
    }

    public function test_native_rename_warning_is_attached_to_terminal_failure_and_handler_restored(): void
    {
        $handler = static fn (): bool => false;
        set_error_handler($handler);
        try {
            try {
                (new AtomicFileReplacement)->replace($this->directory.'/missing', $this->directory.'/target', static function (): void {});
                self::fail('Missing source accepted.');
            } catch (RuntimeException $error) {
                self::assertNotNull($error->getPrevious());
                self::assertStringContainsString('rename(', $error->getPrevious()->getMessage());
            }
            $previous = set_error_handler(static fn (): bool => false);
            self::assertSame($handler, $previous);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }
        self::assertSame('old complete bytes', file_get_contents($this->directory.'/target'));
    }
}
