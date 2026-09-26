<?php

declare(strict_types=1);

namespace Domain\Audit\Contracts;

use Domain\Audit\Models\OutboxEvent;

interface OutboxConsumer
{
    /**
     * Name of this consumer. Used as the inbox dedup key namespace and
     * for lease accounting.
     */
    public function name(): string;

    /**
     * Deliver the event. Called by the worker while the row is leased.
     *
     * Implementations MUST be idempotent. The worker guarantees
     * at-least-once delivery, not exactly-once. An event may be redelivered
     * if the worker crashes after dispatch but before the outbox row is
     * marked PUBLISHED.
     *
     * @throws \Throwable to signal failure; the worker will retry.
     */
    public function consume(OutboxEvent $event): void;
}
