<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Closure;
use RuntimeException;

/** Same-directory rename only. No unlink/copy fallback or unbounded retry. */
final readonly class AtomicFileReplacement
{
    private Closure $rename;

    public function __construct(private bool $retryOnFailure = false, ?Closure $rename = null)
    {
        $this->rename = $rename ?? static fn (string $source, string $target): bool => rename($source, $target);
    }

    /** @param Closure(): void $validate Recheck freshness before each publication attempt. */
    public function replace(string $source, string $target, Closure $validate): void
    {
        $attempts = $this->retryOnFailure ? 25 : 1;
        $warning = null;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $validate();
            // Expected transient Windows sharing violations are captured, not discarded.
            // A persistent failure is always surfaced with its native diagnostic attached.
            set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
                if ($severity === E_WARNING && str_starts_with($message, 'rename(')) {
                    $warning = $message;

                    return true;
                }

                return false;
            });
            try {
                $renamed = ($this->rename)($source, $target);
            } finally {
                restore_error_handler();
            }
            if ($renamed) {
                return;
            }
            if ($attempt < $attempts) {
                usleep(2000);
            }
        }
        throw new RuntimeException(
            'Trusted staff key atomic replacement failed after '.$attempts.' attempt(s).',
            previous: $warning === null ? null : new RuntimeException($warning),
        );
    }
}
