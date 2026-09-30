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
 *
 * Freshness and clock skew
 * ------------------------
 * isWithinMaxAge() returns false for an unavailable snapshot, for a
 * snapshot older than the maximum age, and for a snapshot whose
 * refreshedAt is in the future relative to the caller's clock.
 *
 * The future-timestamp check is the reader-side defense against clock
 * skew. If the refresher's clock is ahead of the reader's, the
 * snapshot's timestamp appears to be in the future, and the reader
 * fails closed rather than trusting it. Clamping the age to zero and
 * treating the snapshot as fresh would fail open for an arbitrarily
 * large skew, so the explicit check is required.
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

        // A snapshot whose refreshedAt is in the future relative to
        // the caller's clock is not authorization, regardless of its
        // value. This is the reader-side clock-skew defense; it fails
        // closed.
        if ($this->refreshedAt->getTimestamp() > $now->getTimestamp()) {
            return false;
        }

        return $this->ageSeconds($now) <= $maxAgeSeconds;
    }
}
