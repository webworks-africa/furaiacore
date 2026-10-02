<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use RuntimeException;

/** One task-local publisher. Production requires a local POSIX filesystem. */
final readonly class CognitoKeyBundleInstaller
{
    public function __construct(private string $path, private string $issuer, private int $maxAgeSeconds = 3600) {}

    public function install(string $raw): void
    {
        if (strlen($raw) > 65536 || str_contains($this->path, '://')
            || (! str_starts_with($this->path, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/', $this->path) !== 1)
            || ! is_dir(dirname($this->path)) || ! is_writable(dirname($this->path))
            || is_link($this->path) || is_link($this->path.'.lock')) {
            throw new RuntimeException('Trusted staff key destination unavailable.');
        }
        $lock = fopen($this->path.'.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Trusted staff key publication lock unavailable.');
        }
        $temporary = null;
        $handle = null;
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Trusted staff key publication already running.');
            }
            $temporary = $this->path.'.tmp-'.bin2hex(random_bytes(16));
            $handle = fopen($temporary, 'x+b');
            if ($handle === false) {
                throw new RuntimeException('Trusted staff key temporary file unavailable.');
            }
            if (! chmod($temporary, 0600)) {
                throw new RuntimeException('Trusted staff key file protection failed.');
            }
            $written = 0;
            while ($written < strlen($raw)) {
                $count = fwrite($handle, substr($raw, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Trusted staff key publication write failed.');
                }
                $written += $count;
            }
            if (! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Trusted staff key publication flush failed.');
            }
            fclose($handle);
            $handle = null;
            // Reuse exactly the request verifier's key and freshness validation.
            $keys = new TrustedCognitoKeys($temporary, $this->issuer, $this->maxAgeSeconds);
            (new AtomicFileReplacement(retryOnFailure: PHP_OS_FAMILY === 'Windows'))->replace(
                $temporary,
                $this->path,
                static function () use ($keys): void {
                    $keys->load(time());
                },
            );
            $temporary = null;
            clearstatcache(true, $this->path);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($temporary !== null && is_file($temporary)) {
                unlink($temporary);
            }
            // Never unlink the stable lock inode: waiting publishers use it too.
            fclose($lock);
        }
    }
}
