<?php

declare(strict_types=1);

namespace Domain\Governance\DTO;

/**
 * Result of consulting the money-writes gate.
 *
 * allowed         true only when a fresh, valid snapshot is present and
 *                 its value is true. In every other case, false.
 * code            stable machine code returned to callers and used in
 *                 logs and metrics. One of:
 *                   MONEY_WRITES_ENABLED
 *                   MONEY_WRITES_DISABLED
 *                   MONEY_WRITES_GATE_UNAVAILABLE
 * snapshot        the snapshot the decision was based on, if any. May
 *                 be null only when the source returned nothing at all.
 * snapshotAge     the age in seconds of the snapshot at decision time,
 *                 or null when no snapshot was available.
 * available       convenience flag equal to snapshot?->available === true.
 */
final readonly class GateDecision
{
    public function __construct(
        public bool $allowed,
        public string $code,
        public ?FlagSnapshot $snapshot,
        public ?int $snapshotAge,
        public bool $available,
    ) {}

    public static function allow(FlagSnapshot $snapshot, int $age): self
    {
        return new self(
            allowed: true,
            code: 'MONEY_WRITES_ENABLED',
            snapshot: $snapshot,
            snapshotAge: $age,
            available: true,
        );
    }

    public static function deny(FlagSnapshot $snapshot, int $age): self
    {
        return new self(
            allowed: false,
            code: 'MONEY_WRITES_DISABLED',
            snapshot: $snapshot,
            snapshotAge: $age,
            available: $snapshot->available,
        );
    }

    public static function unavailable(?FlagSnapshot $snapshot, ?int $age): self
    {
        return new self(
            allowed: false,
            code: 'MONEY_WRITES_GATE_UNAVAILABLE',
            snapshot: $snapshot,
            snapshotAge: $age,
            available: false,
        );
    }
}
