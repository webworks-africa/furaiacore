<?php

declare(strict_types=1);

namespace Domain\Governance\Services;

use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\DTO\GateDecision;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;

/**
 * Default gate implementation.
 *
 * Decision order:
 *   1. Read the last snapshot from the source. Never throws.
 *   2. If the snapshot is within the maximum age, decide on its value.
 *   3. Otherwise attempt a synchronous refresh with the source.
 *   4. If the refresh succeeds, decide on the fresh snapshot.
 *   5. If the refresh throws or the fresh snapshot is unavailable,
 *      deny with MONEY_WRITES_GATE_UNAVAILABLE.
 *
 * A cached true whose age exceeds the maximum is never authorization.
 */
final class DefaultMoneyWritesGate implements MoneyWritesGate
{
    public function __construct(
        private readonly FlagSource $source,
        private readonly int $maxAgeSeconds,
    ) {}

    public function check(): GateDecision
    {
        $now = new \DateTimeImmutable('now');
        $snapshot = $this->source->snapshot();
        $age = $snapshot->available ? $snapshot->ageSeconds($now) : null;

        if ($snapshot->isWithinMaxAge($now, $this->maxAgeSeconds)) {
            return $snapshot->value
                ? GateDecision::allow($snapshot, (int) $age)
                : GateDecision::deny($snapshot, (int) $age);
        }

        // Snapshot is missing or too stale to trust. Attempt a bounded
        // synchronous refresh. On any failure, deny.
        try {
            $refreshed = $this->source->refresh();
        } catch (MoneyWritesGateUnavailableException $e) {
            Log::warning('governance.money_writes_gate.refresh_failed', [
                'flag' => $snapshot->key,
                'last_age_seconds' => $age,
                'error' => $e->getMessage(),
            ]);

            return $this->unavailable($snapshot, $age);
        } catch (\Throwable $e) {
            Log::warning('governance.money_writes_gate.refresh_error', [
                'flag' => $snapshot->key,
                'last_age_seconds' => $age,
                'error' => $e->getMessage(),
            ]);

            return $this->unavailable($snapshot, $age);
        }

        $nowAfterRefresh = new \DateTimeImmutable('now');
        $refreshedAge = $refreshed->ageSeconds($nowAfterRefresh);

        if (! $refreshed->isWithinMaxAge($nowAfterRefresh, $this->maxAgeSeconds)) {
            Log::warning('governance.money_writes_gate.refresh_still_stale', [
                'flag' => $refreshed->key,
                'age_after_refresh' => $refreshedAge,
            ]);

            return $this->unavailable($refreshed, $refreshedAge);
        }

        return $refreshed->value
            ? GateDecision::allow($refreshed, $refreshedAge)
            : GateDecision::deny($refreshed, $refreshedAge);
    }

    private function unavailable(FlagSnapshot $snapshot, ?int $age): GateDecision
    {
        $decision = GateDecision::unavailable($snapshot, $age);

        try {
            Log::warning('governance.money_writes_gate.unavailable', [
                'code' => $decision->code,
                'flag' => $snapshot->key,
                'snapshot_age_seconds' => $age,
            ]);
        } catch (\Throwable) {
            // Logging must never turn a fail-closed decision into an exception
            // or change the financial response. Log pipeline health is C4.
        }

        return $decision;
    }
}
