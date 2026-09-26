<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Models\OutboxEvent;
use Illuminate\Support\Facades\Log;

/**
 * Synthetic consumer. Writes a structured log line. Safe to run in
 * production only as a placeholder; a real rail or webhook consumer
 * must implement its own delivery contract.
 */
final class LogOutboxConsumer implements OutboxConsumer
{
    public function name(): string
    {
        return 'log';
    }

    public function consume(OutboxEvent $event): void
    {
        Log::channel('stack')->info('outbox.event', [
            'consumer' => $this->name(),
            'event_id' => $event->event_id,
            'event_type' => $event->event_type,
            'aggregate_kind' => $event->aggregate_kind,
            'aggregate_id' => $event->aggregate_id,
            'aggregate_version' => $event->aggregate_version,
            'payload' => $event->payload,
        ]);
    }
}
