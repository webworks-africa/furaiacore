<?php

declare(strict_types=1);

namespace Domain\Governance\Contracts;

use Domain\Governance\DTO\GateDecision;

/**
 * Single authority for "may new monetary writes proceed right now?".
 *
 * Every money command handler consults this gate as its first
 * in-transaction step, before creating an operation, before claiming
 * idempotency, and before posting a journal. If the gate denies, the
 * handler throws and the transaction rolls back, so no claim is
 * committed and no key is consumed.
 *
 * The gate never authorizes on a cached value older than the configured
 * maximum age. If the snapshot is stale or missing, the gate attempts a
 * synchronous refresh with a bounded timeout. If that fails, it denies
 * with MONEY_WRITES_GATE_UNAVAILABLE.
 */
interface MoneyWritesGate
{
    public function check(): GateDecision;
}
