<?php

declare(strict_types=1);

namespace Domain\Audit\Contracts;

interface OutboxWorker
{
    /**
     * Lease up to $batchSize pending events whose available_at <= now(),
     * dispatch each through the consumer, and mark them PUBLISHED.
     *
     * At-least-once: a crash after dispatch but before marking PUBLISHED
     * causes redelivery on the next run. Consumers must dedup on event_id.
     *
     * @return int number of events successfully dispatched this run
     */
    public function runOnce(int $batchSize, int $maxAttempts): int;
}
