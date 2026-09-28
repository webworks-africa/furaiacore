<?php

declare(strict_types=1);

namespace Domain\Governance\DTO;

/**
 * Immutable result of a single successful fetch from the upstream
 * configuration source.
 *
 * value       the flag value as last observed upstream. On a response
 *             with `changed = false`, this is the value the caller
 *             held before the call; the implementation is responsible
 *             for carrying it forward, because AppConfigValue itself
 *             has no memory of prior fetches.
 *
 * changed     false when the upstream source returned an authenticated
 *             success with an empty configuration payload, meaning the
 *             previously fetched configuration is still current. true
 *             when the upstream returned a non-empty configuration
 *             payload. This flag exists because the empty-payload case
 *             and a genuine `false` value are not distinguishable from
 *             the value alone, and the caller must treat them
 *             differently: an unchanged response confirms freshness,
 *             while a false value denies money writes.
 *
 * fetchedAt   the moment the upstream response was received. This is
 *             the time of a successful validation, not the time of the
 *             last non-empty payload. For both `changed = true` and
 *             `changed = false` responses, this timestamp advances.
 */
final readonly class AppConfigValue
{
    public function __construct(
        public bool $value,
        public bool $changed,
        public \DateTimeImmutable $fetchedAt,
    ) {}

    /**
     * A response that carried no new payload and therefore confirms
     * the previously held value is still current.
     */
    public static function unchanged(bool $currentValue, \DateTimeImmutable $fetchedAt): self
    {
        return new self(
            value: $currentValue,
            changed: false,
            fetchedAt: $fetchedAt,
        );
    }

    /**
     * A response that carried a new payload with the given value.
     */
    public static function changed(bool $value, \DateTimeImmutable $fetchedAt): self
    {
        return new self(
            value: $value,
            changed: true,
            fetchedAt: $fetchedAt,
        );
    }
}
