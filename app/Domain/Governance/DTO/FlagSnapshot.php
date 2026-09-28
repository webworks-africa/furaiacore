<?php

declare(strict_types=1);

namespace Domain\Governance\DTO;

/**
 * Immutable snapshot of a monetary flag.
 *
 * value        the flag value as last observed upstream
 * refreshedAt  the moment the value was last successfully fetched from
 *              the authoritative upstream source; never the moment the
 *              local cache was read
 * available    false when no upstream fetch has ever succeeded. A
 *              snapshot with available = false must not be treated as
 *              authorization even if value is true.
 */
final readonly class FlagSnapshot
{
    public function __construct(
        public string $key,
        public bool $value,
        public \DateTimeImmutable $refreshedAt,
        public bool $available,
    ) {}

    public static function unavailable(string $key): self
    {
        return new self(
            key: $key,
            value: false,
            refreshedAt: new \DateTimeImmutable('@0'),
            available: false,
        );
    }

    public function ageSeconds(\DateTimeImmutable $now): int
    {
        $age = $now->getTimestamp() - $this->refreshedAt->getTimestamp();

        return $age < 0 ? 0 : $age;
    }

    public function isWithinMaxAge(\DateTimeImmutable $now, int $maxAgeSeconds): bool
    {
        if (! $this->available) {
            return false;
        }

        return $this->ageSeconds($now) <= $maxAgeSeconds;
    }
}
