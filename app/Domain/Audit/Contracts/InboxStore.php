<?php

declare(strict_types=1);

namespace Domain\Audit\Contracts;

interface InboxStore
{
    /**
     * Attempt to record that $consumer has processed $eventId. Returns
     * true if the caller now holds the exclusive claim (first delivery),
     * false if the event was already processed by this consumer.
     *
     * Must be called inside the consumer's business transaction so the
     * dedup record and the side effect commit atomically.
     */
    public function claim(string $consumer, string $eventId): bool;
}
